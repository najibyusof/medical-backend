<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ReferenceDataRequest;
use App\Models\Clinic;
use App\Services\ReferenceDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClinicController extends ApiController
{
    public function __construct(protected ReferenceDataService $references) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->references->listing($request->user(), Clinic::class, $request, $this->perPage($request)));
    }

    public function store(ReferenceDataRequest $request): JsonResponse
    {
        $data = $this->filter($request->validated(), ['family_id', 'hospital_id', 'name', 'type', 'address', 'city', 'state', 'phone', 'email', 'notes']);
        $clinic = $this->references->create($request->user(), Clinic::class, $data);

        return $this->created($clinic);
    }

    public function update(ReferenceDataRequest $request, Clinic $clinic): JsonResponse
    {
        $data = $this->filter($request->validated(), ['hospital_id', 'name', 'type', 'address', 'city', 'state', 'phone', 'email', 'notes']);
        $clinic = $this->references->update($request->user(), $clinic, $data);

        return $this->ok($clinic, __('api.messages.updated'));
    }

    public function destroy(Request $request, Clinic $clinic): JsonResponse
    {
        $this->references->delete($request->user(), $clinic);

        return $this->message(__('api.messages.deleted'));
    }

    protected function filter(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }
}
