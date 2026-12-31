<?php

namespace App\Http\Requests;

class VitalSignRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'measured_at' => ['nullable', 'date'],
            'systolic' => ['nullable', 'integer', 'min:40', 'max:300'],
            'diastolic' => ['nullable', 'integer', 'min:20', 'max:200'],
            'heart_rate' => ['nullable', 'integer', 'min:20', 'max:250'],
            'blood_glucose' => ['nullable', 'numeric', 'min:0.5', 'max:60'],
            'blood_glucose_context' => ['nullable', 'in:fasting,random,postprandial,bedtime'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'height_cm' => ['nullable', 'numeric', 'min:20', 'max:300'],
            'temperature_c' => ['nullable', 'numeric', 'min:30', 'max:45'],
            'spo2' => ['nullable', 'numeric', 'min:50', 'max:100'],
            'source' => ['nullable', 'in:manual,device,clinic,document,import'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
