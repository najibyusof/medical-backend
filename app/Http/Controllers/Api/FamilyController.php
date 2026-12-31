<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AcceptInvitationRequest;
use App\Http\Requests\FamilyRequest;
use App\Http\Requests\InviteMemberRequest;
use App\Http\Requests\RecoveryRequest;
use App\Http\Requests\TransferOwnershipRequest;
use App\Http\Requests\UpdateMemberRequest;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\FamilyMember;
use App\Models\OwnerRecoveryRequest;
use App\Services\FamilyService;
use App\Services\PatientAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FamilyController extends ApiController
{
    public function __construct(
        protected FamilyService $families,
        protected PatientAccessService $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $memberships = FamilyMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->with(['family' => fn ($q) => $q->withCount(['patients', 'activeMembers'])])
            ->get()
            ->filter(fn ($m) => $m->family !== null)
            ->map(function ($m) {
                $family = $m->family->toArray();
                $family['my_role'] = $m->role;

                return $family;
            })->values();

        return $this->ok($memberships);
    }

    public function store(FamilyRequest $request): JsonResponse
    {
        $family = $this->families->create($request->user(), $request->validated());
        $data = $family->toArray();
        $data['my_role'] = 'owner';

        return $this->created($data, __('api.messages.family_created'));
    }

    public function show(Request $request, Family $family): JsonResponse
    {
        $membership = $this->access->membership($request->user(), $family->id);
        abort_unless($membership !== null || $request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        $family->loadCount(['patients', 'activeMembers']);

        $data = $family->toArray();
        $data['my_role'] = $membership?->role;

        return $this->ok($data);
    }

    public function update(FamilyRequest $request, Family $family): JsonResponse
    {
        $family = $this->families->update($family, $request->user(), $request->validated());

        return $this->ok($family, __('api.messages.family_updated'));
    }

    public function members(Request $request, Family $family): JsonResponse
    {
        abort_unless($this->access->membership($request->user(), $family->id) !== null, 403, __('api.messages.forbidden'));

        $members = $family->members()->where('status', 'active')->with('user')->get()->map(fn ($m) => [
            'id' => $m->ulid,
            'role' => $m->role,
            'status' => $m->status,
            'joined_at' => $m->joined_at?->toIso8601String(),
            'user' => $m->user ? [
                'id' => $m->user->ulid,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'phone' => $m->user->phone,
                'locale' => $m->user->locale,
            ] : null,
        ])->values();

        return $this->ok($members);
    }

    public function updateMember(UpdateMemberRequest $request, Family $family, FamilyMember $member): JsonResponse
    {
        $member = $this->families->updateMember($family, $member, $request->validated('role'), $request->user());

        return $this->ok($member->load('user'), __('api.messages.member_updated'));
    }

    public function removeMember(Request $request, Family $family, FamilyMember $member): JsonResponse
    {
        $this->families->removeMember($family, $member, $request->user());

        return $this->message(__('api.messages.member_removed'));
    }

    public function invitations(Request $request, Family $family): JsonResponse
    {
        $this->families->assertRole($request->user(), $family, ['owner', 'admin']);

        $invitations = $family->invitations()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->orderByDesc('created_at')
            ->get();

        return $this->ok($invitations);
    }

    public function invite(InviteMemberRequest $request, Family $family): JsonResponse
    {
        $result = $this->families->invite(
            $family,
            $request->user(),
            $request->validated('email'),
            $request->validated('role', 'member')
        );

        $data = $result['invitation']->toArray();
        $data['invitation_token'] = $result['token'];

        return $this->created($data, __('api.messages.invitation_sent'));
    }

    public function revokeInvitation(Request $request, Family $family, FamilyInvitation $invitation): JsonResponse
    {
        $this->families->revokeInvitation($family, $invitation, $request->user());

        return $this->message(__('api.messages.invitation_revoked'));
    }

    public function acceptInvitation(AcceptInvitationRequest $request): JsonResponse
    {
        $member = $this->families->acceptInvitation($request->user(), $request->validated('token'));

        return $this->ok([
            'membership' => $member,
            'family' => $member->family,
        ], __('api.messages.invitation_accepted'));
    }

    public function transferOwnership(TransferOwnershipRequest $request, Family $family): JsonResponse
    {
        if (! $request->boolean('confirm')) {
            throw ValidationException::withMessages(['confirm' => [__('api.messages.confirmation_required')]]);
        }

        $family = $this->families->transferOwnership(
            $family,
            $request->user(),
            $request->validated('new_owner_id'),
            $request->validated('password')
        );

        return $this->ok($family, __('api.messages.ownership_transferred'));
    }

    public function recoveryRequests(Request $request, Family $family): JsonResponse
    {
        if (! $request->user()->isPlatformAdmin()) {
            $this->families->assertRole($request->user(), $family, ['owner', 'admin']);
        }

        $requests = $family->hasMany(OwnerRecoveryRequest::class)
            ->orderByDesc('created_at')
            ->get();

        return $this->ok($requests);
    }

    public function requestRecovery(RecoveryRequest $request, Family $family): JsonResponse
    {
        $recovery = $this->families->requestRecovery(
            $family,
            $request->user(),
            $request->validated('reason'),
            $request->validated('new_owner_id')
        );

        return $this->created($recovery, __('api.messages.recovery_requested'));
    }

    public function approveRecovery(Request $request, OwnerRecoveryRequest $recoveryRequest): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        $validated = $request->validate(['new_owner_id' => ['nullable', 'string']]);

        $recovery = $this->families->approveRecovery($recoveryRequest, $request->user(), $validated['new_owner_id'] ?? null);

        return $this->ok($recovery, __('api.messages.recovery_approved'));
    }

    public function rejectRecovery(Request $request, OwnerRecoveryRequest $recoveryRequest): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        $validated = $request->validate(['review_notes' => ['nullable', 'string', 'max:2000']]);

        $recovery = $this->families->rejectRecovery($recoveryRequest, $request->user(), $validated['review_notes'] ?? null);

        return $this->ok($recovery, __('api.messages.recovery_rejected'));
    }
}
