<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class PatientAccess extends Model
{
    use PublicIdentifiable;

    protected $table = 'patient_access';

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'patient_id' => Patient::class,
        'user_id' => User::class,
        'granted_by' => User::class,
        'revoked_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
