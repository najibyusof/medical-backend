<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MedicalDocument extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'document_category_id' => DocumentCategory::class,
        'hospital_id' => Hospital::class,
        'current_version_id' => DocumentVersion::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'tags' => 'array',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function category()
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id');
    }

    public function versions()
    {
        return $this->hasMany(DocumentVersion::class)->orderByDesc('version_number');
    }

    public function currentVersion()
    {
        return $this->belongsTo(DocumentVersion::class, 'current_version_id');
    }

    public function hospital()
    {
        return $this->belongsTo(Hospital::class);
    }

    public function processingJobs()
    {
        return $this->hasMany(AiJob::class, 'document_id');
    }

    public function extractions()
    {
        return $this->hasMany(AiExtraction::class, 'document_id');
    }

    public function ocrResults()
    {
        return $this->hasMany(OcrResult::class, 'medical_document_id');
    }

    public function recordLinks()
    {
        return $this->hasMany(DocumentRecordLink::class, 'medical_document_id');
    }
}
