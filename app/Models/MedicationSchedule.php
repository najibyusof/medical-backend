<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MedicationSchedule extends Model
{
    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_medication_id' => PatientMedication::class,
        'dosage_id' => MedicationDosage::class,
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function medication()
    {
        return $this->belongsTo(PatientMedication::class, 'patient_medication_id');
    }
}
