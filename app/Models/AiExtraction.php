<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class AiExtraction extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'ai_job_id' => AiJob::class,
        'patient_id' => Patient::class,
        'document_id' => MedicalDocument::class,
        'document_version_id' => DocumentVersion::class,
        'verified_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'extracted_data' => 'array',
            'applied_records' => 'array',
            'confidence' => 'array',
            'missing_fields' => 'array',
            'ambiguous_fields' => 'array',
            'page_references' => 'array',
            'cached' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function job()
    {
        return $this->belongsTo(AiJob::class, 'ai_job_id');
    }

    public function document()
    {
        return $this->belongsTo(MedicalDocument::class, 'document_id');
    }

    public function verifications()
    {
        return $this->hasMany(ExtractionVerification::class, 'ai_extraction_id');
    }

    public function recordLinks()
    {
        return $this->hasMany(DocumentRecordLink::class, 'ai_extraction_id');
    }
}
