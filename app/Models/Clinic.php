<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class Clinic extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
        'hospital_id' => Hospital::class,
    ];

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function hospital()
    {
        return $this->belongsTo(Hospital::class);
    }
}
