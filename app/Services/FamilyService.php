<?php

namespace App\Services;

use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\FamilyMember;
use App\Models\OwnerRecoveryRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FamilyService
{
    public function __construct(
        protected AuditService $audit,
        protected PatientAccessService $access,
        protected NotificationService $notifications,
    ) {}

    public function create(User $actor, array $data): Family
    {
        return DB::transaction(function () use ($actor, $data) {
            $family = Family::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'timezone' => $data['timezone'] ?? 'Asia/Kuala_Lumpur',
                'owner_id' => $actor->id,
                'created_by' => $actor->id,
            ]);

            FamilyMember::create([
                'family_id' => $family->id,
                'user_id' => $actor->id,
                'role' => 'owner',
                'status' => 'active',
                'joined_at' => now(),
            ]);

            $this->syncFamilyRole($actor);

            $this->audit->log('family.created', $family, null, $family->id, null, ['name' => $family->name], null, $actor);

            return $family;
        });
    }

    public function update(Family $family, User $actor, array $data): Family
    {
        $this->assertRole($actor, $family, ['owner', 'admin']);

        $old = $family->only(['name', 'description', 'timezone']);
        $family->fill($data)->save();

        $this->audit->log('family.updated', $family, null, $family->id, $old, $family->only(['name', 'description', 'timezone']), null, $actor);

        return $family->refresh();
    }

    /**
     * @return array{invitation: FamilyInvitation, token: string}
     */
    public function invite(Family $family, User $actor, string $email, string $role = 'member'): array
    {
        $membership = $this->assertRole($actor, $family, ['owner', 'admin']);
        $email = Str::lower($email);

        if ($role === 'admin' && $membership->role !== 'owner') {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        $existingUser = User::where('email', $email)->first();

        if ($existingUser && $this->access->membership($existingUser, $family->id)) {
            throw ValidationException::withMessages(['email' => [__('api.messages.already_member')]]);
        }

        $pending = FamilyInvitation::query()
            ->where('family_id', $family->id)
            ->where('email', $email)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->exists();

        if ($pending) {
            throw ValidationException::withMessages(['email' => [__('api.messages.already_invited')]]);
        }

        $plainToken = Str::random(64);

        $invitation = FamilyInvitation::create([
            'family_id' => $family->id,
            'email' => $email,
            'role' => $role,
            'token_hash' => hash('sha256', $plainToken),
            'invited_by' => $actor->id,
            'expires_at' => now()->addDays(7),
        ]);

        $this->audit->log('family.invitation_created', $family, null, $family->id, null, [
            'email' => $email, 'role' => $role, 'invitation' => $invitation->ulid,
        ], null, $actor);

        if ($existingUser) {
            $this->notifications->toUser($existingUser, 'family_invitation', 'Family invitation', 'You have been invited to join '.$family->name.'.', [
                'family_id' => $family->ulid,
                'invitation_id' => $invitation->ulid,
            ]);
        }

        return ['invitation' => $invitation, 'token' => $plainToken];
    }

    public function acceptInvitation(User $user, string $token): FamilyMember
    {
        $invitation = FamilyInvitation::where('token_hash', hash('sha256', $token))->first();

        if (! $invitation || $invitation->accepted_at || $invitation->revoked_at || $invitation->expires_at->isPast()) {
            throw ValidationException::withMessages(['token' => [__('api.messages.invalid_invitation')]]);
        }

        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            throw ValidationException::withMessages(['token' => [__('api.messages.invitation_email_mismatch')]]);
        }

        if ($this->access->membership($user, $invitation->family_id)) {
            throw ValidationException::withMessages(['token' => [__('api.messages.already_member')]]);
        }

        return DB::transaction(function () use ($invitation, $user) {
            $member = FamilyMember::create([
                'family_id' => $invitation->family_id,
                'user_id' => $user->id,
                'role' => $invitation->role,
                'status' => 'active',
                'invited_by' => $invitation->invited_by,
                'joined_at' => now(),
            ]);

            $invitation->forceFill([
                'accepted_at' => now(),
                'accepted_by' => $user->id,
            ])->save();

            $this->syncFamilyRole($user);

            $family = Family::find($invitation->family_id);

            $this->audit->log('family.invitation_accepted', $family, null, $family->id, null, [
                'user' => $user->ulid, 'role' => $invitation->role,
            ], null, $user);

            $inviter = User::find($invitation->invited_by);
            if ($inviter) {
                $this->notifications->toUser($inviter, 'invitation_accepted', 'Invitation accepted', $user->name.' joined '.$family->name.'.', [
                    'family_id' => $family->ulid,
                ]);
            }

            return $member->refresh();
        });
    }

    public function revokeInvitation(Family $family, FamilyInvitation $invitation, User $actor): void
    {
        $this->assertRole($actor, $family, ['owner', 'admin']);

        if ($invitation->family_id !== $family->id) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        if (! $invitation->accepted_at && ! $invitation->revoked_at) {
            $invitation->forceFill(['revoked_at' => now()])->save();
            $this->audit->log('family.invitation_revoked', $family, null, $family->id, null, ['email' => $invitation->email], null, $actor);
        }
    }

    public function updateMember(Family $family, FamilyMember $member, string $role, User $actor): FamilyMember
    {
        $this->assertRole($actor, $family, ['owner']);

        if ($member->family_id !== $family->id) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        if ($member->role === 'owner') {
            throw ValidationException::withMessages(['role' => [__('api.messages.forbidden')]]);
        }

        if (! in_array($role, ['admin', 'member'], true)) {
            throw ValidationException::withMessages(['role' => [__('api.messages.validation_failed')]]);
        }

        return DB::transaction(function () use ($family, $member, $role, $actor) {
            $old = ['role' => $member->role];
            $member->role = $role;
            $member->save();

            $target = User::find($member->user_id);
            if ($target) {
                $this->syncFamilyRole($target);
            }

            $this->audit->log('family.member_updated', $family, null, $family->id, $old, [
                'member' => $member->ulid, 'role' => $role,
            ], null, $actor);

            return $member->refresh();
        });
    }

    public function removeMember(Family $family, FamilyMember $member, User $actor): void
    {
        $actorMembership = $this->assertRole($actor, $family, ['owner', 'admin']);

        if ($member->family_id !== $family->id) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        if ($member->role === 'owner') {
            throw ValidationException::withMessages(['member' => [__('api.messages.cannot_remove_owner')]]);
        }

        if ($member->user_id === $actor->id) {
            throw ValidationException::withMessages(['member' => [__('api.messages.forbidden')]]);
        }

        if ($member->role === 'admin' && $actorMembership->role !== 'owner') {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        DB::transaction(function () use ($family, $member, $actor) {
            $member->forceFill(['status' => 'removed', 'removed_at' => now()])->save();

            $target = User::find($member->user_id);
            if ($target) {
                $this->access->revokeAllForMember($family, $target, $actor);
                $this->syncFamilyRole($target);
                $this->notifications->toUser($target, 'member_removed', 'Removed from family', 'You were removed from '.$family->name.'.', [
                    'family_id' => $family->ulid,
                ]);
            }

            $this->audit->log('family.member_removed', $family, null, $family->id, [
                'user' => $target?->ulid, 'role' => $member->role,
            ], null, null, $actor);
        });
    }

    public function transferOwnership(Family $family, User $actor, string $newOwnerUlid, string $password): Family
    {
        $this->assertRole($actor, $family, ['owner']);

        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => [__('api.messages.password_incorrect')]]);
        }

        $newOwner = User::where('ulid', $newOwnerUlid)->first();
        $newMember = $newOwner ? $this->access->membership($newOwner, $family->id) : null;

        if (! $newOwner || ! $newMember) {
            throw ValidationException::withMessages(['new_owner_id' => [__('api.messages.new_owner_invalid')]]);
        }

        if ($newOwner->id === $actor->id) {
            throw ValidationException::withMessages(['new_owner_id' => [__('api.messages.new_owner_invalid')]]);
        }

        return DB::transaction(function () use ($family, $actor, $newOwner, $newMember) {
            $oldOwner = User::find($family->owner_id);
            $oldOwnerMember = FamilyMember::where('family_id', $family->id)->where('user_id', $family->owner_id)->first();

            if ($oldOwnerMember) {
                $oldOwnerMember->forceFill(['role' => 'admin'])->save();
            }

            $newMember->forceFill(['role' => 'owner', 'status' => 'active'])->save();
            $family->owner_id = $newOwner->id;
            $family->save();

            if ($oldOwner) {
                $this->syncFamilyRole($oldOwner);
            }
            $this->syncFamilyRole($newOwner);

            $this->audit->log('family.ownership_transferred', $family, null, $family->id, [
                'owner' => $oldOwner?->ulid,
            ], [
                'owner' => $newOwner->ulid,
            ], null, $actor);

            $this->notifications->toUser($newOwner, 'ownership_transferred', 'You are now the family owner', 'Ownership of '.$family->name.' was transferred to you.', [
                'family_id' => $family->ulid,
            ]);

            return $family->refresh();
        });
    }

    public function requestRecovery(Family $family, User $actor, string $reason, ?string $newOwnerUlid = null): OwnerRecoveryRequest
    {
        $this->assertRole($actor, $family, ['owner', 'admin', 'member']);

        $newOwnerId = null;
        if ($newOwnerUlid) {
            $candidate = User::where('ulid', $newOwnerUlid)->first();
            $member = $candidate ? $this->access->membership($candidate, $family->id) : null;
            if (! $candidate || ! $member) {
                throw ValidationException::withMessages(['new_owner_id' => [__('api.messages.new_owner_invalid')]]);
            }
            $newOwnerId = $candidate->id;
        }

        $request = OwnerRecoveryRequest::create([
            'family_id' => $family->id,
            'requested_by' => $actor->id,
            'new_owner_id' => $newOwnerId,
            'reason' => $reason,
            'status' => 'pending',
        ]);

        $this->audit->log('family.owner_recovery_requested', $family, null, $family->id, null, [
            'request' => $request->ulid, 'reason' => $reason,
        ], null, $actor);

        User::role('platform_admin')->get()->each(function (User $admin) use ($request, $family, $actor) {
            $this->notifications->toUser($admin, 'owner_recovery_requested', 'Owner recovery request', $actor->name.' requested owner recovery for '.$family->name.'.', [
                'recovery_request_id' => $request->ulid,
            ]);
        });

        return $request;
    }

    public function approveRecovery(OwnerRecoveryRequest $request, User $admin, ?string $newOwnerUlid = null): OwnerRecoveryRequest
    {
        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => [__('api.messages.validation_failed')]]);
        }

        $family = Family::findOrFail($request->family_id);
        $newOwner = $newOwnerUlid
            ? User::where('ulid', $newOwnerUlid)->first()
            : User::find($request->new_owner_id ?? $request->requested_by);

        $member = $newOwner ? $this->access->membership($newOwner, $family->id) : null;

        if (! $newOwner || ! $member) {
            throw ValidationException::withMessages(['new_owner_id' => [__('api.messages.new_owner_invalid')]]);
        }

        return DB::transaction(function () use ($request, $admin, $family, $newOwner, $member) {
            $oldOwner = User::find($family->owner_id);

            if ($oldOwner && $oldOwner->id !== $newOwner->id) {
                FamilyMember::where('family_id', $family->id)
                    ->where('user_id', $oldOwner->id)
                    ->update(['role' => 'admin']);
            }

            $member->forceFill(['role' => 'owner', 'status' => 'active'])->save();
            $family->owner_id = $newOwner->id;
            $family->save();

            if ($oldOwner) {
                $this->syncFamilyRole($oldOwner);
            }
            $this->syncFamilyRole($newOwner);

            $request->forceFill([
                'status' => 'approved',
                'new_owner_id' => $newOwner->id,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit->log('family.owner_recovery_approved', $family, null, $family->id, [
                'owner' => $oldOwner?->ulid,
            ], [
                'owner' => $newOwner->ulid, 'request' => $request->ulid,
            ], null, $admin);

            $this->notifications->toUser($newOwner, 'ownership_transferred', 'You are now the family owner', 'Owner recovery for '.$family->name.' was approved. You are the new owner.', [
                'family_id' => $family->ulid,
            ]);

            return $request->refresh();
        });
    }

    public function rejectRecovery(OwnerRecoveryRequest $request, User $admin, ?string $notes = null): OwnerRecoveryRequest
    {
        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => [__('api.messages.validation_failed')]]);
        }

        $request->forceFill([
            'status' => 'rejected',
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'review_notes' => $notes,
        ])->save();

        $family = Family::find($request->family_id);
        $this->audit->log('family.owner_recovery_rejected', $family, null, $family->id, null, [
            'request' => $request->ulid,
        ], $notes, $admin);

        $requester = User::find($request->requested_by);
        if ($requester) {
            $this->notifications->toUser($requester, 'owner_recovery_rejected', 'Owner recovery rejected', 'Your owner recovery request was rejected.', [
                'recovery_request_id' => $request->ulid,
            ]);
        }

        return $request->refresh();
    }

    public function assertRole(User $user, Family $family, array $roles): FamilyMember
    {
        $member = $this->access->membership($user, $family->id);

        if (! $member || ! in_array($member->role, $roles, true)) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        return $member;
    }

    public function syncFamilyRole(User $user): void
    {
        $roles = ['family_member'];

        if ($user->hasRole('platform_admin')) {
            $roles[] = 'platform_admin';
        }

        $isOwner = Family::where('owner_id', $user->id)->exists()
            || FamilyMember::where('user_id', $user->id)->where('status', 'active')->where('role', 'owner')->exists();

        $isAdmin = FamilyMember::where('user_id', $user->id)->where('status', 'active')->where('role', 'admin')->exists();

        if ($isOwner) {
            $roles[] = 'family_owner';
        } elseif ($isAdmin) {
            $roles[] = 'family_admin';
        }

        $user->syncRoles(array_values(array_unique($roles)));
    }
}
