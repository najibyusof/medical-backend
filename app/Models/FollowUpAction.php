<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FollowUpAction extends Model
{
    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'appointment_id' => Appointment::class,
        'consultation_note_id' => ConsultationNote::class,
        'assigned_to' => User::class,
        'created_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'completed_at' => 'datetime',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }
}
