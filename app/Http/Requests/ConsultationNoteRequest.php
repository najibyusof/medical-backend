<?php

namespace App\Http\Requests;

class ConsultationNoteRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'consultation_date' => [$this->presence(), 'date'],
            'hospital_id' => ['nullable', 'string'],
            'clinic_id' => ['nullable', 'string'],
            'department' => ['nullable', 'string', 'max:150'],
            'doctor_id' => ['nullable', 'string'],
            'doctor_name' => ['nullable', 'string', 'max:255'],
            'appointment_id' => ['nullable', 'string'],
            'symptoms' => ['nullable', 'string', 'max:5000'],
            'diagnosis' => ['nullable', 'string', 'max:5000'],
            'treatment_instructions' => ['nullable', 'string', 'max:5000'],
            'medication_changes' => ['nullable', 'string', 'max:5000'],
            'investigation_instructions' => ['nullable', 'string', 'max:5000'],
            'follow_up_recommendations' => ['nullable', 'string', 'max:5000'],
            'additional_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
