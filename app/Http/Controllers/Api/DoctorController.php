<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ReferenceDataRequest;
use App\Models\Doctor;
use App\Services\ReferenceDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DoctorController extends ApiController
{
    public function __construct(protected ReferenceDataService $references) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->references->listing($request->user(), Doctor::class, $request, $this->perPage($request)));
    }

    public function store(ReferenceDataRequest $request): JsonResponse
    {
        $data = $this->filter($request->validated(), ['family_id', 'name', 'specialization', 'department', 'hospital_id', 'clinic_id', 'phone', 'email', 'notes']);
        $doctor = $this->references->create($request->user(), Doctor::class, $data);

        return $this->created($doctor);
    }

    public function update(ReferenceDataRequest $request, Doctor $doctor): JsonResponse
    {
        $data = $this->filter($request->validated(), ['name', 'specialization', 'department', 'hospital_id', 'clinic_id', 'phone', 'email', 'notes']);
        $doctor = $this->references->update($request->user(), $doctor, $data);

        return $this->ok($doctor, __('api.messages.updated'));
    }

    public function destroy(Request $request, Doctor $doctor): JsonResponse
    {
        $this->references->delete($request->user(), $doctor);

        return $this->message(__('api.messages.deleted'));
    }

    protected function filter(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }
}
