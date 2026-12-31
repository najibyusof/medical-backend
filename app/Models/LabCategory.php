<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LabCategory extends Model
{
    protected $guarded = ['id'];

    public function tests()
    {
        return $this->hasMany(LabTestCatalog::class);
    }
}
