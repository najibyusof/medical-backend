<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Family extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'owner_id' => User::class,
        'created_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members()
    {
        return $this->hasMany(FamilyMember::class);
    }

    public function activeMembers()
    {
        return $this->hasMany(FamilyMember::class)->where('status', 'active');
    }

    public function patients()
    {
        return $this->hasMany(Patient::class);
    }

    public function invitations()
    {
        return $this->hasMany(FamilyInvitation::class);
    }

    public function hospitals()
    {
        return $this->hasMany(Hospital::class);
    }

    public function clinics()
    {
        return $this->hasMany(Clinic::class);
    }

    public function doctors()
    {
        return $this->hasMany(Doctor::class);
    }
}
