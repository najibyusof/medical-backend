<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'hospital_id' => Hospital::class,
        'clinic_id' => Clinic::class,
        'doctor_id' => Doctor::class,
        'supporting_document_id' => MedicalDocument::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date',
            'required_documents' => 'array',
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

    public function clinic()
    {
        return $this->belongsTo(Clinic::class);
    }

    public function doctor()
    {
        return $this->belongsTo(Doctor::class);
    }

    public function procedures()
    {
        return $this->hasMany(AppointmentProcedure::class);
    }
}
