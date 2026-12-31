<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MedicalCondition extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'supporting_document_id' => MedicalDocument::class,
        'verified_by' => User::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'diagnosed_date' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function document()
    {
        return $this->belongsTo(MedicalDocument::class, 'supporting_document_id');
    }
}
