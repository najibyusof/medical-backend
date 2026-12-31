<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\VitalSignRequest;
use App\Models\Patient;
use App\Models\VitalSign;
use App\Services\VitalSignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VitalSignController extends ApiController
{
    public function __construct(protected VitalSignService $vitals) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $query = VitalSign::query()->where('patient_id', $patient->id);

        if ($source = $request->query('source')) {
            $query->where('source', $source);
        }

        $this->applyDateRange($query, $request, 'measured_at');
        $this->applySort($query, $request, ['measured_at', 'created_at'], 'measured_at');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(VitalSignRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'createRecord');

        $vital = $this->vitals->record($patient, $request->user(), $request->validated());

        return $this->created($vital);
    }

    public function show(VitalSign $vitalSign): JsonResponse
    {
        $patient = Patient::findOrFail($vitalSign->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->ok($vitalSign);
    }

    public function update(VitalSignRequest $request, VitalSign $vitalSign): JsonResponse
    {
        $patient = Patient::findOrFail($vitalSign->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $vital = $this->vitals->update($vitalSign, $request->user(), $request->validated());

        return $this->ok($vital, __('api.messages.updated'));
    }

    public function destroy(Request $request, VitalSign $vitalSign): JsonResponse
    {
        $patient = Patient::findOrFail($vitalSign->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $this->vitals->delete($vitalSign, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function trends(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $metrics = $request->query('metrics', []);
        if (is_string($metrics)) {
            $metrics = array_values(array_filter(array_map('trim', explode(',', $metrics))));
        }
        if (empty($metrics)) {
            $metrics = ['systolic', 'diastolic', 'heart_rate', 'blood_glucose', 'weight_kg', 'bmi', 'temperature_c', 'spo2'];
        }

        return $this->ok([
            'metrics' => $this->vitals->trends($patient, (array) $metrics, $request->query('date_from'), $request->query('date_to')),
            'generated_at' => now()->toIso8601String(),
        ]);
    }
}
