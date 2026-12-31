<?php

namespace App\Http\Requests;

class MedicalProcedureRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'procedure_name' => [$this->presence(), 'string', 'max:255'],
            'procedure_code' => ['nullable', 'string', 'max:30'],
            'procedure_date' => [$this->presence(), 'date'],
            'hospital_id' => ['nullable', 'string'],
            'doctor_id' => ['nullable', 'string'],
            'description' => ['nullable', 'string', 'max:5000'],
            'outcome' => ['nullable', 'string', 'max:2000'],
            'complications' => ['nullable', 'string', 'max:2000'],
            'source' => ['nullable', 'in:clinician,family,document'],
            'supporting_document_id' => ['nullable', 'string'],
        ];
    }
}
