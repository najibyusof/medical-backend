<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class RecordCorrection extends Model
{
    use PublicIdentifiable;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'evidence_document_id' => MedicalDocument::class,
        'corrected_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'original_values' => 'array',
            'corrected_values' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
