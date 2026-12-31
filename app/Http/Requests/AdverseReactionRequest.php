<?php

namespace App\Http\Requests;

class AdverseReactionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'patient_medication_id' => ['nullable', 'string'],
            'medication_name' => [$this->presence(), 'string', 'max:255'],
            'reaction' => [$this->presence(), 'string', 'max:255'],
            'severity' => ['nullable', 'in:mild,moderate,severe,life_threatening'],
            'onset_date' => ['nullable', 'date'],
            'resolved_date' => ['nullable', 'date', 'after_or_equal:onset_date'],
            'action_taken' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'source' => ['nullable', 'in:clinician,family,document'],
        ];
    }
}
