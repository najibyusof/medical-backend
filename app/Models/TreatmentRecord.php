<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TreatmentRecord extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'treatment_plan_id' => TreatmentPlan::class,
        'hospital_id' => Hospital::class,
        'supporting_document_id' => MedicalDocument::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'treatment_date' => 'date',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function hospital()
    {
        return $this->belongsTo(Hospital::class);
    }

    public function treatmentPlan()
    {
        return $this->belongsTo(TreatmentPlan::class);
    }
}
