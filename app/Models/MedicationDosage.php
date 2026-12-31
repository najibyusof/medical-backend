<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class MedicationDosage extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_medication_id' => PatientMedication::class,
        'supporting_document_id' => MedicalDocument::class,
        'changed_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'end_date' => 'date',
            'is_current' => 'boolean',
        ];
    }

    public function medication()
    {
        return $this->belongsTo(PatientMedication::class, 'patient_medication_id');
    }
}
