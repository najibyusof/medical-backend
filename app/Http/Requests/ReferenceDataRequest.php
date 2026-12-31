<?php

namespace App\Http\Requests;

class ReferenceDataRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'family_id' => ['nullable', 'string'],
            'name' => [$this->presence(), 'string', 'max:255'],
            'type' => ['nullable', 'in:hospital,clinic,laboratory,imaging,other'],
            'hospital_id' => ['nullable', 'string'],
            'clinic_id' => ['nullable', 'string'],
            'specialization' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
