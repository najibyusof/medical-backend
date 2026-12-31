<?php

namespace App\Http\Controllers\Api;

use App\Services\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends ApiController
{
    public function __construct(protected SyncService $sync) {}

    public function bootstrap(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => ['required', 'string', 'max:191'],
        ]);

        return $this->ok($this->sync->bootstrap($request->user(), $validated['device_id']));
    }

    public function changes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => ['required', 'string', 'max:191'],
            'since' => ['required', 'date'],
            'known_patient_ids' => ['nullable', 'array'],
            'known_patient_ids.*' => ['string', 'max:26'],
        ]);

        return $this->ok($this->sync->changes(
            $request->user(),
            $validated['device_id'],
            $validated['since'],
            $validated['known_patient_ids'] ?? null
        ));
    }

    public function acknowledge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => ['required', 'string', 'max:191'],
            'sync_version' => ['nullable', 'string'],
            'entity_counts' => ['nullable', 'array'],
        ]);

        $result = $this->sync->acknowledge(
            $request->user(),
            $validated['device_id'],
            $validated['sync_version'] ?? null,
            $validated['entity_counts'] ?? []
        );

        return $this->ok($result, __('api.messages.synced'));
    }
}
