<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\LabReportRequest;
use App\Http\Requests\LabResultRequest;
use App\Models\LabReport;
use App\Models\Patient;
use App\Services\LabService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LabReportController extends ApiController
{
    public function __construct(protected LabService $labs) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $query = LabReport::query()
            ->where('patient_id', $patient->id)
            ->withCount('results')
            ->with(['results', 'document']);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('laboratory_name', 'like', '%'.$search.'%')
                    ->orWhere('lab_number', 'like', '%'.$search.'%');
            });
        }

        if ($status = $request->query('verification_status')) {
            $query->where('verification_status', $status);
        }

        $this->applyDateRange($query, $request, 'report_date');
        $this->applySort($query, $request, ['report_date', 'created_at'], 'report_date');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(LabReportRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'createRecord');

        $report = $this->labs->createReport($patient, $request->user(), $request->validated());

        return $this->created($report);
    }

    public function show(LabReport $labReport): JsonResponse
    {
        $patient = Patient::findOrFail($labReport->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->ok($labReport->load(['results', 'document']));
    }

    public function update(LabReportRequest $request, LabReport $labReport): JsonResponse
    {
        $patient = Patient::findOrFail($labReport->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $report = $this->labs->updateReport($labReport, $request->user(), $request->validated());

        return $this->ok($report, __('api.messages.updated'));
    }

    public function destroy(Request $request, LabReport $labReport): JsonResponse
    {
        $patient = Patient::findOrFail($labReport->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $this->labs->deleteReport($labReport, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function results(Request $request, LabReport $labReport): JsonResponse
    {
        $patient = Patient::findOrFail($labReport->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->ok($labReport->results()->with('catalog')->orderBy('id')->get());
    }

    public function storeResult(LabResultRequest $request, LabReport $labReport): JsonResponse
    {
        $patient = Patient::findOrFail($labReport->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $result = $this->labs->addResult($labReport, $request->user(), $request->validated());

        return $this->created($result->load('catalog'));
    }

    public function comparison(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $parameters = $request->query('parameters', []);
        if (is_string($parameters)) {
            $parameters = array_values(array_filter(array_map('trim', explode(',', $parameters))));
        }
        if (! is_array($parameters)) {
            $parameters = [];
        }

        $data = $this->labs->comparison(
            $patient,
            $parameters,
            $request->query('date_from'),
            $request->query('date_to')
        );

        return $this->ok($data);
    }
}
