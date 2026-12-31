<?php

namespace App\Http\Requests;

class PatientRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'family_id' => [$creating ? 'nullable' : 'prohibited', 'string'],
            'patient_code' => ['nullable', 'string', 'max:30'],
            'full_name' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'identity_type' => ['nullable', 'string', 'max:30'],
            'identity_number' => ['nullable', 'string', 'max:50'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'in:male,female,other'],
            'blood_group' => ['nullable', 'string', 'max:5'],
            'height_cm' => ['nullable', 'numeric', 'min:20', 'max:300'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'known_allergies' => ['nullable', 'string', 'max:2000'],
            'preferred_hospital_id' => ['nullable', 'string'],
            'preferred_clinic_id' => ['nullable', 'string'],
            'medical_notes' => ['nullable', 'string', 'max:5000'],
            'status' => ['nullable', 'in:active,inactive,archived'],
        ];
    }
}
