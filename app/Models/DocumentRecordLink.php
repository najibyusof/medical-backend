<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentRecordLink extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'medical_document_id' => MedicalDocument::class,
        'document_version_id' => DocumentVersion::class,
        'ai_extraction_id' => AiExtraction::class,
        'created_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function record()
    {
        $class = 'App\\Models\\'.str_replace(' ', '', ucwords(str_replace('_', ' ', $this->record_type)));

        return class_exists($class) ? $this->belongsTo($class, 'record_id') : null;
    }
}
