<?php

namespace App\Http\Requests;

class TreatmentRecordRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'treatment_plan_id' => ['nullable', 'string'],
            'treatment_name' => [$this->presence(), 'string', 'max:255'],
            'treatment_date' => [$this->presence(), 'date'],
            'description' => ['nullable', 'string', 'max:5000'],
            'hospital_id' => ['nullable', 'string'],
            'doctor_name' => ['nullable', 'string', 'max:255'],
            'outcome' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
