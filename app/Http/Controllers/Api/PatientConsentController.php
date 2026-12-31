<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\PatientConsentRequest;
use App\Models\Patient;
use App\Services\PatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientConsentController extends ApiController
{
    public function __construct(protected PatientService $patients) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        return $this->ok($patient->consents()->orderByDesc('created_at')->get());
    }

    public function store(PatientConsentRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'managePatient');

        $consent = $this->patients->recordConsent($patient, $request->user(), $request->validated());

        return $this->created($consent);
    }
}
