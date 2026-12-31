<?php

namespace App\Http\Requests;

class DocumentVersionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.config('documents.max_size_kb', 20480)],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
