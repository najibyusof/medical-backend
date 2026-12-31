<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VitalSign extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'supporting_document_id' => MedicalDocument::class,
        'recorded_by' => User::class,
        'created_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'measured_at' => 'datetime',
            'blood_glucose' => 'float',
            'weight_kg' => 'float',
            'height_cm' => 'float',
            'temperature_c' => 'float',
            'spo2' => 'float',
            'bmi' => 'float',
            'abnormal_flags' => 'array',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }
}
