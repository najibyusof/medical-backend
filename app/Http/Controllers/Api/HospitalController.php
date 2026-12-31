<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ReferenceDataRequest;
use App\Models\Hospital;
use App\Services\ReferenceDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HospitalController extends ApiController
{
    public function __construct(protected ReferenceDataService $references) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->references->listing($request->user(), Hospital::class, $request, $this->perPage($request)));
    }

    public function store(ReferenceDataRequest $request): JsonResponse
    {
        $data = $this->filter($request->validated(), ['family_id', 'name', 'type', 'address', 'city', 'state', 'phone', 'email', 'notes']);
        $hospital = $this->references->create($request->user(), Hospital::class, $data);

        return $this->created($hospital);
    }

    public function update(ReferenceDataRequest $request, Hospital $hospital): JsonResponse
    {
        $data = $this->filter($request->validated(), ['name', 'type', 'address', 'city', 'state', 'phone', 'email', 'notes']);
        $hospital = $this->references->update($request->user(), $hospital, $data);

        return $this->ok($hospital, __('api.messages.updated'));
    }

    public function destroy(Request $request, Hospital $hospital): JsonResponse
    {
        $this->references->delete($request->user(), $hospital);

        return $this->message(__('api.messages.deleted'));
    }

    protected function filter(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }
}
