<?php

namespace App\Services;

use App\Models\MedicalDocument;
use App\Models\MedicationDosage;
use App\Models\MedicationHistory;
use App\Models\MedicationSchedule;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\User;
use App\Models\Concerns\PublicId;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MedicationService
{
    public function __construct(
        protected AuditService $audit,
        protected TimelineService $timeline,
    ) {}

    public function create(Patient $patient, User $actor, array $data): PatientMedication
    {
        return DB::transaction(function () use ($patient, $actor, $data) {
            $data = $this->resolveReferences($patient, $data);
            unset($data['id'], $data['patient_id']);

            $med = new PatientMedication;
            $med->fill($data);
            $med->patient_id = $patient->id;
            $med->status = $data['status'] ?? 'active';
            $med->before_after_food = $data['before_after_food'] ?? 'none';
            $med->created_by = $actor->id;
            $med->updated_by = $actor->id;
            $med->save();

            $dosage = null;

            if (! empty($med->current_dosage) && ! empty($med->unit)) {
                $dosage = $this->createDosageVersion($med, [
                    'dosage' => $med->current_dosage,
                    'unit' => $med->unit,
                    'route' => $med->route,
                    'frequency' => $med->frequency,
                    'effective_date' => $med->start_date->toDateString(),
                    'end_date' => null,
                    'is_current' => ! in_array($med->status, ['discontinued', 'completed'], true),
                    'reason' => 'Initial prescription',
                    'prescriber_name' => $med->prescriber_name,
                    'supporting_document_id' => null,
                    'changed_by' => $actor->id,
                ]);
            }

            $this->appendHistory($med, 'created', null, $this->snapshot($med), $med->start_date, 'Initial record', $med->prescriber_name, null, $actor);

            $this->audit->log('patient_medication.created', $med, $patient->id, $patient->family_id, null, $med->toArray(), null, $actor);
            $this->timeline->sync($med);

            return $med->refresh();
        });
    }

    public function update(PatientMedication $med, User $actor, array $data): PatientMedication
    {
        return DB::transaction(function () use ($med, $actor, $data) {
            $patient = Patient::findOrFail($med->patient_id);
            $data = $this->resolveReferences($patient, $data);

            $dosageFields = ['current_dosage', 'unit', 'route', 'frequency'];
            $changedDosage = [];

            foreach ($dosageFields as $field) {
                if (array_key_exists($field, $data) && (string) $data[$field] !== (string) $med->{$field}) {
                    $changedDosage[$field] = $data[$field];
                }
            }

            $statusChange = array_key_exists('status', $data) && $data['status'] !== $med->status ? $data['status'] : null;

            $metadata = Arr::except($data, array_merge($dosageFields, ['status']));
            unset($metadata['id'], $metadata['patient_id']);

            $old = $this->snapshot($med);
            $med->fill($metadata);
            $med->updated_by = $actor->id;
            $med->save();

            if (! empty($changedDosage)) {
                $effective = $data['start_date'] ?? now()->toDateString();
                $this->applyChange($med, $actor, [
                    'dosage' => $changedDosage['current_dosage'] ?? $med->current_dosage,
                    'unit' => $changedDosage['unit'] ?? $med->unit,
                    'route' => $changedDosage['route'] ?? $med->route,
                    'frequency' => $changedDosage['frequency'] ?? $med->frequency,
                    'effective_date' => $effective,
                    'reason' => 'Updated via medication record',
                ]);
            }

            if ($statusChange) {
                $this->applyStatusChange($med, $actor, $statusChange, now()->toDateString(), 'Updated via medication record', null, null);
            }

            $this->audit->log('patient_medication.updated', $med, $patient->id, $patient->family_id, $old, $this->snapshot($med), null, $actor);

            return $med->refresh();
        });
    }

    /**
     * Record a new dosage version. Previous dosage rows are never overwritten.
     */
    public function change(PatientMedication $med, User $actor, array $data): PatientMedication
    {
        return DB::transaction(function () use ($med, $actor, $data) {
            $this->applyChange($med, $actor, $data);

            if (! empty($data['status']) && $data['status'] !== $med->status) {
                $this->applyStatusChange($med, $actor, $data['status'], $data['effective_date'], $data['reason'] ?? null, $data['prescriber_name'] ?? null, null);
            }

            return $med->refresh();
        });
    }

    public function discontinue(PatientMedication $med, User $actor, array $data): PatientMedication
    {
        return DB::transaction(function () use ($med, $actor, $data) {
            $supportingId = ! empty($data['supporting_document_id'])
                ? $this->resolveSupportingDocument($med, $data['supporting_document_id'])
                : null;

            $this->applyStatusChange(
                $med,
                $actor,
                'discontinued',
                $data['effective_date'] ?? now()->toDateString(),
                $data['reason'] ?? null,
                $data['prescriber_name'] ?? null,
                $supportingId
            );

            return $med->refresh();
        });
    }

    public function delete(PatientMedication $med, User $actor): void
    {
        DB::transaction(function () use ($med, $actor) {
            $this->audit->log('patient_medication.deleted', $med, $med->patient_id, null, $med->toArray(), null, null, $actor);
            $med->delete();
            $this->timeline->remove($med);
        });
    }

    public function addSchedule(PatientMedication $med, User $actor, array $data): MedicationSchedule
    {
        $schedule = $med->schedules()->create([
            'dosage_id' => $med->activeDosage()->value('id'),
            'time_of_day' => $data['time_of_day'],
            'dose_amount' => $data['dose_amount'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'active' => $data['active'] ?? true,
        ]);

        $this->audit->log('medication_schedule.created', $med, $med->patient_id, null, null, $schedule->toArray(), null, $actor);

        return $schedule;
    }

    public function removeSchedule(MedicationSchedule $schedule, User $actor): void
    {
        $med = $schedule->medication;
        $old = $schedule->toArray();
        $schedule->delete();
        $this->audit->log('medication_schedule.deleted', $med, $med->patient_id, null, $old, null, null, $actor);
    }

    protected function applyChange(PatientMedication $med, User $actor, array $data): MedicationDosage
    {
        $patient = Patient::findOrFail($med->patient_id);
        $effective = Carbon::parse($data['effective_date'] ?? now());
        $current = MedicationDosage::where('patient_medication_id', $med->id)->where('is_current', true)->first();

        if ($current && $effective->lt($current->effective_date)) {
            throw ValidationException::withMessages([
                'effective_date' => [__('api.messages.validation_failed')],
            ]);
        }

        $previous = $this->snapshot($med);
        $supportingId = ! empty($data['supporting_document_id'])
            ? $this->resolveSupportingDocument($med, $data['supporting_document_id'])
            : null;

        $dosage = DB::transaction(function () use ($med, $actor, $data, $effective, $current, $previous, $supportingId, $patient) {
            if ($current) {
                $current->forceFill([
                    'is_current' => false,
                    'end_date' => $effective->toDateString(),
                ])->save();
            }

            $dosage = $this->createDosageVersion($med, [
                'dosage' => $data['dosage'],
                'unit' => $data['unit'],
                'route' => $data['route'] ?? $med->route,
                'frequency' => $data['frequency'] ?? $med->frequency,
                'instructions' => $data['instructions'] ?? null,
                'effective_date' => $effective->toDateString(),
                'end_date' => null,
                'is_current' => true,
                'reason' => $data['reason'] ?? null,
                'prescriber_name' => $data['prescriber_name'] ?? $med->prescriber_name,
                'supporting_document_id' => $supportingId,
                'changed_by' => $actor->id,
            ]);

            $med->forceFill([
                'current_dosage' => $data['dosage'],
                'unit' => $data['unit'],
                'route' => $data['route'] ?? $med->route,
                'frequency' => $data['frequency'] ?? $med->frequency,
                'updated_by' => $actor->id,
            ]);

            if (! empty($data['status']) && $data['status'] === 'active' && $med->status !== 'active') {
                $med->status = 'active';
                $med->end_date = null;
            }

            $med->save();

            $this->appendHistory(
                $med,
                'dosage_change',
                $previous,
                $this->snapshot($med),
                $effective,
                $data['reason'] ?? null,
                $data['prescriber_name'] ?? $med->prescriber_name,
                $supportingId,
                $actor
            );

            $this->audit->log('patient_medication.dosage_changed', $med, $patient->id, $patient->family_id, $previous, $this->snapshot($med), $data['reason'] ?? null, $actor);
            $this->timeline->sync($med);

            return $dosage;
        });

        return $dosage;
    }

    protected function applyStatusChange(
        PatientMedication $med,
        User $actor,
        string $status,
        string $effectiveDate,
        ?string $reason,
        ?string $prescriber,
        ?int $supportingId,
    ): void {
        $patient = Patient::findOrFail($med->patient_id);
        $effective = Carbon::parse($effectiveDate);
        $previous = $this->snapshot($med);

        $med->status = $status;
        if (in_array($status, ['discontinued', 'completed'], true)) {
            $med->end_date = $effective->toDateString();
        } elseif ($status === 'active') {
            $med->end_date = null;
        }
        $med->updated_by = $actor->id;
        $med->save();

        if (in_array($status, ['discontinued', 'completed'], true)) {
            MedicationDosage::where('patient_medication_id', $med->id)
                ->where('is_current', true)
                ->update(['is_current' => false, 'end_date' => $effective->toDateString()]);
        }

        $type = match ($status) {
            'discontinued' => 'discontinued',
            'active' => 'restarted',
            default => 'status_change',
        };

        $this->appendHistory($med, $type, $previous, $this->snapshot($med), $effective, $reason, $prescriber, $supportingId, $actor);
        $this->audit->log('patient_medication.status_changed', $med, $patient->id, $patient->family_id, $previous, $this->snapshot($med), $reason, $actor);
        $this->timeline->sync($med);
    }

    protected function createDosageVersion(PatientMedication $med, array $attributes): MedicationDosage
    {
        return MedicationDosage::create(array_merge($attributes, [
            'patient_medication_id' => $med->id,
        ]));
    }

    protected function appendHistory(
        PatientMedication $med,
        string $changeType,
        ?array $previous,
        ?array $new,
        mixed $effectiveDate,
        ?string $reason,
        ?string $prescriber,
        ?int $supportingId,
        User $actor,
    ): MedicationHistory {
        $history = MedicationHistory::create([
            'patient_medication_id' => $med->id,
            'change_type' => $changeType,
            'previous_values' => $previous,
            'new_values' => $new,
            'effective_date' => Carbon::parse($effectiveDate)->toDateString(),
            'reason' => $reason,
            'prescriber_name' => $prescriber,
            'supporting_document_id' => $supportingId,
            'changed_by' => $actor->id,
        ]);

        try {
            $this->timeline->sync($history);
        } catch (\Throwable) {
            // Timeline enrichment must never fail the medication transaction.
        }

        return $history;
    }

    protected function snapshot(PatientMedication $med): array
    {
        return [
            'dosage' => $med->current_dosage,
            'unit' => $med->unit,
            'route' => $med->route,
            'frequency' => $med->frequency,
            'before_after_food' => $med->before_after_food,
            'status' => $med->status,
            'start_date' => $med->start_date?->toDateString(),
            'end_date' => $med->end_date?->toDateString(),
        ];
    }

    protected function resolveReferences(Patient $patient, array $data): array
    {
        $model = new PatientMedication;
        $data = $model->resolvePublicForeignKeys($data);

        if (! empty($data['catalog_id'])) {
            $catalog = \App\Models\MedicationCatalog::find($data['catalog_id']);
            if ($catalog && $catalog->family_id !== null && (int) $catalog->family_id !== (int) $patient->family_id) {
                throw ValidationException::withMessages(['catalog_id' => [__('api.messages.invalid_reference')]]);
            }
        }

        if (! empty($data['prescribing_doctor_id'])) {
            $doctor = \App\Models\Doctor::find($data['prescribing_doctor_id']);
            if ($doctor && $doctor->family_id !== null && (int) $doctor->family_id !== (int) $patient->family_id) {
                throw ValidationException::withMessages(['prescribing_doctor_id' => [__('api.messages.invalid_reference')]]);
            }
        }

        if (! empty($data['prescription_document_id'])) {
            $doc = MedicalDocument::find($data['prescription_document_id']);
            if ($doc && (int) $doc->patient_id !== (int) $patient->id) {
                throw ValidationException::withMessages(['prescription_document_id' => [__('api.messages.invalid_reference')]]);
            }
        }

        return $data;
    }

    protected function resolveSupportingDocument(PatientMedication $med, string $ulid): int
    {
        $id = PublicId::toId(MedicalDocument::class, $ulid, 'supporting_document_id');
        $doc = MedicalDocument::find($id);

        if (! $doc || (int) $doc->patient_id !== (int) $med->patient_id) {
            throw ValidationException::withMessages(['supporting_document_id' => [__('api.messages.invalid_reference')]]);
        }

        return $id;
    }
}
