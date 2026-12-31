<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncMetadata extends Model
{
    protected $table = 'sync_metadata';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'last_version' => 'datetime',
            'last_synced_at' => 'datetime',
            'meta' => 'array',
        ];
    }
}
