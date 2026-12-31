<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class MedicationCatalog extends Model
{
    use PublicIdentifiable;

    protected $table = 'medication_catalog';

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'created_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }
}
