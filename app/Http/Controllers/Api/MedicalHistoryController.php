<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MedicalHistoryRequest;
use App\Models\MedicalHistory;

class MedicalHistoryController extends RecordController
{
    protected string $modelClass = MedicalHistory::class;
    protected string $requestClass = MedicalHistoryRequest::class;
    protected array $searchable = ['title', 'description'];
    protected array $filters = ['record_type' => 'record_type', 'source' => 'source', 'verification_status' => 'verification_status'];
    protected array $sortable = ['record_date'];
    protected string $sortDefault = 'record_date';
    protected string $dateField = 'record_date';
}
