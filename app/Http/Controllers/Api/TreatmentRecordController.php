<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\TreatmentRecordRequest;
use App\Models\TreatmentRecord;

class TreatmentRecordController extends RecordController
{
    protected string $modelClass = TreatmentRecord::class;
    protected string $requestClass = TreatmentRecordRequest::class;
    protected array $searchable = ['treatment_name', 'description'];
    protected array $with = ['hospital'];
    protected array $filters = ['treatment_plan_id' => 'treatment_plan_id'];
    protected array $sortable = ['treatment_date'];
    protected string $sortDefault = 'treatment_date';
    protected string $dateField = 'treatment_date';
}
