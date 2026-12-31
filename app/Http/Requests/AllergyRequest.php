<?php

namespace App\Http\Requests;

class AllergyRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'allergen' => [$this->presence(), 'string', 'max:255'],
            'category' => ['nullable', 'in:medication,food,environmental,other'],
            'reaction' => ['nullable', 'string', 'max:255'],
            'severity' => ['nullable', 'in:mild,moderate,severe,life_threatening'],
            'recorded_date' => ['nullable', 'date'],
            'source' => ['nullable', 'in:clinician,family,document'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
