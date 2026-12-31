<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AppointmentProcedureRequest;
use App\Http\Requests\AppointmentRequest;
use App\Models\Appointment;
use App\Models\AppointmentProcedure;
use App\Models\Patient;
use App\Services\AuditService;
use App\Services\ClinicalRecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AppointmentController extends RecordController
{
    protected string $modelClass = Appointment::class;
    protected string $requestClass = AppointmentRequest::class;
    protected array $searchable = ['title', 'doctor_name', 'purpose', 'department'];
    protected array $with = ['procedures', 'hospital', 'clinic', 'doctor'];
    protected array $filters = ['status' => 'status', 'appointment_type' => 'appointment_type'];
    protected array $sortable = ['appointment_date', 'start_time'];
    protected string $sortDefault = 'appointment_date';
    protected string $dateField = 'appointment_date';

    public function __construct(
        ClinicalRecordService $records,
        protected AuditService $audit,
    ) {
        parent::__construct($records);
    }

    protected function applyIndexFilters(\Illuminate\Database\Eloquent\Builder $query, Request $request): void
    {
        parent::applyIndexFilters($query, $request);

        if ($request->boolean('upcoming')) {
            $query->whereDate('appointment_date', '>=', now()->toDateString())
                ->whereNotIn('status', ['cancelled', 'missed']);
        }
    }

    public function storeProcedure(AppointmentProcedureRequest $request, Appointment $appointment): JsonResponse
    {
        $patient = Patient::findOrFail($appointment->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $procedure = DB::transaction(function () use ($request, $appointment, $patient) {
            $procedure = $appointment->procedures()->create([
                'procedure_name' => $request->validated('procedure_name'),
                'notes' => $request->validated('notes'),
                'status' => $request->validated('status', 'planned'),
            ]);

            $this->audit->log('appointment_procedure.created', $appointment, $patient->id, $patient->family_id, null, $procedure->toArray(), null, $request->user());

            return $procedure;
        });

        return $this->created($procedure);
    }

    public function destroyProcedure(Request $request, string $procedure): JsonResponse
    {
        $model = AppointmentProcedure::with(['appointment' => fn ($q) => $q->withTrashed()])->findOrFail($procedure);
        $appointment = $model->appointment;
        $patient = Patient::findOrFail($appointment->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        DB::transaction(function () use ($model, $appointment, $patient, $request) {
            $old = $model->toArray();
            $model->delete();
            $this->audit->log('appointment_procedure.deleted', $appointment, $patient->id, $patient->family_id, $old, null, null, $request->user());
        });

        return $this->message(__('api.messages.deleted'));
    }
}
