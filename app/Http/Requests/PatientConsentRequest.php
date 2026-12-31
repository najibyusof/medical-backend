<?php

namespace App\Http\Requests;

class PatientConsentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'consent_type' => ['required', 'string', 'max:100'],
            'status' => ['required', 'in:granted,withdrawn,pending'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
