<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class ExtractionVerification extends Model
{
    use PublicIdentifiable;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'ai_extraction_id' => AiExtraction::class,
        'patient_id' => Patient::class,
        'medical_document_id' => MedicalDocument::class,
        'verified_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'verified_data' => 'array',
            'applied_records' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
