<?php

namespace App\Http\Requests;

class MedicationCatalogRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'family_id' => ['nullable', 'string'],
            'generic_name' => ['required', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'strength' => ['nullable', 'string', 'max:100'],
            'form' => ['nullable', 'string', 'max:50'],
            'default_unit' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
