<?php

namespace App\Http\Requests;

class DocumentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $rules = [
            'title' => [$this->presence(), 'string', 'max:255'],
            'document_category_id' => [$this->presence(), 'string'],
            'description' => ['nullable', 'string', 'max:2000'],
            'document_date' => ['nullable', 'date'],
            'hospital_id' => ['nullable', 'string'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
        ];

        if ($this->isMethod('post')) {
            $rules['file'] = ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.config('documents.max_size_kb', 20480)];
            $rules['version_notes'] = ['nullable', 'string', 'max:500'];
        }

        return $rules;
    }
}
