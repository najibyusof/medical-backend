<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Patient extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['identity_number'];

    protected $appends = ['identity_number_masked', 'age'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'created_by' => User::class,
        'preferred_hospital_id' => Hospital::class,
        'preferred_clinic_id' => Clinic::class,
    ];

    protected function casts(): array
    {
        return [
            'identity_number' => 'encrypted',
            'date_of_birth' => 'date',
            'height_cm' => 'float',
            'weight_kg' => 'float',
        ];
    }

    public function getIdentityNumberMaskedAttribute(): ?string
    {
        $value = $this->attributes['identity_number'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        try {
            $plain = decrypt($value, false);
        } catch (\Throwable) {
            $plain = (string) $value;
        }

        $len = strlen($plain);

        return $len <= 4 ? str_repeat('*', $len) : str_repeat('*', $len - 4).substr($plain, -4);
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function contacts()
    {
        return $this->hasMany(PatientContact::class);
    }

    public function consents()
    {
        return $this->hasMany(PatientConsent::class);
    }

    public function accessGrants()
    {
        return $this->hasMany(PatientAccess::class);
    }

    public function preferredHospital()
    {
        return $this->belongsTo(Hospital::class, 'preferred_hospital_id');
    }

    public function preferredClinic()
    {
        return $this->belongsTo(Clinic::class, 'preferred_clinic_id');
    }

    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth ? $this->date_of_birth->age : null;
    }
}
