<?php

namespace App\Http\Requests;

class MedicationAdministrationRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'administered_at' => ['required', 'date'],
            'dose_given' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:given,missed,refused'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
