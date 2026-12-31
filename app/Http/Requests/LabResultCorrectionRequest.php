<?php

namespace App\Http\Requests;

class LabResultCorrectionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'corrected_value' => ['required', 'string', 'max:100'],
            'corrected_numeric' => ['nullable', 'numeric'],
            'corrected_unit' => ['nullable', 'string', 'max:30'],
            'corrected_reference_range_text' => ['nullable', 'string', 'max:255'],
            'corrected_reference_low' => ['nullable', 'numeric'],
            'corrected_reference_high' => ['nullable', 'numeric'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'evidence_document_id' => ['nullable', 'string'],
        ];
    }
}
