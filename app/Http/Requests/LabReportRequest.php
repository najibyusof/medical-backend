<?php

namespace App\Http\Requests;

class LabReportRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $rules = [
            'laboratory_name' => [$this->presence(), 'string', 'max:255'],
            'report_date' => [$this->presence(), 'date'],
            'lab_number' => ['nullable', 'string', 'max:100'],
            'hospital_id' => ['nullable', 'string'],
            'clinic_id' => ['nullable', 'string'],
            'ordering_doctor' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'document_id' => ['nullable', 'string'],
        ];

        if ($this->isMethod('post')) {
            $rules['results'] = ['nullable', 'array'];
            $rules['results.*.parameter_name'] = ['required', 'string', 'max:255'];
            $rules['results.*.parameter_code'] = ['nullable', 'string', 'max:50'];
            $rules['results.*.lab_test_catalog_id'] = ['nullable', 'string'];
            $rules['results.*.test_date'] = ['nullable', 'date'];
            $rules['results.*.result_value'] = ['required', 'string', 'max:100'];
            $rules['results.*.result_numeric'] = ['nullable', 'numeric'];
            $rules['results.*.unit'] = ['nullable', 'string', 'max:30'];
            $rules['results.*.reference_range_text'] = ['nullable', 'string', 'max:255'];
            $rules['results.*.reference_low'] = ['nullable', 'numeric'];
            $rules['results.*.reference_high'] = ['nullable', 'numeric'];
            $rules['results.*.flag'] = ['nullable', 'in:low,normal,high,abnormal,unknown'];
            $rules['results.*.notes'] = ['nullable', 'string', 'max:2000'];
        }

        return $rules;
    }
}
