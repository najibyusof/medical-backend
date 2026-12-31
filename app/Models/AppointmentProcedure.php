<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppointmentProcedure extends Model
{
    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'appointment_id' => Appointment::class,
    ];

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }
}
