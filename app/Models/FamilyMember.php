<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class FamilyMember extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'user_id' => User::class,
        'invited_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner' && $this->status === 'active';
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true) && $this->status === 'active';
    }
}
