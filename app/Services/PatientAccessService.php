<?php

namespace App\Services;

use App\Models\AccessPermissionLog;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\Patient;
use App\Models\PatientAccess;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PatientAccessService
{
    public const ROLES = ['admin', 'editor', 'viewer'];

    protected array $abilityRank = [
        'view' => 'viewer',
        'viewDocuments' => 'viewer',
        'downloadDocument' => 'viewer',
        'generateSummary' => 'viewer',
        'useAi' => 'viewer',
        'createRecord' => 'editor',
        'updateRecord' => 'editor',
        'verifyRecord' => 'editor',
        'uploadDocument' => 'editor',
        'runAi' => 'editor',
        'applyExtraction' => 'editor',
        'deleteRecord' => 'admin',
        'managePatient' => 'admin',
        'manageAccess' => 'admin',
        'viewAudit' => 'admin',
    ];

    protected array $rank = ['viewer' => 1, 'editor' => 2, 'admin' => 3];

    public function __construct(protected AuditService $audit, protected NotificationService $notifications) {}

    public function membership(User $user, int $familyId): ?FamilyMember
    {
        return FamilyMember::query()
            ->where('family_id', $familyId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();
    }

    public function roleFor(User $user, Patient $patient): ?string
    {
        $member = $this->membership($user, (int) $patient->family_id);

        if (! $member) {
            return null;
        }

        if (in_array($member->role, ['owner', 'admin'], true)) {
            return 'admin';
        }

        $grant = PatientAccess::query()
            ->where('patient_id', $patient->id)
            ->where('user_id', $user->id)
            ->first();

        if ($grant && $grant->isActive()) {
            return $grant->role;
        }

        return null;
    }

    public function can(User $user, Patient $patient, string $ability): bool
    {
        $role = $this->roleFor($user, $patient);

        if (! $role) {
            return false;
        }

        $required = $this->abilityRank[$ability] ?? 'admin';

        return ($this->rank[$role] ?? 0) >= ($this->rank[$required] ?? 3);
    }

    /**
     * Patients the user can access (for lists and sync).
     */
    public function accessiblePatientsQuery(User $user): Builder
    {
        $memberships = FamilyMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get(['family_id', 'role']);

        $adminFamilyIds = $memberships->whereIn('role', ['owner', 'admin'])->pluck('family_id')->all();
        $memberFamilyIds = $memberships->pluck('family_id')->all();

        return Patient::query()->where(function (Builder $q) use ($adminFamilyIds, $memberFamilyIds, $user) {
            if (! empty($adminFamilyIds)) {
                $q->orWhereIn('family_id', $adminFamilyIds);
            }

            if (! empty($memberFamilyIds)) {
                $q->orWhere(function (Builder $q2) use ($memberFamilyIds, $user) {
                    $q2->whereIn('family_id', $memberFamilyIds)
                        ->whereHas('accessGrants', function (Builder $g) use ($user) {
                            $g->where('user_id', $user->id)
                                ->whereNull('revoked_at')
                                ->where(function (Builder $e) {
                                    $e->whereNull('expires_at')->orWhere('expires_at', '>', now());
                                });
                        });
                });
            }
        });
    }

    public function grant(Patient $patient, User $actor, string $targetUserUlid, string $role, ?string $expiresAt = null, ?string $reason = null): PatientAccess
    {
        $target = User::where('ulid', $targetUserUlid)->first();

        if (! $target) {
            throw ValidationException::withMessages(['user_id' => [__('api.messages.invalid_reference')]]);
        }

        $member = $this->membership($target, (int) $patient->family_id);

        if (! $member) {
            throw ValidationException::withMessages(['user_id' => [__('api.messages.invalid_reference')]]);
        }

        if ($member->role === 'owner') {
            throw ValidationException::withMessages(['user_id' => [__('api.messages.forbidden')]]);
        }

        return DB::transaction(function () use ($patient, $actor, $target, $role, $expiresAt, $reason) {
            $grant = PatientAccess::query()->firstOrNew([
                'patient_id' => $patient->id,
                'user_id' => $target->id,
            ]);

            $old = $grant->exists ? ['role' => $grant->role, 'revoked_at' => optional($grant->revoked_at)->toIso8601String()] : null;

            $grant->fill([
                'family_id' => $patient->family_id,
                'role' => $role,
                'granted_by' => $actor->id,
                'granted_at' => now(),
                'expires_at' => $expiresAt,
                'revoked_at' => null,
                'revoked_by' => null,
            ]);
            $grant->ulid ??= (string) Str::ulid();
            $grant->save();

            AccessPermissionLog::create([
                'patient_id' => $patient->id,
                'user_id' => $target->id,
                'actor_id' => $actor->id,
                'action' => $old ? 'updated' : 'granted',
                'role' => $role,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $this->audit->log('patient_access.granted', $patient, $patient->id, $patient->family_id,
                $old, ['user' => $target->ulid, 'role' => $role, 'expires_at' => $expiresAt], null, $actor);

            $this->notifications->toUser($target, 'access_granted', 'Patient access granted', 'You have been given '.$role.' access to '.$patient->full_name.'.', [
                'patient_id' => $patient->ulid,
                'role' => $role,
            ]);

            return $grant->refresh();
        });
    }

    public function update(Patient $patient, User $actor, User $target, string $role, ?string $expiresAt = null): PatientAccess
    {
        $grant = PatientAccess::query()
            ->where('patient_id', $patient->id)
            ->where('user_id', $target->id)
            ->firstOrFail();

        return DB::transaction(function () use ($patient, $actor, $target, $role, $expiresAt, $grant) {
            $old = ['role' => $grant->role, 'expires_at' => optional($grant->expires_at)->toIso8601String()];

            $grant->role = $role;
            $grant->expires_at = $expiresAt;
            $grant->granted_by = $actor->id;
            $grant->revoked_at = null;
            $grant->save();

            AccessPermissionLog::create([
                'patient_id' => $patient->id,
                'user_id' => $target->id,
                'actor_id' => $actor->id,
                'action' => 'updated',
                'role' => $role,
                'created_at' => now(),
            ]);

            $this->audit->log('patient_access.updated', $patient, $patient->id, $patient->family_id,
                $old, ['user' => $target->ulid, 'role' => $role, 'expires_at' => $expiresAt], null, $actor);

            $this->notifications->toUser($target, 'access_updated', 'Patient access updated', 'Your access to '.$patient->full_name.' is now '.$role.'.', [
                'patient_id' => $patient->ulid,
                'role' => $role,
            ]);

            return $grant->refresh();
        });
    }

    public function revoke(Patient $patient, User $actor, User $target, ?string $reason = null): void
    {
        $grant = PatientAccess::query()
            ->where('patient_id', $patient->id)
            ->where('user_id', $target->id)
            ->whereNull('revoked_at')
            ->first();

        if (! $grant) {
            return;
        }

        DB::transaction(function () use ($patient, $actor, $target, $grant, $reason) {
            $old = ['role' => $grant->role];

            $grant->revoked_at = now();
            $grant->revoked_by = $actor->id;
            $grant->save();

            AccessPermissionLog::create([
                'patient_id' => $patient->id,
                'user_id' => $target->id,
                'actor_id' => $actor->id,
                'action' => 'revoked',
                'role' => $old['role'],
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $this->audit->log('patient_access.revoked', $patient, $patient->id, $patient->family_id,
                $old, ['user' => $target->ulid], $reason, $actor);

            $this->notifications->toUser($target, 'access_revoked', 'Patient access revoked', 'Your access to '.$patient->full_name.' has been revoked.', [
                'patient_id' => $patient->ulid,
            ]);
        });
    }

    /**
     * Revoke all patient grants of a member within a family (used when member is removed).
     */
    public function revokeAllForMember(Family $family, User $target, User $actor): int
    {
        $grants = PatientAccess::query()
            ->where('family_id', $family->id)
            ->where('user_id', $target->id)
            ->whereNull('revoked_at')
            ->get();

        $count = 0;

        foreach ($grants as $grant) {
            $patient = Patient::find($grant->patient_id);
            if ($patient) {
                $this->revoke($patient, $actor, $target, 'Family membership removed');
                $count++;
            }
        }

        return $count;
    }
}
