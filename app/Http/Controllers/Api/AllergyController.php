<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AllergyRequest;
use App\Models\Allergy;

class AllergyController extends RecordController
{
    protected string $modelClass = Allergy::class;
    protected string $requestClass = AllergyRequest::class;
    protected array $searchable = ['allergen', 'reaction'];
    protected array $filters = ['category' => 'category', 'severity' => 'severity', 'verification_status' => 'verification_status'];
    protected array $sortable = ['recorded_date'];
    protected string $sortDefault = 'recorded_date';
    protected string $dateField = 'recorded_date';
}
