<?php

namespace App\Http\Requests;

class InviteMemberRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'role' => ['nullable', 'in:admin,member'],
        ];
    }
}
