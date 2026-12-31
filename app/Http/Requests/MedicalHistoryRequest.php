<?php

namespace App\Http\Requests;

class MedicalHistoryRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'record_type' => [$this->presence(), 'in:diagnosis,procedure,surgery,hospital_admission,treatment,complication,previous_condition,family_reported'],
            'title' => [$this->presence(), 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'record_date' => [$this->presence(), 'date'],
            'source' => ['nullable', 'in:clinician,family,document'],
            'supporting_document_id' => ['nullable', 'string'],
        ];
    }
}
