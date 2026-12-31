<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\GrantAccessRequest;
use App\Http\Requests\UpdateAccessRequest;
use App\Models\AccessPermissionLog;
use App\Models\FamilyMember;
use App\Models\Patient;
use App\Models\PatientAccess;
use App\Models\User;
use App\Services\PatientAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientAccessController extends ApiController
{
    public function __construct(protected PatientAccessService $access) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'manageAccess');

        $members = FamilyMember::query()
            ->where('family_id', $patient->family_id)
            ->where('status', 'active')
            ->with('user')
            ->get();

        $grants = PatientAccess::query()
            ->where('patient_id', $patient->id)
            ->get()
            ->keyBy('user_id');

        $data = $members->map(function (FamilyMember $member) use ($grants, $patient) {
            /** @var PatientAccess|null $grant */
            $grant = $grants->get($member->user_id);
            $implicitAdmin = in_array($member->role, ['owner', 'admin'], true);

            return [
                'member_id' => $member->ulid,
                'family_role' => $member->role,
                'user' => $member->user ? [
                    'id' => $member->user->ulid,
                    'name' => $member->user->name,
                    'email' => $member->user->email,
                ] : null,
                'grant' => $grant ? [
                    'id' => $grant->ulid,
                    'role' => $grant->role,
                    'granted_at' => $grant->granted_at?->toIso8601String(),
                    'expires_at' => $grant->expires_at?->toIso8601String(),
                    'revoked_at' => $grant->revoked_at?->toIso8601String(),
                    'active' => $grant->isActive(),
                ] : null,
                'effective_role' => $implicitAdmin ? 'admin' : ($grant && $grant->isActive() ? $grant->role : null),
                'implicit_admin' => $implicitAdmin,
            ];
        })->values();

        $logs = AccessPermissionLog::query()
            ->where('patient_id', $patient->id)
            ->with(['user', 'actor'])
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'role' => $log->role,
                'reason' => $log->reason,
                'created_at' => $log->created_at?->toIso8601String(),
                'user' => $log->user ? ['id' => $log->user->ulid, 'name' => $log->user->name, 'email' => $log->user->email] : null,
                'actor' => $log->actor ? ['id' => $log->actor->ulid, 'name' => $log->actor->name] : null,
            ]);

        return $this->ok([
            'members' => $data,
            'logs' => $logs,
        ]);
    }

    public function store(GrantAccessRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'manageAccess');

        $grant = $this->access->grant(
            $patient,
            $request->user(),
            $request->validated('user_id'),
            $request->validated('role'),
            $request->validated('expires_at'),
            $request->validated('reason')
        );

        return $this->created($grant, __('api.messages.access_granted'));
    }

    public function update(UpdateAccessRequest $request, Patient $patient, User $user): JsonResponse
    {
        $this->authorizePatient($patient, 'manageAccess');

        $grant = $this->access->update(
            $patient,
            $request->user(),
            $user,
            $request->validated('role'),
            $request->validated('expires_at')
        );

        return $this->ok($grant, __('api.messages.access_updated'));
    }

    public function destroy(Request $request, Patient $patient, User $user): JsonResponse
    {
        $this->authorizePatient($patient, 'manageAccess');

        $this->access->revoke($patient, $request->user(), $user, $request->query('reason'));

        return $this->message(__('api.messages.access_revoked'));
    }
}
