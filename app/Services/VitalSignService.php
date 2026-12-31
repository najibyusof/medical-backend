<?php

namespace App\Services;

use App\Models\ClinicalReferenceRange;
use App\Models\Patient;
use App\Models\User;
use App\Models\VitalSign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VitalSignService
{
    public array $metricColumns = [
        'systolic' => 'systolic',
        'diastolic' => 'diastolic',
        'heart_rate' => 'heart_rate',
        'blood_glucose' => 'blood_glucose',
        'weight_kg' => 'weight_kg',
        'height_cm' => 'height_cm',
        'temperature_c' => 'temperature_c',
        'spo2' => 'spo2',
        'bmi' => 'bmi',
    ];

    public function __construct(
        protected AuditService $audit,
        protected TimelineService $timeline,
    ) {}

    public function record(Patient $patient, User $actor, array $data): VitalSign
    {
        return DB::transaction(function () use ($patient, $actor, $data) {
            $data = $this->prepare($data);

            if (! $this->hasAnyValue($data)) {
                throw ValidationException::withMessages(['systolic' => [__('validation.required', ['attribute' => 'measurement'])] ]);
            }

            $vital = new VitalSign;
            $vital->fill($data);
            $vital->patient_id = $patient->id;
            $vital->source = $data['source'] ?? 'manual';
            $vital->measured_at = $data['measured_at'] ?? now();
            $vital->recorded_by = $actor->id;
            $vital->created_by = $actor->id;
            $vital->abnormal_flags = $this->evaluateFlags($vital);
            $vital->save();

            $this->audit->log('vital_sign.created', $vital, $patient->id, $patient->family_id, null, $this->auditValues($vital), null, $actor);
            $this->timeline->sync($vital);

            return $vital->refresh();
        });
    }

    public function update(VitalSign $vital, User $actor, array $data): VitalSign
    {
        return DB::transaction(function () use ($vital, $actor, $data) {
            $data = $this->prepare($data);
            $old = $this->auditValues($vital);

            $vital->fill($data);
            $vital->abnormal_flags = $this->evaluateFlags($vital);
            $vital->save();

            $this->audit->log('vital_sign.updated', $vital, $vital->patient_id, null, $old, $this->auditValues($vital), null, $actor);
            $this->timeline->sync($vital);

            return $vital->refresh();
        });
    }

    public function delete(VitalSign $vital, User $actor): void
    {
        DB::transaction(function () use ($vital, $actor) {
            $old = $this->auditValues($vital);
            $vital->delete();
            $this->audit->log('vital_sign.deleted', $vital, $vital->patient_id, null, $old, null, null, $actor);
            $this->timeline->remove($vital);
        });
    }

    /**
     * Flags are informational only, based on configurable reference ranges.
     *
     * @return array<int, array<string, mixed>>
     */
    public function evaluateFlags(VitalSign $vital): array
    {
        $flags = [];
        $ranges = ClinicalReferenceRange::query()->where('active', true)->get();

        foreach ($this->metricColumns as $metric => $column) {
            $value = $vital->{$column};

            if ($value === null) {
                continue;
            }

            $candidates = $ranges->where('metric', $metric);

            if ($candidates->isEmpty()) {
                continue;
            }

            $context = $metric === 'blood_glucose' ? ($vital->blood_glucose_context ?? 'random') : null;
            $range = $context ? $candidates->firstWhere('context', $context) : null;
            $range ??= $candidates->firstWhere('context', null) ?? $candidates->first();

            if (! $range) {
                continue;
            }

            $status = 'normal';

            if ($range->min_value !== null && $value < $range->min_value) {
                $status = 'low';
            } elseif ($range->max_value !== null && $value > $range->max_value) {
                $status = 'high';
            }

            if ($status !== 'normal') {
                $flags[] = [
                    'metric' => $metric,
                    'label' => $range->label,
                    'value' => $value,
                    'unit' => $range->unit,
                    'status' => $status,
                    'reference_min' => $range->min_value,
                    'reference_max' => $range->max_value,
                    'note' => 'Outside the configured reference range. This flag is not a diagnosis.',
                ];
            }
        }

        return $flags;
    }

    /**
     * @param  array<int, string>  $metrics
     * @return array<string, array<int, array{measured_at: string, value: float}>>
     */
    public function trends(Patient $patient, array $metrics, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $metrics = array_values(array_filter($metrics, fn ($m) => isset($this->metricColumns[$m])));
        $result = [];

        foreach ($metrics as $metric) {
            $column = $this->metricColumns[$metric];
            $query = VitalSign::query()
                ->where('patient_id', $patient->id)
                ->whereNotNull($column)
                ->orderBy('measured_at');

            if ($dateFrom) {
                $query->whereDate('measured_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $query->whereDate('measured_at', '<=', $dateTo);
            }

            $result[$metric] = $query->get(['measured_at', $column])->map(fn ($v) => [
                'measured_at' => Carbon::parse($v->measured_at)->toIso8601String(),
                'value' => (float) $v->{$column},
            ])->values()->all();
        }

        return $result;
    }

    protected function prepare(array $data): array
    {
        unset($data['id'], $data['patient_id'], $data['recorded_by'], $data['created_by'], $data['abnormal_flags'], $data['bmi']);

        $weight = $data['weight_kg'] ?? null;
        $height = $data['height_cm'] ?? null;

        if ($weight && $height && (float) $height > 0) {
            $data['bmi'] = round((float) $weight / (((float) $height / 100) ** 2), 1);
        }

        return $data;
    }

    protected function hasAnyValue(array $data): bool
    {
        foreach ($this->metricColumns as $metric => $column) {
            if (isset($data[$column]) && $data[$column] !== '') {
                return true;
            }
        }

        return false;
    }

    protected function auditValues(VitalSign $vital): array
    {
        return $vital->only(array_values($this->metricColumns) + [0 => 'notes', 1 => 'source']);
    }
}
