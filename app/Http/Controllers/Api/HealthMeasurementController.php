<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\HealthMeasurementRequest;
use App\Models\HealthMeasurement;
use App\Models\Patient;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HealthMeasurementController extends ApiController
{
    public function __construct(protected AuditService $audit) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $query = HealthMeasurement::where('patient_id', $patient->id);

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        $this->applyDateRange($query, $request, 'measured_at');
        $this->applySort($query, $request, ['measured_at', 'created_at'], 'measured_at');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(HealthMeasurementRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'createRecord');

        $measurement = HealthMeasurement::create(array_merge($request->validated(), [
            'patient_id' => $patient->id,
            'measured_at' => $request->validated('measured_at') ?? now(),
            'source' => $request->validated('source') ?? 'manual',
            'created_by' => $request->user()->id,
        ]));

        $this->audit->log('health_measurement.created', $patient, $patient->id, $patient->family_id, null, $measurement->toArray(), null, $request->user());

        return $this->created($measurement);
    }

    public function destroy(Request $request, string $measurement): JsonResponse
    {
        $model = HealthMeasurement::findOrFail($measurement);
        $patient = Patient::findOrFail($model->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $old = $model->toArray();
        $model->delete();
        $this->audit->log('health_measurement.deleted', $patient, $patient->id, $patient->family_id, $old, null, null, $request->user());

        return $this->message(__('api.messages.deleted'));
    }
}
