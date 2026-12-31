<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\PatientRequest;
use App\Models\Appointment;
use App\Models\FollowUpAction;
use App\Models\LabReport;
use App\Models\MedicalDocument;
use App\Models\MedicalTimeline;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\VitalSign;
use App\Models\Concerns\PublicId;
use App\Services\AuditService;
use App\Services\PatientAccessService;
use App\Services\PatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientController extends ApiController
{
    public function __construct(
        protected PatientService $patients,
        protected PatientAccessService $access,
        protected AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->access->accessiblePatientsQuery($request->user())
            ->with(['preferredHospital', 'preferredClinic']);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', '%'.$search.'%')
                    ->orWhere('patient_code', 'like', '%'.$search.'%');
            });
        }

        if ($family = $request->query('family_id')) {
            $query->where('family_id', PublicId::toId(\App\Models\Family::class, $family, 'family_id'));
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $this->applySort($query, $request, ['full_name', 'patient_code', 'created_at', 'updated_at'], 'created_at');

        $patients = $query->paginate($this->perPage($request))->withQueryString();

        foreach ($patients->items() as $patient) {
            $patient->setAttribute('my_role', $this->access->roleFor($request->user(), $patient));
        }

        return $this->paginated($patients);
    }

    public function store(PatientRequest $request): JsonResponse
    {
        $patient = $this->patients->create($request->user(), $request->validated());
        $data = $patient->toArray();
        $data['my_role'] = 'admin';

        return $this->created($data, __('api.messages.patient_created'));
    }

    public function show(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $patient->load(['family', 'contacts', 'consents', 'preferredHospital', 'preferredClinic']);
        $this->audit->logSensitiveRead('patient.viewed', $patient);

        $data = $patient->toArray();
        $data['my_role'] = $this->access->roleFor($request->user(), $patient);

        return $this->ok($data);
    }

    public function update(PatientRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'update');

        $patient = $this->patients->update($patient, $request->user(), $request->validated());

        return $this->ok($patient, __('api.messages.updated'));
    }

    public function destroy(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'delete');

        $this->patients->delete($patient, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function dashboard(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $activeMedications = PatientMedication::where('patient_id', $patient->id)->where('status', 'active')->get();
        $upcoming = Appointment::where('patient_id', $patient->id)
            ->whereDate('appointment_date', '>=', now()->toDateString())
            ->whereNotIn('status', ['cancelled', 'missed'])
            ->orderBy('appointment_date')
            ->limit(5)
            ->get();
        $latestVitals = VitalSign::where('patient_id', $patient->id)->orderByDesc('measured_at')->limit(5)->get();
        $latestLabs = LabReport::where('patient_id', $patient->id)->with('results')->orderByDesc('report_date')->limit(3)->get();
        $recentDocs = MedicalDocument::where('patient_id', $patient->id)->with('category')->orderByDesc('created_at')->limit(5)->get();
        $recentTimeline = MedicalTimeline::where('patient_id', $patient->id)->orderByDesc('event_date')->orderByDesc('id')->limit(10)->get();
        $pendingFollowUps = FollowUpAction::where('patient_id', $patient->id)->where('status', 'pending')->orderBy('due_date')->limit(5)->get();

        return $this->ok([
            'patient' => $patient->load(['preferredHospital', 'preferredClinic']),
            'my_role' => $this->access->roleFor($request->user(), $patient),
            'counts' => [
                'active_medications' => $activeMedications->count(),
                'upcoming_appointments' => Appointment::where('patient_id', $patient->id)
                    ->whereDate('appointment_date', '>=', now()->toDateString())
                    ->whereNotIn('status', ['cancelled', 'missed'])->count(),
                'documents' => MedicalDocument::where('patient_id', $patient->id)->count(),
                'lab_reports' => LabReport::where('patient_id', $patient->id)->count(),
                'conditions' => \App\Models\MedicalCondition::where('patient_id', $patient->id)->whereIn('status', ['active', 'chronic'])->count(),
                'pending_follow_ups' => FollowUpAction::where('patient_id', $patient->id)->where('status', 'pending')->count(),
            ],
            'upcoming_appointments' => $upcoming->load(['hospital', 'clinic', 'doctor']),
            'active_medications' => $activeMedications,
            'latest_vitals' => $latestVitals,
            'latest_labs' => $latestLabs,
            'recent_documents' => $recentDocs,
            'recent_timeline' => $recentTimeline,
            'pending_follow_ups' => $pendingFollowUps,
        ]);
    }
}
