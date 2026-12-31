<?php

namespace App\Http\Requests;

class HealthMeasurementRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:50'],
            'value' => ['required', 'numeric'],
            'unit' => ['required', 'string', 'max:30'],
            'measured_at' => ['nullable', 'date'],
            'source' => ['nullable', 'in:manual,device,clinic,document,import'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
