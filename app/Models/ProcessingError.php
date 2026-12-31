<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcessingError extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'retryable' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }
}
