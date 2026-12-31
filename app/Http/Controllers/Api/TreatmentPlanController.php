<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\TreatmentPlanRequest;
use App\Models\TreatmentPlan;

class TreatmentPlanController extends RecordController
{
    protected string $modelClass = TreatmentPlan::class;
    protected string $requestClass = TreatmentPlanRequest::class;
    protected array $searchable = ['title', 'description'];
    protected array $with = ['records'];
    protected array $filters = ['status' => 'status'];
    protected array $sortable = ['start_date'];
    protected string $sortDefault = 'start_date';
    protected string $dateField = 'start_date';
}
