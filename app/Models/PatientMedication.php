<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PatientMedication extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'catalog_id' => MedicationCatalog::class,
        'prescribing_doctor_id' => Doctor::class,
        'prescription_document_id' => MedicalDocument::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function dosages()
    {
        return $this->hasMany(MedicationDosage::class)->orderByDesc('effective_date')->orderByDesc('id');
    }

    public function activeDosage()
    {
        return $this->hasOne(MedicationDosage::class)->where('is_current', true);
    }

    public function history()
    {
        return $this->hasMany(MedicationHistory::class)->orderByDesc('effective_date')->orderByDesc('id');
    }

    public function schedules()
    {
        return $this->hasMany(MedicationSchedule::class);
    }

    public function administrations()
    {
        return $this->hasMany(MedicationAdministration::class)->orderByDesc('administered_at');
    }
}
