<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\FamilyMember;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AuditService
{
    public function log(
        string $action,
        ?Model $auditable = null,
        ?int $patientId = null,
        ?int $familyId = null,
        ?array $old = null,
        ?array $new = null,
        ?string $description = null,
        ?User $actor = null,
    ): AuditLog {
        $actor ??= auth()->user();

        if ($patientId === null && $auditable) {
            $patientId = $auditable instanceof Patient
                ? $auditable->id
                : ($auditable->patient_id ?? null);
        }

        if ($familyId === null) {
            if ($auditable instanceof Patient) {
                $familyId = $auditable->family_id;
            } elseif ($auditable && isset($auditable->family_id)) {
                $familyId = $auditable->family_id;
            } elseif ($auditable instanceof FamilyMember) {
                $familyId = $auditable->family_id;
            } elseif ($patientId) {
                $familyId = Patient::whereKey($patientId)->value('family_id');
            }
        }

        $request = app()->bound('request') ? request() : null;

        return AuditLog::create([
            'family_id' => $familyId,
            'patient_id' => $patientId,
            'user_id' => $actor?->id,
            'action' => $action,
            'auditable_type' => $auditable ? $auditable::class : null,
            'auditable_id' => $auditable?->getKey(),
            'description' => $description,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 500) : null,
            'created_at' => now(),
        ]);
    }

    public function logSensitiveRead(string $action, Patient $patient, ?string $description = null): AuditLog
    {
        return $this->log($action, $patient, $patient->id, $patient->family_id, null, null, $description);
    }
}
