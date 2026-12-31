<?php

namespace App\Http\Controllers\Api;

use App\Models\ClinicalReferenceRange;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClinicalReferenceRangeController extends ApiController
{
    public function __construct(protected AuditService $audit) {}

    public function index(): JsonResponse
    {
        return $this->ok(ClinicalReferenceRange::orderBy('metric')->orderBy('context')->get());
    }

    public function update(Request $request, ClinicalReferenceRange $range): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:255'],
            'unit' => ['nullable', 'string', 'max:30'],
            'min_value' => ['nullable', 'numeric'],
            'max_value' => ['nullable', 'numeric'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $min = array_key_exists('min_value', $data) ? $data['min_value'] : $range->min_value;
        $max = array_key_exists('max_value', $data) ? $data['max_value'] : $range->max_value;

        if ($min !== null && $max !== null && (float) $max < (float) $min) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'max_value' => [__('validation.gte.numeric', ['attribute' => 'max value', 'value' => 'min value'])],
            ]);
        }

        $old = $range->toArray();
        $range->fill($data);
        $range->updated_by = $request->user()->id;
        $range->save();

        $this->audit->log('clinical_reference_range.updated', $range, null, null, $old, $range->toArray(), null, $request->user());

        return $this->ok($range->refresh(), __('api.messages.updated'));
    }
}
