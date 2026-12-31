<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClinicalRecordService
{
    public function __construct(
        protected AuditService $audit,
        protected TimelineService $timeline,
    ) {}

    public function create(string $modelClass, Patient $patient, array $data, User $actor): Model
    {
        return DB::transaction(function () use ($modelClass, $patient, $data, $actor) {
            /** @var Model $model */
            $model = new $modelClass;
            $data = $this->prepareData($model, $patient, $data, true);
            $data['patient_id'] = $patient->id;
            $this->setActorColumns($model, $data, $actor, true);
            $model->fill($data);
            $model->save();

            $this->audit->log($this->action($model, 'created'), $model, $patient->id, $patient->family_id,
                null, $this->auditValues($model), null, $actor);
            $this->timeline->sync($model);

            return $model->refresh();
        });
    }

    public function update(Model $record, array $data, User $actor): Model
    {
        return DB::transaction(function () use ($record, $data, $actor) {
            $patientId = $record->patient_id;
            $patient = Patient::findOrFail($patientId);
            $data = $this->prepareData($record, $patient, $data, false);
            $this->setActorColumns($record, $data, $actor, false);

            $record->fill($data);
            $dirty = $record->getDirty();
            $old = [];
            foreach (array_keys($dirty) as $key) {
                $old[$key] = $this->serializeValue($record->getOriginal($key));
            }
            $record->save();

            if (! empty($dirty)) {
                $this->audit->log($this->action($record, 'updated'), $record, $patientId, $patient->family_id,
                    $old, $this->auditValues($record, array_keys($dirty)), null, $actor);
                $this->timeline->sync($record);
            }

            return $record->refresh();
        });
    }

    public function delete(Model $record, User $actor): void
    {
        DB::transaction(function () use ($record, $actor) {
            $patientId = $record->patient_id ?? null;
            $audit = $this->audit->log($this->action($record, 'deleted'), $record, $patientId,
                null, $this->auditValues($record), null, null, $actor);

            if (in_array(SoftDeletes::class, class_uses_recursive($record), true)) {
                $record->delete();
            } else {
                $record->delete();
            }

            $this->timeline->remove($record);
        });
    }

    public function verify(Model $record, User $actor): Model
    {
        return DB::transaction(function () use ($record, $actor) {
            $old = ['verification_status' => $record->verification_status ?? null];
            $record->verification_status = 'verified';
            if ($this->hasColumn($record, 'verified_by')) {
                $record->verified_by = $actor->id;
                $record->verified_at = now();
            }
            $record->save();

            $this->audit->log($this->action($record, 'verified'), $record, $record->patient_id, null,
                $old, ['verification_status' => 'verified'], null, $actor);
            $this->timeline->sync($record);

            return $record->refresh();
        });
    }

    /**
     * Resolve public FK values, enforce family/patient isolation and clinical defaults.
     */
    protected function prepareData(Model $model, Patient $patient, array $data, bool $creating): array
    {
        if (method_exists($model, 'resolvePublicForeignKeys')) {
            $data = $model->resolvePublicForeignKeys($data);
        }

        // Remove protected system columns supplied by a client.
        unset($data['id'], $data['ulid'], $data['patient_id'], $data['created_at'], $data['updated_at'], $data['deleted_at']);

        $fks = method_exists($model, 'publicForeignKeys') ? $model->publicForeignKeys() : [];

        foreach ($fks as $fk => $relatedClass) {
            if (! array_key_exists($fk, $data) || $data[$fk] === null) {
                continue;
            }

            $related = $relatedClass::find($data[$fk]);

            if (! $related) {
                continue;
            }

            if (in_array($relatedClass, [Hospital::class, Clinic::class, Doctor::class], true)) {
                if ($related->family_id !== null && (int) $related->family_id !== (int) $patient->family_id) {
                    throw ValidationException::withMessages([$fk => [__('api.messages.invalid_reference')]]);
                }
            } elseif (isset($related->patient_id) && (int) $related->patient_id !== (int) $patient->id) {
                throw ValidationException::withMessages([$fk => [__('api.messages.invalid_reference')]]);
            }
        }

        if ($creating) {
            if ($this->hasColumn($model, 'verification_status')) {
                $data['verification_status'] = 'unverified';
            }
            if ($this->hasColumn($model, 'source') && empty($data['source'])) {
                $data['source'] = 'family';
            }
        }

        if ($this->hasColumn($model, 'source') && isset($data['source']) && ! in_array($data['source'], ['clinician', 'family', 'document'], true)) {
            $data['source'] = 'family';
        }

        // A null sent for a NOT NULL column breaks the insert or update (for
        // example an empty optional select). Drop it so the column default
        // applies on create and the current value is kept on update.
        $data = $this->withoutNullsForNonNullableColumns($model, $data);

        return $data;
    }

    protected function withoutNullsForNonNullableColumns(Model $model, array $data): array
    {
        $columns = collect(Schema::getColumns($model->getTable()))->keyBy('name');

        foreach ($data as $key => $value) {
            if ($value !== null) {
                continue;
            }
            $column = $columns[$key] ?? null;
            if ($column && ! $column['nullable']) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    protected function setActorColumns(Model $model, array &$data, User $actor, bool $creating): void
    {
        if ($this->hasColumn($model, 'created_by') && $creating) {
            $data['created_by'] = $actor->id;
        }
        if ($this->hasColumn($model, 'updated_by')) {
            $data['updated_by'] = $actor->id;
        }
        if ($creating && $this->hasColumn($model, 'recorded_by') && empty($data['recorded_by'])) {
            $data['recorded_by'] = $actor->id;
        }
    }

    protected function action(Model $model, string $verb): string
    {
        return Str::snake(class_basename($model)).'.'.$verb;
    }

    protected function hasColumn(Model $model, string $column): bool
    {
        return Schema::hasColumn($model->getTable(), $column);
    }

    protected function auditValues(Model $model, ?array $only = null): array
    {
        $values = $model->toArray();

        if ($only !== null) {
            $values = array_intersect_key($values, array_flip($only));
        }

        unset($values['created_at'], $values['updated_at'], $values['id']);

        return $values;
    }

    protected function serializeValue(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $value;
    }
}
