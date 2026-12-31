<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PatientContact extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['patient_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }
}
