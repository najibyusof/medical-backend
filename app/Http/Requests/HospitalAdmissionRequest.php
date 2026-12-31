<?php

namespace App\Http\Requests;

class HospitalAdmissionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'hospital_id' => ['nullable', 'string'],
            'admission_date' => [$this->presence(), 'date'],
            'discharge_date' => ['nullable', 'date', 'after_or_equal:admission_date'],
            'ward' => ['nullable', 'string', 'max:100'],
            'reason' => [$this->presence(), 'string', 'max:255'],
            'diagnosis' => ['nullable', 'string', 'max:2000'],
            'treatment_summary' => ['nullable', 'string', 'max:5000'],
            'doctor_id' => ['nullable', 'string'],
            'supporting_document_id' => ['nullable', 'string'],
            'source' => ['nullable', 'in:clinician,family,document'],
        ];
    }
}
