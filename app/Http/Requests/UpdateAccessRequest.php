<?php

namespace App\Http\Requests;

class UpdateAccessRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'role' => ['required', 'in:admin,editor,viewer'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }
}
