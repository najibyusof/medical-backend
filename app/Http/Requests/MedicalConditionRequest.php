<?php

namespace App\Http\Requests;

class MedicalConditionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'condition_name' => [$this->presence(), 'string', 'max:255'],
            'condition_code' => ['nullable', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:5000'],
            'diagnosed_date' => ['nullable', 'date'],
            'status' => ['nullable', 'in:active,chronic,resolved,inactive'],
            'severity' => ['nullable', 'in:mild,moderate,severe'],
            'source' => ['nullable', 'in:clinician,family,document'],
            'supporting_document_id' => ['nullable', 'string'],
        ];
    }
}
