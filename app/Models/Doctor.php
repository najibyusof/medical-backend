<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class Doctor extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'hospital_id' => Hospital::class,
        'clinic_id' => Clinic::class,
    ];

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function hospital()
    {
        return $this->belongsTo(Hospital::class);
    }

    public function clinic()
    {
        return $this->belongsTo(Clinic::class);
    }
}
