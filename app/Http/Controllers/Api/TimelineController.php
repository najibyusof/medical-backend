<?php

namespace App\Http\Controllers\Api;

use App\Models\MedicalTimeline;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TimelineController extends ApiController
{
    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        $query = MedicalTimeline::query()->where('patient_id', $patient->id);

        if ($type = $request->query('event_type')) {
            $query->where('event_type', $type);
        }

        $this->applyDateRange($query, $request, 'event_date');

        $query->orderByDesc('event_date')->orderByDesc('id');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }
}
