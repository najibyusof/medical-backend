<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\FollowUpActionRequest;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\FollowUpAction;
use App\Models\Patient;
use App\Models\User;
use App\Models\Concerns\PublicId;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FollowUpActionController extends ApiController
{
    public function __construct(protected AuditService $audit) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $query = FollowUpAction::query()->where('patient_id', $patient->id);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $this->applySort($query, $request, ['due_date', 'created_at', 'status'], 'due_date');
        $query->orderBy('due_date');

        return $this->paginated($query->paginate($this->perPage($request)));
    }

    public function store(FollowUpActionRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'createRecord');

        $data = $this->prepare($patient, $request->validated());
        $followUp = DB::transaction(function () use ($patient, $data, $request) {
            $followUp = FollowUpAction::create(array_merge($data, [
                'patient_id' => $patient->id,
                'created_by' => $request->user()->id,
            ]));

            $this->audit->log('follow_up_action.created', $patient, $patient->id, $patient->family_id, null, $followUp->toArray(), null, $request->user());

            return $followUp;
        });

        return $this->created($followUp);
    }

    public function update(FollowUpActionRequest $request, string $followUp): JsonResponse
    {
        $model = FollowUpAction::findOrFail($followUp);
        $patient = Patient::findOrFail($model->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $data = $this->prepare($patient, $request->validated());

        if (array_key_exists('status', $data)) {
            $data['completed_at'] = $data['status'] === 'done' ? now() : null;
        }

        $old = $model->toArray();
        $model->fill($data);
        $model->save();

        $this->audit->log('follow_up_action.updated', $patient, $patient->id, $patient->family_id, $old, $model->toArray(), null, $request->user());

        return $this->ok($model->refresh(), __('api.messages.updated'));
    }

    public function destroy(Request $request, string $followUp): JsonResponse
    {
        $model = FollowUpAction::findOrFail($followUp);
        $patient = Patient::findOrFail($model->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $old = $model->toArray();
        $model->delete();
        $this->audit->log('follow_up_action.deleted', $patient, $patient->id, $patient->family_id, $old, null, null, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    protected function prepare(Patient $patient, array $data): array
    {
        if (! empty($data['appointment_id'])) {
            $id = PublicId::toId(Appointment::class, $data['appointment_id'], 'appointment_id');
            abort_unless(Appointment::where('patient_id', $patient->id)->whereKey($id)->exists(), 422, __('api.messages.invalid_reference'));
            $data['appointment_id'] = $id;
        }

        if (! empty($data['consultation_note_id'])) {
            $id = PublicId::toId(ConsultationNote::class, $data['consultation_note_id'], 'consultation_note_id');
            abort_unless(ConsultationNote::where('patient_id', $patient->id)->whereKey($id)->exists(), 422, __('api.messages.invalid_reference'));
            $data['consultation_note_id'] = $id;
        }

        if (! empty($data['assigned_to'])) {
            $data['assigned_to'] = PublicId::toId(User::class, $data['assigned_to'], 'assigned_to');
        }

        return $data;
    }
}
