<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AdverseReactionRequest;
use App\Models\AdverseReaction;

class AdverseReactionController extends RecordController
{
    protected string $modelClass = AdverseReaction::class;
    protected string $requestClass = AdverseReactionRequest::class;
    protected array $searchable = ['medication_name', 'reaction'];
    protected array $filters = ['severity' => 'severity'];
    protected array $sortable = ['onset_date'];
    protected string $sortDefault = 'onset_date';
}
