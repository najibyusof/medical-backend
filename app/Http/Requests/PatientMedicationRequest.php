<?php

namespace App\Http\Requests;

class PatientMedicationRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'catalog_id' => ['nullable', 'string'],
            'medication_name' => [$this->presence(), 'string', 'max:255'],
            'generic_name' => ['nullable', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'strength' => ['nullable', 'string', 'max:100'],
            'form' => ['nullable', 'string', 'max:50'],
            'current_dosage' => ['nullable', 'string', 'max:100'],
            'unit' => ['nullable', 'string', 'max:30'],
            'route' => ['nullable', 'string', 'max:50'],
            'frequency' => ['nullable', 'string', 'max:100'],
            'before_after_food' => ['nullable', 'in:before,after,with,none'],
            'start_date' => [$this->presence(), 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['nullable', 'in:active,inactive,discontinued,completed'],
            'prescriber_name' => ['nullable', 'string', 'max:255'],
            'prescribing_doctor_id' => ['nullable', 'string'],
            'prescription_source' => ['nullable', 'string', 'max:50'],
            'prescription_document_id' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
