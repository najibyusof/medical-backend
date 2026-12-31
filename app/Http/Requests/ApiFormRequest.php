<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

abstract class ApiFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * "required" on create, "sometimes" on update.
     */
    protected function presence(): string
    {
        return $this->isMethod('post') ? 'required' : 'sometimes';
    }
}
