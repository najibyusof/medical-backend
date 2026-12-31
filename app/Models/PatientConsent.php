<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class PatientConsent extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'recorded_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }
}
