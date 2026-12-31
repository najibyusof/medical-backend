<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiUsageLog extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'estimated_cost' => 'float',
            'actual_cost' => 'float',
            'cached' => 'boolean',
        ];
    }
}
