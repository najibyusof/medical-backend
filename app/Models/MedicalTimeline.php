<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class MedicalTimeline extends Model
{
    use PublicIdentifiable;

    protected $table = 'medical_timeline';

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
        ];
    }
}
