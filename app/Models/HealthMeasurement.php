<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HealthMeasurement extends Model
{
    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'created_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'measured_at' => 'datetime',
            'value' => 'float',
        ];
    }
}
