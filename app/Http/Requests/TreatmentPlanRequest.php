<?php

namespace App\Http\Requests;

class TreatmentPlanRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => [$this->presence(), 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'start_date' => [$this->presence(), 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['nullable', 'in:active,completed,cancelled'],
            'goals' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
