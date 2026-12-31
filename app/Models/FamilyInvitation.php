<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class FamilyInvitation extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'invited_by' => User::class,
        'accepted_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }
}
