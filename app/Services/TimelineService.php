<?php

namespace App\Services;

use App\Models\ConsultationNote;
use App\Models\MedicalTimeline;
use App\Models\MedicationHistory;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\VitalSign;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class TimelineService
{
    /**
     * Create or update the timeline entry for a clinical record.
     */
    public function sync(Model $model): ?MedicalTimeline
    {
        $config = config('timeline.map.'.$model::class);

        if (! $config) {
            return null;
        }

        if (method_exists($model, 'trashed') && $model->trashed()) {
            $this->remove($model);

            return null;
        }

        $patientId = $this->patientIdFor($model, $config);

        if (! $patientId) {
            return null;
        }

        [$title, $summary] = $this->describe($model, $config);

        if ($title === null || $title === '') {
            return null;
        }

        $date = $model->{$config['date'] ?? ''}
            ?? (isset($config['fallback_date']) ? $model->{$config['fallback_date']} : null)
            ?? now();

        return MedicalTimeline::updateOrCreate(
            [
                'source_type' => $model::class,
                'source_id' => $model->getKey(),
                'event_type' => $config['event_type'],
            ],
            [
                'patient_id' => $patientId,
                'event_date' => Carbon::parse($date)->toDateString(),
                'title' => Str::limit($title, 250, ''),
                'summary' => $summary ? Str::limit($summary, 1000, '') : null,
                'source_reference' => $this->sourceReference($model),
            ]
        );
    }

    public function remove(Model $model): void
    {
        MedicalTimeline::where('source_type', $model::class)
            ->where('source_id', $model->getKey())
            ->delete();
    }

    public function sourceReference(Model $model): string
    {
        return class_basename($model).':'.($model->ulid ?? $model->getKey());
    }

    /**
     * Rebuild timeline entries for one patient from source tables.
     */
    public function rebuild(Patient $patient): int
    {
        MedicalTimeline::where('patient_id', $patient->id)->delete();
        $count = 0;

        foreach (array_keys(config('timeline.map', [])) as $class) {
            if ($class === MedicationHistory::class) {
                $records = MedicationHistory::query()
                    ->whereHas('medication', fn ($q) => $q->withTrashed()->where('patient_id', $patient->id))
                    ->get();
            } else {
                $records = $class::query()->where('patient_id', $patient->id)->get();
            }

            foreach ($records as $record) {
                if ($this->sync($record)) {
                    $count++;
                }
            }
        }

        return $count;
    }

    protected function patientIdFor(Model $model, array $config): ?int
    {
        if (isset($config['patient_via'])) {
            $parts = explode('.', $config['patient_via']);
            $value = $model;
            foreach ($parts as $part) {
                $value = $value?->{$part};
            }

            return $value ? (int) $value : null;
        }

        return isset($model->patient_id) ? (int) $model->patient_id : null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    protected function describe(Model $model, array $config): array
    {
        if ($model instanceof ConsultationNote) {
            $title = 'Consultation'.($model->department ? ' - '.$model->department : '');

            return [$title, $model->diagnosis ?? $model->symptoms];
        }

        if ($model instanceof VitalSign) {
            $parts = [];
            if ($model->systolic && $model->diastolic) {
                $parts[] = "BP {$model->systolic}/{$model->diastolic} mmHg";
            }
            if ($model->heart_rate) {
                $parts[] = "HR {$model->heart_rate} bpm";
            }
            if ($model->blood_glucose) {
                $parts[] = "Glucose {$model->blood_glucose}";
            }
            if ($model->weight_kg) {
                $parts[] = "Weight {$model->weight_kg} kg";
            }
            if ($model->spo2) {
                $parts[] = "SpO2 {$model->spo2}%";
            }
            if ($model->temperature_c) {
                $parts[] = "Temp {$model->temperature_c} C";
            }

            return ['Vital signs', implode(', ', $parts) ?: $model->notes];
        }

        if ($model instanceof PatientMedication) {
            $summary = trim(implode(' ', array_filter([
                $model->current_dosage,
                $model->unit,
                $model->frequency,
                $model->status !== 'active' ? '('.$model->status.')' : null,
            ])));

            return [$model->medication_name, $summary ?: $model->notes];
        }

        if ($model instanceof MedicationHistory) {
            $med = $model->medication;

            return ['Medication change: '.($med?->medication_name ?? 'Medication'), Str::headline($model->change_type).($model->reason ? ' - '.$model->reason : '')];
        }

        $title = isset($config['title']) ? $model->{$config['title']} : class_basename($model);
        $summary = isset($config['summary']) ? $model->{$config['summary']} : null;

        return [$title, $summary];
    }
}
