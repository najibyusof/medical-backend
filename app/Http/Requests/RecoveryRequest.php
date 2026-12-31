<?php

namespace App\Http\Requests;

class RecoveryRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'new_owner_id' => ['nullable', 'string'],
        ];
    }
}
