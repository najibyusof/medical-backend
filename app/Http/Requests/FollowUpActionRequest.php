<?php

namespace App\Http\Requests;

class FollowUpActionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'action' => [$this->presence(), 'string', 'max:255'],
            'due_date' => ['nullable', 'date'],
            'status' => ['nullable', 'in:pending,done,cancelled'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'appointment_id' => ['nullable', 'string'],
            'consultation_note_id' => ['nullable', 'string'],
            'assigned_to' => ['nullable', 'string'],
        ];
    }
}
