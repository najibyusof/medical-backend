<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class AiQuestionSet extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'ai_job_id' => AiJob::class,
        'patient_id' => Patient::class,
        'accepted_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'source_references' => 'array',
            'generated_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }
}
