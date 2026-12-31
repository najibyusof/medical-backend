<?php

namespace App\Http\Requests;

class MedicationScheduleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'time_of_day' => ['required', 'date_format:H:i'],
            'dose_amount' => ['nullable', 'string', 'max:50'],
            'instructions' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
