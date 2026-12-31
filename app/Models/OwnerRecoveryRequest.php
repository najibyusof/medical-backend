<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class OwnerRecoveryRequest extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'requested_by' => User::class,
        'new_owner_id' => User::class,
        'reviewed_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
