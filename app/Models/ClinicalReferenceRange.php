<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClinicalReferenceRange extends Model
{
    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'min_value' => 'float',
            'max_value' => 'float',
            'active' => 'boolean',
        ];
    }
}
