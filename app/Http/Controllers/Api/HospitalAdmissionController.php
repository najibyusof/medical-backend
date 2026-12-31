<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\HospitalAdmissionRequest;
use App\Models\HospitalAdmission;

class HospitalAdmissionController extends RecordController
{
    protected string $modelClass = HospitalAdmission::class;
    protected string $requestClass = HospitalAdmissionRequest::class;
    protected array $searchable = ['reason', 'diagnosis', 'treatment_summary'];
    protected array $with = ['hospital'];
    protected array $sortable = ['admission_date'];
    protected string $sortDefault = 'admission_date';
    protected string $dateField = 'admission_date';
}
