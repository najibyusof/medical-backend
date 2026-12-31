<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MedicationAdministration extends Model
{
    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_medication_id' => PatientMedication::class,
        'recorded_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'administered_at' => 'datetime',
        ];
    }
}
