<?php

namespace App\Models;

use App\Models\Concerns\PublicIdentifiable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LabResult extends Model
{
    use PublicIdentifiable, SoftDeletes;

    protected $guarded = ['id'];

    protected array $publicForeignKeys = [
        'patient_id' => Patient::class,
        'lab_report_id' => LabReport::class,
        'lab_test_catalog_id' => LabTestCatalog::class,
        'created_by' => User::class,
        'updated_by' => User::class,
    ];

    protected function casts(): array
    {
        return [
            'test_date' => 'date',
            'result_numeric' => 'float',
            'reference_low' => 'float',
            'reference_high' => 'float',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function report()
    {
        return $this->belongsTo(LabReport::class, 'lab_report_id');
    }

    public function catalog()
    {
        return $this->belongsTo(LabTestCatalog::class, 'lab_test_catalog_id');
    }
}
