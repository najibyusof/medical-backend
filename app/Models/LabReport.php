<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LabReport extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'hospital_id' => Hospital::class,
        'clinic_id' => Clinic::class,
        'document_id' => MedicalDocument::class,
        'verified_by' => User::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function results()
    {
        return $this->hasMany(LabResult::class);
    }

    public function document()
    {
        return $this->belongsTo(MedicalDocument::class, 'document_id');
    }
}
