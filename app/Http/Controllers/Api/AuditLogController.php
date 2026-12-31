<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\Patient;
use App\Models\User;
use App\Models\Concerns\PublicId;
use App\Services\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends ApiController
{
    public function __construct(protected AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $adminFamilyIds = FamilyMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereIn('role', ['owner', 'admin'])
            ->pluck('family_id')
            ->all();

        if (empty($adminFamilyIds) && ! $user->isPlatformAdmin()) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        $query = AuditLog::query()->with(['user']);

        if (! $user->isPlatformAdmin()) {
            $query->whereIn('family_id', $adminFamilyIds);
        }

        if ($familyId = $request->query('family_id')) {
            $query->where('family_id', PublicId::toId(Family::class, $familyId, 'family_id'));
        }

        if ($patientUlid = $request->query('patient_id')) {
            $patient = Patient::where('ulid', $patientUlid)->firstOrFail();
            $this->authorizePatient($patient, 'viewAudit');
            $query->where('patient_id', $patient->id);
        }

        if ($action = $request->query('action')) {
            $query->where('action', 'like', $action.'%');
        }

        if ($userUlid = $request->query('user_id')) {
            $query->where('user_id', PublicId::toId(User::class, $userUlid, 'user_id'));
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', '%'.$search.'%')
                    ->orWhere('action', 'like', '%'.$search.'%');
            });
        }

        $this->applyDateRange($query, $request, 'created_at');
        $this->applySort($query, $request, ['created_at', 'action'], 'created_at');

        $this->audit->log('audit_log.viewed', null, null, null, null, ['filters' => $request->only(['action', 'patient_id', 'user_id', 'date_from', 'date_to'])], null, $user);

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }
}
