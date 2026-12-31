<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class DocumentCategory extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    public function documents()
    {
        return $this->hasMany(MedicalDocument::class);
    }
}
