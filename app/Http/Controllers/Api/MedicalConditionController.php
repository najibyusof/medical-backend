<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MedicalConditionRequest;
use App\Models\MedicalCondition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MedicalConditionController extends RecordController
{
    protected string $modelClass = MedicalCondition::class;
    protected string $requestClass = MedicalConditionRequest::class;
    protected array $searchable = ['condition_name', 'condition_code', 'description'];
    protected array $with = ['document'];
    protected array $filters = ['status' => 'status', 'source' => 'source', 'verification_status' => 'verification_status'];
    protected array $sortable = ['diagnosed_date'];
    protected string $sortDefault = 'diagnosed_date';
    protected string $dateField = 'diagnosed_date';

    public function verify(Request $request): JsonResponse
    {
        $record = $this->resolveRecord($request);
        $this->authorizeRecord($record, 'verifyRecord');

        $record = $this->records->verify($record, $request->user());

        return $this->ok($record, __('api.messages.updated'));
    }
}
