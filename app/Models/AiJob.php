<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class AiJob extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'user_id' => User::class,
        'patient_id' => Patient::class,
        'document_id' => MedicalDocument::class,
        'document_version_id' => DocumentVersion::class,
    ];

    protected function casts(): array
    {
        return [
            'input_payload' => 'array',
            'output_payload' => 'array',
            'processed_pages' => 'array',
            'cached' => 'boolean',
            'retryable' => 'boolean',
            'classification_confidence' => 'float',
            'estimated_cost' => 'float',
            'actual_cost' => 'float',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function extraction()
    {
        return $this->hasOne(AiExtraction::class);
    }

    public function ocrResults()
    {
        return $this->hasMany(OcrResult::class);
    }

    public function usageLogs()
    {
        return $this->hasMany(AiUsageLog::class);
    }

    public function errors()
    {
        return $this->hasMany(ProcessingError::class);
    }
}
