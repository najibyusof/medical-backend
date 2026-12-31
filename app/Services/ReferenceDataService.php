<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\Hospital;
use App\Models\PatientAccess;
use App\Models\User;
use App\Models\Concerns\PublicId;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReferenceDataService
{
    public function __construct(protected AuditService $audit) {}

    public function listing(User $user, string $modelClass, Request $request, int $perPage = 50): LengthAwarePaginator
    {
        $familyIds = $this->familyIds($user);

        /** @var Builder $query */
        $query = $modelClass::query()->where(function (Builder $q) use ($familyIds) {
            $q->whereNull('family_id');

            if (! empty($familyIds)) {
                $q->orWhereIn('family_id', $familyIds);
            }
        });

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where('name', 'like', '%'.$search.'%');
        }

        if ($familyUlid = $request->query('family_id')) {
            $query->where('family_id', PublicId::toId(Family::class, $familyUlid, 'family_id'));
        }

        if (in_array($modelClass, [Clinic::class, Doctor::class], true) && ($hospitalUlid = $request->query('hospital_id'))) {
            $query->where('hospital_id', PublicId::toId(Hospital::class, $hospitalUlid, 'hospital_id'));
        }

        $query->orderBy('name');

        return $query->paginate(max(1, min(100, $perPage)));
    }

    public function create(User $user, string $modelClass, array $data): Model
    {
        $familyId = null;

        if (! empty($data['family_id'])) {
            $familyId = PublicId::toId(Family::class, $data['family_id'], 'family_id');
            $this->assertCanManage($user, $familyId);
        } elseif (! $user->isPlatformAdmin()) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        unset($data['family_id']);
        $data = $this->resolveLinks($modelClass, $data, $familyId);

        /** @var Model $model */
        $model = new $modelClass;
        $model->fill($data);
        $model->family_id = $familyId;
        $model->save();

        $this->audit->log(Str::snake(class_basename($model)).'.created', $model, null, $familyId, null, $model->toArray(), null, $user);

        return $model->refresh();
    }

    public function update(User $user, Model $model, array $data): Model
    {
        $familyId = $model->family_id;

        if ($familyId) {
            $this->assertCanManage($user, (int) $familyId);
        } elseif (! $user->isPlatformAdmin()) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        unset($data['family_id']);
        $data = $this->resolveLinks($model::class, $data, $familyId);

        $old = $model->toArray();
        $model->fill($data)->save();

        $this->audit->log(Str::snake(class_basename($model)).'.updated', $model, null, $familyId, $old, $model->toArray(), null, $user);

        return $model->refresh();
    }

    public function delete(User $user, Model $model): void
    {
        $familyId = $model->family_id;

        if ($familyId) {
            $this->assertCanManage($user, (int) $familyId);
        } elseif (! $user->isPlatformAdmin()) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        $old = $model->toArray();
        $model->delete();

        $this->audit->log(Str::snake(class_basename($model)).'.deleted', $model, null, $familyId, $old, null, null, $user);
    }

    public function assertCanManage(User $user, int $familyId): void
    {
        if ($user->isPlatformAdmin()) {
            return;
        }

        $member = FamilyMember::where('family_id', $familyId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if (! $member) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        if (in_array($member->role, ['owner', 'admin'], true)) {
            return;
        }

        $hasEditorAccess = PatientAccess::where('family_id', $familyId)
            ->where('user_id', $user->id)
            ->whereIn('role', ['admin', 'editor'])
            ->whereNull('revoked_at')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })->exists();

        if (! $hasEditorAccess) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }
    }

    protected function familyIds(User $user): array
    {
        return FamilyMember::where('user_id', $user->id)->where('status', 'active')->pluck('family_id')->all();
    }

    protected function resolveLinks(string $modelClass, array $data, ?int $familyId): array
    {
        $links = [];

        if (in_array($modelClass, [Clinic::class, Doctor::class], true)) {
            $links = ['hospital_id' => Hospital::class, 'clinic_id' => Clinic::class];
        }

        foreach ($links as $field => $related) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            if ($data[$field] === null || $data[$field] === '') {
                $data[$field] = null;

                continue;
            }

            $id = PublicId::toId($related, $data[$field], $field);
            $entity = $related::find($id);

            if (! $entity || ($entity->family_id !== null && $familyId !== null && (int) $entity->family_id !== $familyId)) {
                throw ValidationException::withMessages([$field => [__('api.messages.invalid_reference')]]);
            }

            $data[$field] = $id;
        }

        // Remove columns that do not belong to the target table.
        return $data;
    }
}
