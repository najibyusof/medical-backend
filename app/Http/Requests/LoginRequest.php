<?php

namespace App\Http\Requests;

class LoginRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:190'],
            'device_id' => ['nullable', 'string', 'max:190'],
            'platform' => ['nullable', 'in:android,ios,web,api'],
            'app_version' => ['nullable', 'string', 'max:30'],
        ];
    }
}
