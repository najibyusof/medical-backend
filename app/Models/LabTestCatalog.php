<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LabTestCatalog extends Model
{
    protected $table = 'lab_test_catalog';

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'lab_category_id' => LabCategory::class,
    ];

    protected function casts(): array
    {
        return [
            'default_reference_low' => 'float',
            'default_reference_high' => 'float',
            'active' => 'boolean',
        ];
    }

    public function category()
    {
        return $this->belongsTo(LabCategory::class, 'lab_category_id');
    }
}
