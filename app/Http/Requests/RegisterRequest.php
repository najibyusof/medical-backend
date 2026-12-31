<?php

namespace App\Http\Requests;

class RegisterRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:30'],
            'locale' => ['nullable', 'in:en,ms'],
            'device_name' => ['nullable', 'string', 'max:190'],
            'device_id' => ['nullable', 'string', 'max:190'],
            'platform' => ['nullable', 'in:android,ios,web,api'],
        ];
    }
}
