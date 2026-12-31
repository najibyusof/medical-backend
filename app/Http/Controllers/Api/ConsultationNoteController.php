<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ConsultationNoteRequest;
use App\Models\ConsultationNote;

class ConsultationNoteController extends RecordController
{
    protected string $modelClass = ConsultationNote::class;
    protected string $requestClass = ConsultationNoteRequest::class;
    protected array $searchable = ['doctor_name', 'department', 'diagnosis', 'symptoms'];
    protected array $with = ['hospital', 'clinic'];
    protected array $sortable = ['consultation_date'];
    protected string $sortDefault = 'consultation_date';
    protected string $dateField = 'consultation_date';
}
