<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MedicationHistory extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'medication_history';

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_medication_id' => PatientMedication::class,
        'supporting_document_id' => MedicalDocument::class,
        'changed_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'new_values' => 'array',
            'effective_date' => 'date',
            'created_at' => 'datetime',
        ];
    }

    public function medication()
    {
        return $this->belongsTo(PatientMedication::class, 'patient_medication_id');
    }
}
