<?php

namespace App\Http\Requests;

class LabResultRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'lab_test_catalog_id' => ['nullable', 'string'],
            'parameter_name' => [$this->presence(), 'string', 'max:255'],
            'parameter_code' => ['nullable', 'string', 'max:50'],
            'test_date' => ['nullable', 'date'],
            'result_value' => [$this->presence(), 'string', 'max:100'],
            'result_numeric' => ['nullable', 'numeric'],
            'unit' => ['nullable', 'string', 'max:30'],
            'reference_range_text' => ['nullable', 'string', 'max:255'],
            'reference_low' => ['nullable', 'numeric'],
            'reference_high' => ['nullable', 'numeric'],
            'flag' => ['nullable', 'in:low,normal,high,abnormal,unknown'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
