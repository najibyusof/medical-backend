<?php

namespace App\Http\Requests;

class TransferOwnershipRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'new_owner_id' => ['required', 'string'],
            'password' => ['required', 'string'],
            'confirm' => ['required', 'boolean'],
        ];
    }
}
