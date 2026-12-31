<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\PatientContactRequest;
use App\Models\Patient;
use App\Services\PatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientContactController extends ApiController
{
    public function __construct(protected PatientService $patients) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        return $this->ok($patient->contacts()->orderByDesc('is_primary')->orderBy('name')->get());
    }

    public function store(PatientContactRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'managePatient');

        $contact = $this->patients->addContact($patient, $request->user(), $request->validated());

        return $this->created($contact);
    }

    public function update(PatientContactRequest $request, Patient $patient, string $contact): JsonResponse
    {
        $this->authorizePatient($patient, 'managePatient');
        $model = $patient->contacts()->findOrFail($contact);

        $model = $this->patients->updateContact($patient, $model, $request->user(), $request->validated());

        return $this->ok($model, __('api.messages.updated'));
    }

    public function destroy(Request $request, Patient $patient, string $contact): JsonResponse
    {
        $this->authorizePatient($patient, 'managePatient');
        $model = $patient->contacts()->findOrFail($contact);
        $this->patients->deleteContact($patient, $model, $request->user());

        return $this->message(__('api.messages.deleted'));
    }
}
