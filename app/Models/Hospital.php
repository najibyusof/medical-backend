<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;

class Hospital extends Model
{
    use PublicIdentifiable;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'family_id' => Family::class,
    ];

    public function family()
    {
        return $this->belongsTo(Family::class);
    }
}
