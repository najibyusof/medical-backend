<?php

namespace App\Http\Requests;

class UpdateMemberRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'role' => ['required', 'in:admin,member'],
        ];
    }
}
