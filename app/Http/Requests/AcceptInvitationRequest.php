<?php

namespace App\Http\Requests;

class AcceptInvitationRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
        ];
    }
}
