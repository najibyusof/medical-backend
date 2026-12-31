<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\DiscontinueMedicationRequest;
use App\Http\Requests\MedicationAdministrationRequest;
use App\Http\Requests\MedicationChangeRequest;
use App\Http\Requests\MedicationScheduleRequest;
use App\Http\Requests\PatientMedicationRequest;
use App\Models\MedicationAdministration;
use App\Models\MedicationSchedule;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Services\AuditService;
use App\Services\MedicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PatientMedicationController extends ApiController
{
    public function __construct(
        protected MedicationService $medications,
        protected AuditService $audit,
    ) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $query = PatientMedication::query()
            ->where('patient_id', $patient->id)
            ->with(['activeDosage']);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('medication_name', 'like', '%'.$search.'%')
                    ->orWhere('generic_name', 'like', '%'.$search.'%')
                    ->orWhere('brand_name', 'like', '%'.$search.'%');
            });
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $this->applySort($query, $request, ['medication_name', 'start_date', 'created_at'], 'created_at');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(PatientMedicationRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'createRecord');

        $med = $this->medications->create($patient, $request->user(), $request->validated());

        return $this->created($med->load('activeDosage'));
    }

    public function show(PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->ok($patientMedication->load(['activeDosage', 'dosages', 'schedules', 'administrations']));
    }

    public function update(PatientMedicationRequest $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $med = $this->medications->update($patientMedication, $request->user(), $request->validated());

        return $this->ok($med->load('activeDosage'), __('api.messages.updated'));
    }

    public function destroy(Request $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $this->medications->delete($patientMedication, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function history(PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->ok([
            'medication' => $patientMedication,
            'versions' => $patientMedication->dosages()->get(),
            'changes' => $patientMedication->history()->get(),
        ]);
    }

    public function change(MedicationChangeRequest $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $med = $this->medications->change($patientMedication, $request->user(), $request->validated());

        return $this->ok($med->load(['activeDosage', 'dosages', 'history']), __('api.messages.medication_changed'));
    }

    public function discontinue(DiscontinueMedicationRequest $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $med = $this->medications->discontinue($patientMedication, $request->user(), $request->validated());

        return $this->ok($med->load('history'), __('api.messages.medication_discontinued'));
    }

    public function schedules(Request $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->ok($patientMedication->schedules()->orderBy('time_of_day')->get());
    }

    public function storeSchedule(MedicationScheduleRequest $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $schedule = $this->medications->addSchedule($patientMedication, $request->user(), $request->validated());

        return $this->created($schedule);
    }

    public function destroySchedule(Request $request, string $schedule): JsonResponse
    {
        $model = MedicationSchedule::findOrFail($schedule);
        $med = PatientMedication::withTrashed()->findOrFail($model->patient_medication_id);
        $patient = Patient::findOrFail($med->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $this->medications->removeSchedule($model, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function administrations(Request $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'view');

        return $this->paginated($patientMedication->administrations()->paginate($this->perPage($request)));
    }

    public function storeAdministration(MedicationAdministrationRequest $request, PatientMedication $patientMedication): JsonResponse
    {
        $patient = Patient::findOrFail($patientMedication->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $administration = DB::transaction(function () use ($request, $patientMedication, $patient) {
            $admin = MedicationAdministration::create([
                'patient_medication_id' => $patientMedication->id,
                'administered_at' => $request->validated('administered_at'),
                'dose_given' => $request->validated('dose_given'),
                'status' => $request->validated('status', 'given'),
                'notes' => $request->validated('notes'),
                'recorded_by' => $request->user()->id,
            ]);

            $this->audit->log('medication_administration.created', $patientMedication, $patient->id, $patient->family_id, null, $admin->toArray(), null, $request->user());

            return $admin;
        });

        return $this->created($administration);
    }
}
