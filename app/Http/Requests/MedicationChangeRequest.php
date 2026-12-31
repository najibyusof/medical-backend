<?php

namespace App\Http\Requests;

class MedicationChangeRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'dosage' => ['required', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:30'],
            'route' => ['nullable', 'string', 'max:50'],
            'frequency' => ['nullable', 'string', 'max:100'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'effective_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'prescriber_name' => ['nullable', 'string', 'max:255'],
            'supporting_document_id' => ['nullable', 'string'],
            'status' => ['nullable', 'in:active,inactive,discontinued,completed'],
        ];
    }
}
