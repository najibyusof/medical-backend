<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\LabResultCorrectionRequest;
use App\Http\Requests\LabResultRequest;
use App\Models\LabResult;
use App\Models\Patient;
use App\Services\LabService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LabResultController extends ApiController
{
    public function __construct(protected LabService $labs) {}

    public function update(LabResultRequest $request, LabResult $labResult): JsonResponse
    {
        $patient = Patient::findOrFail($labResult->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $result = $this->labs->updateResult($labResult, $request->user(), $request->validated());

        return $this->ok($result, __('api.messages.updated'));
    }

    public function destroy(Request $request, LabResult $labResult): JsonResponse
    {
        $patient = Patient::findOrFail($labResult->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $this->labs->deleteResult($labResult, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function correct(LabResultCorrectionRequest $request, LabResult $labResult): JsonResponse
    {
        $patient = Patient::findOrFail($labResult->patient_id);
        $this->authorizePatient($patient, 'updateRecord');

        $result = $this->labs->correctResult($labResult, $request->user(), $request->validated());

        return $this->ok($result, __('api.messages.result_corrected'));
    }
}
