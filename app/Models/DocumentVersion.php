<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class DocumentVersion extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected $hidden = [
        'storage_disk',
        'storage_path',
        'checksum_sha256',
        'uploaded_by',
        'updated_at',
    ];

    protected array $publicForeignKeys = [
        'medical_document_id' => MedicalDocument::class,
        'uploaded_by' => User::class,
    ];

    public function document()
    {
        return $this->belongsTo(MedicalDocument::class, 'medical_document_id');
    }
}
