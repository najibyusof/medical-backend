<?php

namespace App\Http\Requests;

class GrantAccessRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'string'],
            'role' => ['required', 'in:admin,editor,viewer'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
