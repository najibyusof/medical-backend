<?php

namespace App\Services;

use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\FamilyMember;
use App\Models\FollowUpAction;
use App\Models\HealthMeasurement;
use App\Models\HospitalAdmission;
use App\Models\LabReport;
use App\Models\MedicalCondition;
use App\Models\MedicalDocument;
use App\Models\MedicalHistory;
use App\Models\MedicalProcedure;
use App\Models\MedicalTimeline;
use App\Models\MedicationHistory;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\SyncMetadata;
use App\Models\TreatmentPlan;
use App\Models\TreatmentRecord;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\AdverseReaction;
use App\Models\VitalSign;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class SyncService
{
    public function __construct(
        protected PatientAccessService $access,
        protected AuditService $audit,
    ) {}

    public function bootstrap(User $user, string $deviceId): array
    {
        $device = $this->device($user, $deviceId);
        $patients = $this->access->accessiblePatientsQuery($user)->orderBy('id')->get();
        $bundles = $patients->map(fn (Patient $p) => $this->bundle($p, $user, null))->values()->all();
        $now = now();
        $snapshot = $patients->pluck('ulid')->all();

        $this->saveSnapshot($device, $user, $snapshot, $now);
        $device->forceFill(['last_seen_at' => $now, 'last_sync_at' => $now])->save();

        $this->audit->log('sync.bootstrap', $device, null, null, null, ['patients' => $snapshot], null, $user);

        return [
            'server_time' => $now->toIso8601String(),
            'sync_version' => $now->toIso8601String(),
            'cache_ttl_hours' => (int) config('sync.cache_ttl_hours'),
            'reauth_hours' => (int) config('sync.reauth_hours'),
            'families' => $this->families($user),
            'patients' => $bundles,
            'revoked_patient_ids' => [],
        ];
    }

    public function changes(User $user, string $deviceId, string $since, ?array $knownPatientIds = null): array
    {
        // Database timestamps use second precision; truncate so changes made in
        // the same second as the last sync are not skipped.
        $sinceAt = Carbon::parse($since)->utc()->startOfSecond();
        $device = $this->device($user, $deviceId);

        $current = $this->access->accessiblePatientsQuery($user)->orderBy('id')->get();
        $currentIds = $current->pluck('ulid')->all();

        $snapshot = SyncMetadata::query()
            ->where('user_device_id', $device->id)
            ->where('entity_type', 'patient_snapshot')
            ->first();

        // The device's known patient list is the source of truth when it is sent.
        // Fall back to the saved snapshot for clients that do not send it.
        $known = $knownPatientIds !== null
            ? array_values($knownPatientIds)
            : ($snapshot?->meta['patient_ids'] ?? []);
        $revoked = array_values(array_diff($known, $currentIds));

        $bundles = [];
        foreach ($current as $patient) {
            // A patient that is new to this device (for example after a re-grant) needs the
            // full bundle even when the patient has no record changes since the last sync.
            $newToDevice = ! in_array($patient->ulid, $known, true);
            $bundle = $this->bundle($patient, $user, $newToDevice ? null : $sinceAt);
            if ($newToDevice || $bundle['has_changes']) {
                $bundles[] = $bundle;
            }
        }

        $now = now();
        $this->saveSnapshot($device, $user, $currentIds, $now);
        $device->forceFill(['last_seen_at' => $now])->save();

        $this->audit->log('sync.changes', $device, null, null, null, [
            'since' => $sinceAt->toIso8601String(),
            'changed_patients' => count($bundles),
            'revoked_patients' => $revoked,
        ], null, $user);

        return [
            'server_time' => $now->toIso8601String(),
            'sync_version' => $now->toIso8601String(),
            'since' => $sinceAt->toIso8601String(),
            'cache_ttl_hours' => (int) config('sync.cache_ttl_hours'),
            'reauth_hours' => (int) config('sync.reauth_hours'),
            'patients' => $bundles,
            'revoked_patient_ids' => $revoked,
        ];
    }

    public function acknowledge(User $user, string $deviceId, ?string $syncVersion, array $entityCounts = []): array
    {
        $device = $this->device($user, $deviceId);
        $now = now();

        $device->forceFill(['last_sync_at' => $now, 'last_seen_at' => $now])->save();

        SyncMetadata::updateOrCreate(
            ['user_device_id' => $device->id, 'entity_type' => 'acknowledge'],
            [
                'user_id' => $user->id,
                'last_version' => $syncVersion ? Carbon::parse($syncVersion)->utc() : $now,
                'last_synced_at' => $now,
                'meta' => ['entity_counts' => $entityCounts],
            ]
        );

        $this->audit->log('sync.acknowledged', $device, null, null, null, ['sync_version' => $syncVersion, 'entity_counts' => $entityCounts], null, $user);

        return [
            'device' => $device->refresh(),
            'last_sync_at' => $now->toIso8601String(),
        ];
    }

    protected function device(User $user, string $deviceId): UserDevice
    {
        $device = UserDevice::query()->firstOrNew([
            'user_id' => $user->id,
            'device_id' => $deviceId,
        ]);

        if (! $device->exists) {
            $device->fill([
                'device_name' => 'Mobile device',
                'platform' => 'android',
                'last_seen_at' => now(),
            ])->save();
        }

        return $device;
    }

    protected function saveSnapshot(UserDevice $device, User $user, array $patientIds, Carbon $now): void
    {
        SyncMetadata::updateOrCreate(
            ['user_device_id' => $device->id, 'entity_type' => 'patient_snapshot'],
            [
                'user_id' => $user->id,
                'last_version' => $now,
                'last_synced_at' => $now,
                'meta' => ['patient_ids' => $patientIds],
            ]
        );
    }

    protected function families(User $user): array
    {
        return FamilyMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->with('family')
            ->get()
            ->filter(fn ($m) => $m->family !== null)
            ->map(fn ($m) => [
                'id' => $m->family->ulid,
                'name' => $m->family->name,
                'role' => $m->role,
            ])->values()->all();
    }

    /**
     * Build a patient's sync bundle. When $since is set, only changed items are returned.
     */
    protected function bundle(Patient $patient, User $user, ?Carbon $since): array
    {
        $profile = $patient->load(['family', 'preferredHospital', 'preferredClinic', 'contacts', 'consents'])->toArray();
        $profile['my_role'] = $this->access->roleFor($user, $patient);

        $medQuery = PatientMedication::query()
            ->where('patient_id', $patient->id)
            ->with(['activeDosage', 'dosages', 'schedules', 'administrations']);
        if ($since) {
            $medQuery->where(function ($q) use ($since) {
                $q->where('updated_at', '>', $since)->orWhere('created_at', '>', $since);
            });
        }
        $medications = [
            'items' => $medQuery->orderBy('id')->get()->map->toArray()->values()->all(),
            'removed' => $since ? PatientMedication::onlyTrashed()->where('patient_id', $patient->id)->where('deleted_at', '>', $since)->pluck('ulid')->all() : [],
        ];

        $historyQuery = MedicationHistory::query()
            ->whereHas('medication', fn ($q) => $q->withTrashed()->where('patient_id', $patient->id))
            ->with(['medication' => fn ($q) => $q->withTrashed()]);
        if ($since) {
            $historyQuery->where('created_at', '>', $since);
        }
        $medicationHistory = [
            'items' => $historyQuery->orderBy('id')->get()->map->toArray()->values()->all(),
            'removed' => [],
        ];

        $labsQuery = LabReport::query()->where('patient_id', $patient->id)->with(['results']);
        if ($since) {
            $labsQuery->where(function ($q) use ($since) {
                $q->where('updated_at', '>', $since)
                    ->orWhere('created_at', '>', $since)
                    ->orWhereHas('results', function ($r) use ($since) {
                        $r->withTrashed()->where(function ($w) use ($since) {
                            $w->where('updated_at', '>', $since)
                                ->orWhere('created_at', '>', $since)
                                ->orWhere('deleted_at', '>', $since);
                        });
                    });
            });
        }
        $labs = [
            'items' => $labsQuery->orderBy('id')->get()->map->toArray()->values()->all(),
            'removed' => $since ? LabReport::onlyTrashed()->where('patient_id', $patient->id)->where('deleted_at', '>', $since)->pluck('ulid')->all() : [],
        ];

        $docsQuery = MedicalDocument::query()->where('patient_id', $patient->id)->with(['category', 'currentVersion', 'versions']);
        if ($since) {
            $docsQuery->where(function ($q) use ($since) {
                $q->where('updated_at', '>', $since)->orWhere('created_at', '>', $since);
            });
        }
        $documents = [
            'items' => $docsQuery->orderBy('id')->get()->map->toArray()->values()->all(),
            'removed' => $since ? MedicalDocument::onlyTrashed()->where('patient_id', $patient->id)->where('deleted_at', '>', $since)->pluck('ulid')->all() : [],
        ];

        $timeline = [
            'items' => MedicalTimeline::where('patient_id', $patient->id)->orderBy('event_date')->orderBy('id')->get()->map->toArray()->values()->all(),
            'removed' => [],
        ];

        $appointments = $this->section(Appointment::class, $patient->id, $since, ['procedures', 'hospital', 'clinic', 'doctor']);

        $bundle = [
            'id' => $patient->ulid,
            'profile' => $profile,
            'conditions' => $this->section(MedicalCondition::class, $patient->id, $since),
            'allergies' => $this->section(Allergy::class, $patient->id, $since),
            'medical_history' => $this->section(MedicalHistory::class, $patient->id, $since),
            'procedures' => $this->section(MedicalProcedure::class, $patient->id, $since, ['hospital', 'doctor']),
            'admissions' => $this->section(HospitalAdmission::class, $patient->id, $since, ['hospital']),
            'consultations' => $this->section(ConsultationNote::class, $patient->id, $since, ['hospital', 'clinic']),
            'medications' => $medications,
            'medication_history' => $medicationHistory,
            'appointments' => $appointments,
            'lab_reports' => $labs,
            'vital_signs' => $this->section(VitalSign::class, $patient->id, $since),
            'health_measurements' => $this->sectionWithoutUlid(HealthMeasurement::class, $patient->id, $since),
            'documents' => $documents,
            'timeline' => $timeline,
            'treatment_plans' => $this->section(TreatmentPlan::class, $patient->id, $since),
            'treatment_records' => $this->section(TreatmentRecord::class, $patient->id, $since, ['hospital']),
            'follow_ups' => $this->sectionWithoutUlid(FollowUpAction::class, $patient->id, $since),
            'adverse_reactions' => $this->section(AdverseReaction::class, $patient->id, $since),
        ];

        $hasChanges = $since === null;

        if (! $hasChanges) {
            foreach (['conditions','allergies','medical_history','procedures','admissions','consultations','medications','medication_history','appointments','lab_reports','vital_signs','documents','treatment_plans','treatment_records','follow_ups','adverse_reactions'] as $key) {
                if (! empty($bundle[$key]['items']) || ! empty($bundle[$key]['removed'])) {
                    $hasChanges = true;
                    break;
                }
            }
        }

        $bundle['has_changes'] = $hasChanges;

        return $bundle;
    }

    protected function section(string $modelClass, int $patientId, ?Carbon $since, array $with = []): array
    {
        $query = $modelClass::query()->where('patient_id', $patientId)->with($with);

        if ($since) {
            $query->where(function ($q) use ($since) {
                $q->where('updated_at', '>', $since)->orWhere('created_at', '>', $since);
            });
        }

        $removed = [];

        if ($since && in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
            $removed = $modelClass::onlyTrashed()
                ->where('patient_id', $patientId)
                ->where('deleted_at', '>', $since)
                ->pluck('ulid')
                ->all();
        }

        return [
            'items' => $query->orderBy('id')->get()->map->toArray()->values()->all(),
            'removed' => $removed,
        ];
    }

    protected function sectionWithoutUlid(string $modelClass, int $patientId, ?Carbon $since): array
    {
        $query = $modelClass::query()->where('patient_id', $patientId);

        if ($since) {
            $query->where(function ($q) use ($since) {
                $q->where('updated_at', '>', $since)->orWhere('created_at', '>', $since);
            });
        }

        return [
            'items' => $query->orderBy('id')->get()->map(fn ($m) => array_merge($m->toArray(), ['id' => (string) $m->id]))->values()->all(),
            'removed' => [],
        ];
    }
}
