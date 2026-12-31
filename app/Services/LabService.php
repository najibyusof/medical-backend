<?php

namespace App\Services;

use App\Models\Hospital;
use App\Models\Clinic;
use App\Models\LabReport;
use App\Models\LabResult;
use App\Models\LabTestCatalog;
use App\Models\MedicalDocument;
use App\Models\Patient;
use App\Models\RecordCorrection;
use App\Models\User;
use App\Models\Concerns\PublicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LabService
{
    public function __construct(
        protected AuditService $audit,
        protected TimelineService $timeline,
    ) {}

    public function createReport(Patient $patient, User $actor, array $data): LabReport
    {
        return DB::transaction(function () use ($patient, $actor, $data) {
            $results = $data['results'] ?? [];
            unset($data['results']);

            $data = $this->resolveReportReferences($patient, $data);

            $report = new LabReport;
            $report->fill($data);
            $report->patient_id = $patient->id;
            $report->verification_status = 'unverified';
            $report->created_by = $actor->id;
            $report->updated_by = $actor->id;
            $report->save();

            foreach ($results as $resultData) {
                $this->createResultRow($report, $patient, $actor, $resultData);
            }

            $this->audit->log('lab_report.created', $report, $patient->id, $patient->family_id, null, [
                'laboratory_name' => $report->laboratory_name,
                'report_date' => $report->report_date?->toDateString(),
                'results' => count($results),
            ], null, $actor);

            $this->timeline->sync($report);

            return $report->load('results');
        });
    }

    public function updateReport(LabReport $report, User $actor, array $data): LabReport
    {
        return DB::transaction(function () use ($report, $actor, $data) {
            $patient = Patient::findOrFail($report->patient_id);
            unset($data['results']);
            $data = $this->resolveReportReferences($patient, $data);

            $old = $report->only(['laboratory_name', 'report_date', 'lab_number', 'notes', 'verification_status']);
            $report->fill($data);
            $report->updated_by = $actor->id;
            $report->save();

            $this->audit->log('lab_report.updated', $report, $patient->id, $patient->family_id, $old, $report->only(['laboratory_name', 'report_date', 'lab_number', 'notes', 'verification_status']), null, $actor);
            $this->timeline->sync($report);

            return $report->refresh();
        });
    }

    public function deleteReport(LabReport $report, User $actor): void
    {
        DB::transaction(function () use ($report, $actor) {
            $old = $report->only(['laboratory_name', 'report_date']);
            LabResult::where('lab_report_id', $report->id)->delete();
            $report->delete();

            $this->audit->log('lab_report.deleted', $report, $report->patient_id, null, $old, null, null, $actor);
            $this->timeline->remove($report);
        });
    }

    public function addResult(LabReport $report, User $actor, array $data): LabResult
    {
        $patient = Patient::findOrFail($report->patient_id);

        return DB::transaction(function () use ($report, $patient, $actor, $data) {
            $result = $this->createResultRow($report, $patient, $actor, $data);
            $this->audit->log('lab_result.created', $result, $patient->id, $patient->family_id, null, $this->auditResult($result), null, $actor);

            return $result->refresh();
        });
    }

    public function updateResult(LabResult $result, User $actor, array $data): LabResult
    {
        $patient = Patient::findOrFail($result->patient_id);

        return DB::transaction(function () use ($result, $patient, $actor, $data) {
            $old = $this->auditResult($result);
            $data = $this->prepareResultData($patient, $result->lab_report_id, $result, $data);
            $result->fill($data);
            $result->updated_by = $actor->id;
            $result->flag = $this->computeFlag($result->result_numeric, $result->reference_low, $result->reference_high, $result->flag);
            $result->save();

            $this->audit->log('lab_result.updated', $result, $patient->id, $patient->family_id, $old, $this->auditResult($result), null, $actor);

            return $result->refresh();
        });
    }

    public function deleteResult(LabResult $result, User $actor): void
    {
        DB::transaction(function () use ($result, $actor) {
            $old = $this->auditResult($result);
            $result->delete();
            $this->audit->log('lab_result.deleted', $result, $result->patient_id, null, $old, null, null, $actor);
        });
    }

    /**
     * Correct a result. Original values are preserved in record_corrections.
     */
    public function correctResult(LabResult $result, User $actor, array $data): array
    {
        $patient = Patient::findOrFail($result->patient_id);

        return DB::transaction(function () use ($result, $patient, $actor, $data) {
            $original = [
                'result_value' => $result->result_value,
                'result_numeric' => $result->result_numeric,
                'unit' => $result->unit,
                'reference_range_text' => $result->reference_range_text,
                'reference_low' => $result->reference_low,
                'reference_high' => $result->reference_high,
                'flag' => $result->flag,
            ];

            $evidenceId = null;
            if (! empty($data['evidence_document_id'])) {
                $evidenceId = PublicId::toId(MedicalDocument::class, $data['evidence_document_id'], 'evidence_document_id');
                $doc = MedicalDocument::find($evidenceId);
                if (! $doc || (int) $doc->patient_id !== (int) $patient->id) {
                    throw ValidationException::withMessages(['evidence_document_id' => [__('api.messages.invalid_reference')]]);
                }
            }

            $corrected = [
                'result_value' => $data['corrected_value'],
                'result_numeric' => $data['corrected_numeric'] ?? (is_numeric($data['corrected_value']) ? (float) $data['corrected_value'] : $result->result_numeric),
                'unit' => $data['corrected_unit'] ?? $result->unit,
                'reference_range_text' => $data['corrected_reference_range_text'] ?? $result->reference_range_text,
                'reference_low' => $data['corrected_reference_low'] ?? $result->reference_low,
                'reference_high' => $data['corrected_reference_high'] ?? $result->reference_high,
            ];

            $corrected['flag'] = $this->computeFlag($corrected['result_numeric'], $corrected['reference_low'], $corrected['reference_high']);

            $result->fill($corrected);
            $result->verification_status = 'corrected';
            $result->updated_by = $actor->id;
            $result->save();

            $correction = RecordCorrection::create([
                'patient_id' => $patient->id,
                'correctable_type' => LabResult::class,
                'correctable_id' => $result->id,
                'original_values' => $original,
                'corrected_values' => $corrected,
                'reason' => $data['reason'],
                'evidence_document_id' => $evidenceId,
                'corrected_by' => $actor->id,
                'created_at' => now(),
            ]);

            $this->audit->log('lab_result.corrected', $result, $patient->id, $patient->family_id, $original, $corrected, $data['reason'], $actor);

            return ['result' => $result->refresh(), 'correction' => $correction];
        });
    }

    /**
     * Build historical comparison structure for selected parameters.
     *
     * @param  array<int, string>  $parameters  parameter codes or names
     */
    public function comparison(Patient $patient, array $parameters, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = LabResult::query()
            ->where('patient_id', $patient->id)
            ->with(['report' => fn ($q) => $q->withTrashed()->select('id', 'laboratory_name', 'report_date')])
            ->orderBy('test_date')
            ->orderBy('id');

        if (! empty($parameters)) {
            $query->where(function ($q) use ($parameters) {
                foreach ($parameters as $i => $param) {
                    $method = $i === 0 ? 'where' : 'orWhere';
                    $q->{$method}('parameter_code', $param)
                        ->orWhere('parameter_name', 'like', $param);
                }
            });
        }

        if ($dateFrom) {
            $query->whereDate('test_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('test_date', '<=', $dateTo);
        }

        $groups = $query->get()->groupBy(fn (LabResult $r) => $r->parameter_code ?: mb_strtolower($r->parameter_name));

        $series = [];

        foreach ($groups as $key => $results) {
            $units = $results->pluck('unit')->filter()->unique()->values();
            $unitCompatible = $units->count() <= 1;
            $numericPoints = $results->filter(fn ($r) => $r->result_numeric !== null);

            $points = $results->map(fn (LabResult $r) => [
                'result_id' => $r->ulid,
                'report_id' => $r->report?->ulid,
                'test_date' => $r->test_date?->toDateString(),
                'value' => $r->result_value,
                'value_numeric' => $r->result_numeric,
                'unit' => $r->unit,
                'reference_range_text' => $r->reference_range_text,
                'reference_low' => $r->reference_low,
                'reference_high' => $r->reference_high,
                'flag' => $r->flag,
                'laboratory' => $r->report?->laboratory_name,
                'verification_status' => $r->verification_status,
            ])->values()->all();

            $trend = null;
            $notes = [];

            if (! $unitCompatible) {
                $notes[] = 'Results use different units ('.implode(', ', $units->all()).'). They are not converted or compared. No trend is calculated.';
            } elseif ($numericPoints->count() >= 2) {
                $first = $numericPoints->first();
                $last = $numericPoints->last();
                $diff = $last->result_numeric - $first->result_numeric;
                $trend = [
                    'first_value' => $first->result_numeric,
                    'last_value' => $last->result_numeric,
                    'change' => round($diff, 4),
                    'direction' => abs($diff) < 1e-9 ? 'stable' : ($diff > 0 ? 'increased' : 'decreased'),
                    'first_date' => $first->test_date?->toDateString(),
                    'last_date' => $last->test_date?->toDateString(),
                    'comparable_units' => true,
                ];
            } elseif ($numericPoints->count() === 1) {
                $notes[] = 'Only one numeric result is available. A trend needs at least two results.';
            }

            if ($results->contains(fn ($r) => $r->flag === 'unknown')) {
                $notes[] = 'Some results have no numeric value or reference range.';
            }

            $series[] = [
                'parameter' => $results->first()->parameter_name,
                'parameter_code' => $results->first()->parameter_code,
                'units' => $units->all(),
                'unit_compatible' => $unitCompatible,
                'count' => $results->count(),
                'points' => $points,
                'trend' => $trend,
                'notes' => $notes,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'parameters_requested' => array_values($parameters),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'series' => $series,
            'disclaimer' => 'Descriptive comparison of recorded values only. It is not a diagnosis. Reference ranges are laboratory-specific.',
        ];
    }

    protected function createResultRow(LabReport $report, Patient $patient, User $actor, array $data): LabResult
    {
        $data['test_date'] = $data['test_date'] ?? $report->report_date?->toDateString();
        $data = $this->prepareResultData($patient, $report->id, null, $data);

        $result = new LabResult;
        $result->fill($data);
        $result->lab_report_id = $report->id;
        $result->patient_id = $patient->id;
        $result->verification_status = 'unverified';
        $result->created_by = $actor->id;
        $result->updated_by = $actor->id;
        $result->flag = $this->computeFlag($result->result_numeric, $result->reference_low, $result->reference_high, $result->flag ?? 'unknown');
        $result->save();

        return $result;
    }

    protected function prepareResultData(Patient $patient, int $reportId, ?LabResult $existing, array $data): array
    {
        unset($data['id'], $data['patient_id'], $data['lab_report_id']);

        if (! empty($data['lab_test_catalog_id'])) {
            $catalogId = PublicId::toId(LabTestCatalog::class, $data['lab_test_catalog_id'], 'lab_test_catalog_id');
            $catalog = LabTestCatalog::find($catalogId);

            if ($catalog) {
                $data['lab_test_catalog_id'] = $catalog->id;

                if ($existing === null) {
                    $data['parameter_name'] = $data['parameter_name'] ?? $catalog->name;
                    $data['parameter_code'] = $data['parameter_code'] ?? $catalog->code;
                    $data['unit'] = $data['unit'] ?? $catalog->default_unit;
                    if (! isset($data['reference_low'])) {
                        $data['reference_low'] = $catalog->default_reference_low;
                    }
                    if (! isset($data['reference_high'])) {
                        $data['reference_high'] = $catalog->default_reference_high;
                    }
                    $data['reference_range_text'] = $data['reference_range_text'] ?? $catalog->default_reference_text;
                }
            }
        }

        if ((! isset($data['result_numeric']) || $data['result_numeric'] === null) && isset($data['result_value']) && is_numeric($data['result_value'])) {
            $data['result_numeric'] = (float) $data['result_value'];
        }

        if (isset($data['reference_low']) && $data['reference_low'] !== null) {
            $data['reference_low'] = (float) $data['reference_low'];
        }
        if (isset($data['reference_high']) && $data['reference_high'] !== null) {
            $data['reference_high'] = (float) $data['reference_high'];
        }

        if (empty($data['reference_range_text']) && (isset($data['reference_low']) || isset($data['reference_high']))) {
            $data['reference_range_text'] = trim(($data['reference_low'] ?? '').' - '.($data['reference_high'] ?? ''));
        }

        return $data;
    }

    public function computeFlag(?float $numeric, ?float $low, ?float $high, string $current = 'unknown'): string
    {
        if ($numeric === null) {
            return 'unknown';
        }

        if ($low !== null && $numeric < $low) {
            return 'low';
        }

        if ($high !== null && $numeric > $high) {
            return 'high';
        }

        if ($low !== null || $high !== null) {
            return 'normal';
        }

        return $current === 'abnormal' ? 'abnormal' : 'unknown';
    }

    protected function resolveReportReferences(Patient $patient, array $data): array
    {
        unset($data['id'], $data['patient_id'], $data['created_by'], $data['updated_by'], $data['verification_status']);

        foreach (['hospital_id' => Hospital::class, 'clinic_id' => Clinic::class] as $field => $class) {
            if (! empty($data[$field])) {
                $id = PublicId::toId($class, $data[$field], $field);
                $entity = $class::find($id);
                if ($entity && $entity->family_id !== null && (int) $entity->family_id !== (int) $patient->family_id) {
                    throw ValidationException::withMessages([$field => [__('api.messages.invalid_reference')]]);
                }
                $data[$field] = $id;
            }
        }

        if (! empty($data['document_id'])) {
            $id = PublicId::toId(MedicalDocument::class, $data['document_id'], 'document_id');
            $doc = MedicalDocument::find($id);
            if (! $doc || (int) $doc->patient_id !== (int) $patient->id) {
                throw ValidationException::withMessages(['document_id' => [__('api.messages.invalid_reference')]]);
            }
            $data['document_id'] = $id;
        }

        return $data;
    }

    protected function auditResult(LabResult $result): array
    {
        return $result->only(['parameter_name', 'result_value', 'unit', 'reference_range_text', 'flag', 'verification_status', 'test_date']);
    }
}
