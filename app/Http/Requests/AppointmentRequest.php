<?php

namespace App\Http\Requests;

class AppointmentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => [$this->presence(), 'string', 'max:255'],
            'appointment_type' => ['nullable', 'in:hospital,clinic,specialist,blood_test,physiotherapy,procedure,follow_up,other'],
            'appointment_date' => [$this->presence(), 'date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after_or_equal:start_time'],
            'hospital_id' => ['nullable', 'string'],
            'clinic_id' => ['nullable', 'string'],
            'department' => ['nullable', 'string', 'max:150'],
            'doctor_id' => ['nullable', 'string'],
            'doctor_name' => ['nullable', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'preparation_instructions' => ['nullable', 'string', 'max:5000'],
            'required_documents' => ['nullable', 'array'],
            'required_documents.*' => ['string', 'max:255'],
            'status' => ['nullable', 'in:scheduled,confirmed,completed,cancelled,rescheduled,missed'],
            'consultation_notes' => ['nullable', 'string', 'max:5000'],
            'follow_up_instructions' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
