<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\PatientContact;
use App\Models\User;
use App\Models\Concerns\PublicId;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PatientService
{
    public function __construct(protected AuditService $audit, protected TimelineService $timeline) {}

    public function create(User $actor, array $data): Patient
    {
        $family = $this->resolveFamily($actor, $data['family_id'] ?? null);

        $member = FamilyMember::where('family_id', $family->id)
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->first();

        if (! $member || ! in_array($member->role, ['owner', 'admin'], true)) {
            throw new AuthorizationException(__('api.messages.forbidden'));
        }

        return DB::transaction(function () use ($actor, $data, $family) {
            $code = isset($data['patient_code']) && trim((string) $data['patient_code']) !== ''
                ? trim((string) $data['patient_code'])
                : $this->nextPatientCode($family);

            if (Patient::where('family_id', $family->id)->where('patient_code', $code)->exists()) {
                throw ValidationException::withMessages(['patient_code' => [__('api.messages.validation_failed')]]);
            }

            $patient = new Patient;
            $patient->fill([
                'family_id' => $family->id,
                'patient_code' => $code,
                'full_name' => $data['full_name'],
                'identity_type' => $data['identity_type'] ?? null,
                'identity_number' => $data['identity_number'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? 'other',
                'blood_group' => $data['blood_group'] ?? null,
                'height_cm' => $data['height_cm'] ?? null,
                'weight_kg' => $data['weight_kg'] ?? null,
                'known_allergies' => $data['known_allergies'] ?? null,
                'preferred_hospital_id' => $this->resolveReference(Hospital::class, $data['preferred_hospital_id'] ?? null, $family),
                'preferred_clinic_id' => $this->resolveReference(Clinic::class, $data['preferred_clinic_id'] ?? null, $family),
                'medical_notes' => $data['medical_notes'] ?? null,
                'status' => $data['status'] ?? 'active',
                'created_by' => $actor->id,
            ]);
            $patient->save();

            $this->audit->log('patient.created', $patient, $patient->id, $family->id, null, $this->auditValues($patient), null, $actor);

            return $patient->refresh();
        });
    }

    public function update(Patient $patient, User $actor, array $data): Patient
    {
        return DB::transaction(function () use ($patient, $actor, $data) {
            $family = Family::findOrFail($patient->family_id);

            $data['preferred_hospital_id'] = $this->resolveReference(Hospital::class, $data['preferred_hospital_id'] ?? null, $family, $patient->preferred_hospital_id);
            $data['preferred_clinic_id'] = $this->resolveReference(Clinic::class, $data['preferred_clinic_id'] ?? null, $family, $patient->preferred_clinic_id);

            unset($data['family_id'], $data['id'], $data['ulid'], $data['created_by']);

            $patient->fill($data);
            $dirty = $patient->getDirty();
            $old = [];
            foreach (array_keys($dirty) as $key) {
                $old[$key] = $patient->getOriginal($key);
            }
            $patient->save();

            if (! empty($dirty)) {
                $this->audit->log('patient.updated', $patient, $patient->id, $patient->family_id, $old, $this->auditValues($patient, array_keys($dirty)), null, $actor);
            }

            return $patient->refresh();
        });
    }

    public function delete(Patient $patient, User $actor): void
    {
        DB::transaction(function () use ($patient, $actor) {
            $old = $this->auditValues($patient);
            $patient->delete();
            $this->audit->log('patient.deleted', $patient, $patient->id, $patient->family_id, $old, null, null, $actor);
        });
    }

    public function addContact(Patient $patient, User $actor, array $data): PatientContact
    {
        return DB::transaction(function () use ($patient, $actor, $data) {
            $contact = $patient->contacts()->create($data);
            $this->audit->log('patient_contact.created', $patient, $patient->id, $patient->family_id, null, $contact->toArray(), null, $actor);

            return $contact;
        });
    }

    public function updateContact(Patient $patient, PatientContact $contact, User $actor, array $data): PatientContact
    {
        return DB::transaction(function () use ($patient, $contact, $actor, $data) {
            $old = $contact->toArray();
            $contact->fill($data)->save();
            $this->audit->log('patient_contact.updated', $patient, $patient->id, $patient->family_id, $old, $contact->toArray(), null, $actor);

            return $contact->refresh();
        });
    }

    public function deleteContact(Patient $patient, PatientContact $contact, User $actor): void
    {
        DB::transaction(function () use ($patient, $contact, $actor) {
            $old = $contact->toArray();
            $contact->delete();
            $this->audit->log('patient_contact.deleted', $patient, $patient->id, $patient->family_id, $old, null, null, $actor);
        });
    }

    public function recordConsent(Patient $patient, User $actor, array $data): PatientConsent
    {
        return DB::transaction(function () use ($patient, $actor, $data) {
            $status = $data['status'] ?? 'granted';
            $consent = PatientConsent::create([
                'patient_id' => $patient->id,
                'consent_type' => $data['consent_type'],
                'status' => $status,
                'granted_at' => $status === 'granted' ? now() : null,
                'withdrawn_at' => $status === 'withdrawn' ? now() : null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $actor->id,
            ]);

            $this->audit->log('patient_consent.recorded', $patient, $patient->id, $patient->family_id, null, $consent->toArray(), null, $actor);

            return $consent;
        });
    }

    public function resolveFamily(User $actor, ?string $familyUlid): Family
    {
        if ($familyUlid) {
            $familyId = PublicId::toId(Family::class, $familyUlid, 'family_id');
            $family = Family::find($familyId);
            if (! $family) {
                throw ValidationException::withMessages(['family_id' => [__('api.messages.invalid_reference')]]);
            }

            $member = FamilyMember::where('family_id', $family->id)->where('user_id', $actor->id)->where('status', 'active')->first();
            if (! $member) {
                throw new AuthorizationException(__('api.messages.forbidden'));
            }

            return $family;
        }

        $family = Family::where('owner_id', $actor->id)->first()
            ?? Family::whereHas('members', function ($q) use ($actor) {
                $q->where('user_id', $actor->id)->where('status', 'active')->whereIn('role', ['owner', 'admin']);
            })->first();

        if (! $family) {
            throw ValidationException::withMessages(['family_id' => [__('api.messages.validation_failed')]]);
        }

        return $family;
    }

    protected function resolveReference(string $modelClass, mixed $value, Family $family, ?int $currentId = null): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = PublicId::toId($modelClass, $value, 'preferred_hospital_id');
        $entity = $modelClass::find($id);

        if (! $entity || ($entity->family_id !== null && (int) $entity->family_id !== (int) $family->id)) {
            throw ValidationException::withMessages(['preferred_hospital_id' => [__('api.messages.invalid_reference')]]);
        }

        return $id;
    }

    protected function nextPatientCode(Family $family): string
    {
        $count = Patient::withTrashed()->where('family_id', $family->id)->count();

        do {
            $count++;
            $code = 'PT-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
        } while (Patient::withTrashed()->where('family_id', $family->id)->where('patient_code', $code)->exists());

        return $code;
    }

    protected function auditValues(Patient $patient, ?array $only = null): array
    {
        $values = $patient->toArray();
        if ($only !== null) {
            $values = array_intersect_key($values, array_flip($only));
        }
        unset($values['created_at'], $values['updated_at'], $values['id']);

        return $values;
    }
}
