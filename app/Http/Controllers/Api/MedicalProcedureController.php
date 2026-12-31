<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MedicalProcedureRequest;
use App\Models\MedicalProcedure;

class MedicalProcedureController extends RecordController
{
    protected string $modelClass = MedicalProcedure::class;
    protected string $requestClass = MedicalProcedureRequest::class;
    protected array $searchable = ['procedure_name', 'procedure_code', 'description'];
    protected array $with = ['hospital', 'doctor'];
    protected array $filters = ['verification_status' => 'verification_status'];
    protected array $sortable = ['procedure_date'];
    protected string $sortDefault = 'procedure_date';
    protected string $dateField = 'procedure_date';
}
