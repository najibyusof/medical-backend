<?php

namespace App\Http\Controllers\Api;

use App\Models\Patient;
use App\Services\ClinicalRecordService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generic patient-scoped CRUD controller.
 * Concrete controllers define the model, Form Request and query options.
 */
abstract class RecordController extends ApiController
{
    /** @var class-string<Model> */
    protected string $modelClass;

    /** @var class-string<Request> */
    protected string $requestClass;

    protected array $searchable = [];
    protected array $with = [];
    protected array $filters = [];
    protected array $sortable = ['created_at', 'updated_at'];
    protected string $sortDefault = 'created_at';
    protected string $dateField = 'created_at';

    public function __construct(protected ClinicalRecordService $records) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'view');

        /** @var Builder $query */
        $query = $this->modelClass::query()->where('patient_id', $patient->id)->with($this->with);

        $this->applyIndexFilters($query, $request);
        $this->applySort($query, $request, array_values(array_unique(array_merge(['id', 'created_at', 'updated_at'], $this->sortable))), $this->sortDefault);
        $this->applyDateRange($query, $request, $this->dateField);

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    protected function applyIndexFilters(Builder $query, Request $request): void
    {
        if ($search = trim((string) $request->query('search', ''))) {
            $columns = $this->searchable;

            if ($columns) {
                $query->where(function (Builder $q) use ($columns, $search) {
                    foreach ($columns as $i => $col) {
                        $method = $i === 0 ? 'where' : 'orWhere';
                        $q->{$method}($col, 'like', '%'.$search.'%');
                    }
                });
            }
        }

        foreach ($this->filters as $param => $column) {
            $value = $request->query($param);

            if ($value !== null && $value !== '') {
                $query->where($column, $value);
            }
        }
    }

    public function store(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'createRecord');

        $data = app($this->requestClass)->validated();
        $record = $this->records->create($this->modelClass, $patient, $data, $request->user());

        return $this->created($record, __('api.messages.created'));
    }

    public function show(Request $request): JsonResponse
    {
        $record = $this->resolveRecord($request);
        $this->authorizeRecord($record, 'view');

        return $this->ok($record->load($this->with));
    }

    public function update(Request $request): JsonResponse
    {
        $record = $this->resolveRecord($request);
        $this->authorizeRecord($record, 'updateRecord');

        $data = app($this->requestClass)->validated();
        $record = $this->records->update($record, $data, $request->user());

        return $this->ok($record, __('api.messages.updated'));
    }

    public function destroy(Request $request): JsonResponse
    {
        $record = $this->resolveRecord($request);
        $this->authorizeRecord($record, 'deleteRecord');

        $this->records->delete($record, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    protected function resolveRecord(Request $request): Model
    {
        $ulid = null;

        foreach ($request->route()->parameters() as $name => $value) {
            if ($name !== 'patient') {
                $ulid = $value;
                break;
            }
        }

        return $this->modelClass::query()->where('ulid', $ulid)->firstOrFail();
    }

    protected function authorizeRecord(Model $record, string $ability): Patient
    {
        /** @var Patient $patient */
        $patient = Patient::query()->findOrFail($record->patient_id);
        $this->authorizePatient($patient, $ability);

        return $patient;
    }
}
