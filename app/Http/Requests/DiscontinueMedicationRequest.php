<?php

namespace App\Http\Requests;

class DiscontinueMedicationRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'effective_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'prescriber_name' => ['nullable', 'string', 'max:255'],
            'supporting_document_id' => ['nullable', 'string'],
        ];
    }
}
