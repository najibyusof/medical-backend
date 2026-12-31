<?php

namespace App\Http\Requests;

class AppointmentProcedureRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'procedure_name' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'in:planned,done,cancelled'],
        ];
    }
}
