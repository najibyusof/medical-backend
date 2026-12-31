<?php

namespace App\Services;

use App\Models\AiExtraction;
use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\DocumentRecordLink;
use App\Models\ExtractionVerification;
use App\Models\HospitalAdmission;
use App\Models\MedicalCondition;
use App\Models\MedicalDocument;
use App\Models\MedicalHistory;
use App\Models\Patient;
use App\Models\TreatmentRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Applies only user-confirmed extraction values to clinical tables. Every
 * created record stays unverified until separately verified, and every record
 * gets a document_record_links row for document-to-record traceability.
 */
class ExtractionVerificationService
{
    public function __construct(
        protected AuditService $audit,
        protected LabService $labs,
        protected MedicationService $medications,
        protected ClinicalRecordService $records,
        protected VitalSignService $vitals,
    ) {}

    public function verify(AiExtraction $extraction, User $actor, array $data): AiExtraction
    {
        if ($extraction->status !== 'pending_verification') {
            throw ValidationException::withMessages(['status' => [__('api.messages.validation_failed')]]);
        }

        if (array_key_exists('confirm_review', $data) && ! filter_var($data['confirm_review'], FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['confirm_review' => [__('api.messages.confirmation_required')]]);
        }

        $patient = Patient::findOrFail($extraction->patient_id);
        $extracted = $extraction->extracted_data ?? [];

        if (! empty($extracted['patient_name']) && empty($data['confirm_patient_match'])
            && ! $this->namesMatch((string) $extracted['patient_name'], (string) $patient->full_name)) {
            throw ValidationException::withMessages([
                'confirm_patient_match' => ['The patient name on the document does not match the selected patient. Confirm the match before saving.'],
            ]);
        }

        $document = $extraction->document_id ? MedicalDocument::find($extraction->document_id) : null;
        $docDate = $this->normalizeDate($data['document_date'] ?? $extracted['document_date'] ?? null) ?? now()->toDateString();
        $docUlid = $document?->ulid;
        $docType = $data['document_type'] ?? $extracted['document_type'] ?? 'other';
        $hospital = $data['hospital'] ?? $extracted['hospital'] ?? null;
        $labName = $data['laboratory_name'] ?? $extracted['laboratory_name'] ?? $hospital ?? 'Extracted document';
        $defaultDoctor = $data['doctor_name'] ?? $extracted['doctor_name'] ?? null;
        $applied = [];

        return DB::transaction(function () use ($extraction, $actor, $data, $patient, $document, $docDate, $docUlid, $docType, $hospital, $labName, $defaultDoctor, $extracted, &$applied) {
            // Medical history (legacy medical_notes is still applied for old CSV/API payloads).
            $historyLinks = [];
            $historyPayloads = is_array($data['medical_history'] ?? null) ? $data['medical_history'] : [];
            foreach ($historyPayloads as $item) {
                if (! is_array($item) || empty($item['title'])) {
                    continue;
                }
                $payload = array_filter([
                    'record_type' => $this->allowed($item['record_type'] ?? null, ['diagnosis', 'procedure', 'surgery', 'hospital_admission', 'treatment', 'complication', 'previous_condition', 'family_reported'], 'family_reported'),
                    'title' => Str::limit((string) $item['title'], 255, ''),
                    'description' => $item['description'] ?? null,
                    'record_date' => $this->normalizeDate($item['record_date'] ?? null) ?? $docDate,
                    'source' => 'document',
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $history = $this->records->create(MedicalHistory::class, $patient, $payload, $actor);
                $applied['medical_history_records'][] = $history->ulid;
                $historyLinks[] = $this->link($document, $extraction, $patient, $history, 'medical_history', $actor);
            }

            $notes = $data['medical_notes'] ?? ($extracted['medical_notes'] ?? null);
            if (! empty($notes)) {
                $history = $this->records->create(MedicalHistory::class, $patient, array_filter([
                    'record_type' => 'family_reported',
                    'title' => 'Extracted from '.Str::limit((string) $docType, 100, ''),
                    'description' => $notes,
                    'record_date' => $docDate,
                    'source' => 'document',
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null), $actor);
                $applied['medical_history'] ??= $history->ulid;
                $historyLinks[] = $this->link($document, $extraction, $patient, $history, 'medical_history', $actor);
            }
            if ($historyLinks > 0) {
                $applied['medical_history'] = $applied['medical_history'] ?? ($applied['medical_history_records'][0] ?? null);
            }

            // Conditions.
            $applied['conditions'] = [];
            foreach ((is_array($data['conditions'] ?? null) ? $data['conditions'] : []) as $item) {
                if (! is_array($item) || empty($item['condition_name'])) {
                    continue;
                }
                $payload = array_filter([
                    'condition_name' => Str::limit((string) $item['condition_name'], 255, ''),
                    'condition_code' => $item['condition_code'] ?? null,
                    'description' => $item['description'] ?? null,
                    'diagnosed_date' => $this->normalizeDate($item['diagnosed_date'] ?? null),
                    'status' => $this->allowed($item['status'] ?? null, ['active', 'chronic', 'resolved', 'inactive'], 'active'),
                    'severity' => $this->allowed($item['severity'] ?? null, ['mild', 'moderate', 'severe'], null),
                    'source' => 'document',
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $condition = $this->records->create(MedicalCondition::class, $patient, $payload, $actor);
                $applied['conditions'][] = $condition->ulid;
                $this->link($document, $extraction, $patient, $condition, 'medical_condition', $actor);
            }

            // Allergies.
            $applied['allergies'] = [];
            foreach ((is_array($data['allergies'] ?? null) ? $data['allergies'] : []) as $item) {
                if (! is_array($item) || empty($item['allergen'])) {
                    continue;
                }
                $payload = array_filter([
                    'allergen' => Str::limit((string) $item['allergen'], 255, ''),
                    'category' => $this->allowed($item['category'] ?? null, ['medication', 'food', 'environmental', 'other'], 'other'),
                    'reaction' => $item['reaction'] ?? null,
                    'severity' => $this->allowed($item['severity'] ?? null, ['mild', 'moderate', 'severe', 'life_threatening'], 'mild'),
                    'recorded_date' => $this->normalizeDate($item['recorded_date'] ?? null) ?? $docDate,
                    'notes' => $item['notes'] ?? null,
                    'source' => 'document',
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $allergy = $this->records->create(Allergy::class, $patient, $payload, $actor);
                $applied['allergies'][] = $allergy->ulid;
                $this->link($document, $extraction, $patient, $allergy, 'allergy', $actor);
            }

            // Medications with dosage instructions.
            $applied['medications'] = [];
            foreach ((is_array($data['medications'] ?? null) ? $data['medications'] : []) as $m) {
                if (! is_array($m) || empty($m['medication_name'])) {
                    continue;
                }
                $startDate = $this->normalizeDate($m['start_date'] ?? null) ?? $docDate;
                $endDate = $this->normalizeDate($m['end_date'] ?? null);
                if ($endDate && $endDate < $startDate) {
                    $endDate = null;
                }
                $instructionNotes = trim(implode("\n", array_filter([
                    $m['instructions'] ?? null,
                    'Created from verified extraction '.$extraction->ulid.'; verify against the original document.',
                ])));
                $payload = array_filter([
                    'medication_name' => Str::limit((string) $m['medication_name'], 255, ''),
                    'generic_name' => $m['generic_name'] ?? null,
                    'brand_name' => $m['brand_name'] ?? null,
                    'strength' => $m['strength'] ?? null,
                    'form' => $m['form'] ?? null,
                    'current_dosage' => isset($m['current_dosage']) ? (string) $m['current_dosage'] : null,
                    'unit' => $m['unit'] ?? null,
                    'route' => $m['route'] ?? null,
                    'frequency' => $m['frequency'] ?? null,
                    'before_after_food' => $this->allowed($m['before_after_food'] ?? null, ['before', 'after', 'with', 'none'], 'none'),
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'status' => 'active',
                    'prescriber_name' => $m['prescriber_name'] ?? $defaultDoctor,
                    'prescription_source' => 'document',
                    'prescription_document_id' => $docUlid,
                    'notes' => Str::limit($instructionNotes, 2000, ''),
                ], fn ($v) => $v !== null);
                $med = $this->medications->create($patient, $actor, $payload);
                if ($document) {
                    $med->activeDosage()->update(['supporting_document_id' => $document->id]);
                }
                $applied['medications'][] = $med->ulid;
                $this->link($document, $extraction, $patient, $med, 'patient_medication', $actor);
            }

            // Laboratory reports and results.
            $labResults = is_array($data['lab_results'] ?? null) ? $data['lab_results'] : [];
            if (! empty($labResults)) {
                $results = [];
                foreach ($labResults as $r) {
                    if (! is_array($r) || empty($r['parameter_name'])) {
                        continue;
                    }
                    $value = $r['result_value'] ?? null;
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $results[] = [
                        'parameter_name' => Str::limit((string) $r['parameter_name'], 255, ''),
                        'parameter_code' => $r['parameter_code'] ?? null,
                        'test_date' => $this->normalizeDate($r['test_date'] ?? null) ?? $docDate,
                        'result_value' => (string) $value,
                        'unit' => $r['unit'] ?? null,
                        'reference_range_text' => $r['reference_range_text'] ?? null,
                        'reference_low' => $r['reference_low'] ?? null,
                        'reference_high' => $r['reference_high'] ?? null,
                        'notes' => 'From verified extraction; verify against the original document.',
                    ];
                }
                if (! empty($results)) {
                    $report = $this->labs->createReport($patient, $actor, array_filter([
                        'laboratory_name' => $labName,
                        'report_date' => $docDate,
                        'document_id' => $docUlid,
                        'doctor_name' => $defaultDoctor,
                        'notes' => 'Created from verified extraction '.$extraction->ulid,
                        'results' => $results,
                    ], fn ($v) => $v !== null));
                    $applied['lab_report'] = $report->ulid;
                    $applied['lab_results'] = [];
                    $this->link($document, $extraction, $patient, $report, 'lab_report', $actor);
                    foreach ($report->results as $result) {
                        $applied['lab_results'][] = $result->ulid;
                        $this->link($document, $extraction, $patient, $result, 'lab_result', $actor);
                    }
                }
            }

            // Vital signs.
            $applied['vitals'] = [];
            foreach ((is_array($data['vitals'] ?? null) ? $data['vitals'] : []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $measurementFields = ['systolic', 'diastolic', 'heart_rate', 'blood_glucose', 'weight_kg', 'height_cm', 'temperature_c', 'spo2'];
                $hasValue = false;
                foreach ($measurementFields as $field) {
                    if (isset($item[$field]) && is_numeric($item[$field])) {
                        $hasValue = true;
                        break;
                    }
                }
                if (! $hasValue) {
                    continue;
                }
                $payload = $this->numericFields($item, $measurementFields) + array_filter([
                    'measured_at' => $this->normalizeDate($item['measured_at'] ?? null) ?? $docDate,
                    'blood_glucose_context' => $this->allowed($item['blood_glucose_context'] ?? null, ['fasting', 'random', 'postprandial', 'bedtime'], null),
                    'notes' => $item['notes'] ?? null,
                    'source' => 'document',
                    'supporting_document_id' => $document?->id,
                ], fn ($v) => $v !== null);
                $vital = $this->vitals->record($patient, $actor, $payload);
                $applied['vitals'][] = $vital->ulid;
                $this->link($document, $extraction, $patient, $vital, 'vital_sign', $actor);
            }

            // Hospital admissions / discharge information.
            $applied['admissions'] = [];
            foreach ((is_array($data['admissions'] ?? null) ? $data['admissions'] : []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $admissionDate = $this->normalizeDate($item['admission_date'] ?? null) ?? $docDate;
                $dischargeDate = $this->normalizeDate($item['discharge_date'] ?? null);
                if ($dischargeDate && $dischargeDate < $admissionDate) {
                    $dischargeDate = null;
                }
                $payload = array_filter([
                    'admission_date' => $admissionDate,
                    'discharge_date' => $dischargeDate,
                    'ward' => $item['ward'] ?? null,
                    'reason' => Str::limit((string) ($item['reason'] ?? $item['diagnosis'] ?? 'Hospital admission'), 255, ''),
                    'diagnosis' => $item['diagnosis'] ?? null,
                    'treatment_summary' => $item['treatment_summary'] ?? null,
                    'source' => 'document',
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $admission = $this->records->create(HospitalAdmission::class, $patient, $payload, $actor);
                $applied['admissions'][] = $admission->ulid;
                $this->link($document, $extraction, $patient, $admission, 'hospital_admission', $actor);
            }

            // Consultations.
            $applied['consultations'] = [];
            foreach ((is_array($data['consultations'] ?? null) ? $data['consultations'] : []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $payload = array_filter([
                    'consultation_date' => $this->normalizeDate($item['consultation_date'] ?? null) ?? $docDate,
                    'department' => $item['department'] ?? null,
                    'doctor_name' => $item['doctor_name'] ?? $defaultDoctor,
                    'symptoms' => $item['symptoms'] ?? null,
                    'diagnosis' => $item['diagnosis'] ?? null,
                    'treatment_instructions' => $item['treatment_instructions'] ?? null,
                    'medication_changes' => $item['medication_changes'] ?? null,
                    'investigation_instructions' => $item['investigation_instructions'] ?? null,
                    'follow_up_recommendations' => $item['follow_up_recommendations'] ?? null,
                    'additional_notes' => $item['additional_notes'] ?? null,
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $consultation = $this->records->create(ConsultationNote::class, $patient, $payload, $actor);
                $applied['consultations'][] = $consultation->ulid;
                $this->link($document, $extraction, $patient, $consultation, 'consultation_note', $actor);
            }

            // Treatment records.
            $applied['treatment_records'] = [];
            foreach ((is_array($data['treatment_records'] ?? null) ? $data['treatment_records'] : []) as $item) {
                if (! is_array($item) || empty($item['treatment_name'])) {
                    continue;
                }
                $payload = array_filter([
                    'treatment_name' => Str::limit((string) $item['treatment_name'], 255, ''),
                    'treatment_date' => $this->normalizeDate($item['treatment_date'] ?? null) ?? $docDate,
                    'description' => $item['description'] ?? null,
                    'doctor_name' => $item['doctor_name'] ?? $defaultDoctor,
                    'outcome' => $item['outcome'] ?? null,
                    'notes' => $item['notes'] ?? null,
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $treatment = $this->records->create(TreatmentRecord::class, $patient, $payload, $actor);
                $applied['treatment_records'][] = $treatment->ulid;
                $this->link($document, $extraction, $patient, $treatment, 'treatment_record', $actor);
            }

            // Appointments.
            $applied['appointments'] = [];
            foreach ((is_array($data['appointments'] ?? null) ? $data['appointments'] : []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $startTime = $item['start_time'] ?? null;
                if ($startTime && ! preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string) $startTime)) {
                    $startTime = null;
                }
                if ($startTime && strlen((string) $startTime) > 5) {
                    $startTime = substr((string) $startTime, 0, 5);
                }
                $payload = array_filter([
                    'title' => Str::limit((string) ($item['title'] ?? $item['purpose'] ?? 'Follow-up appointment'), 255, ''),
                    'appointment_type' => $this->allowed($item['appointment_type'] ?? null, ['hospital', 'clinic', 'specialist', 'blood_test', 'physiotherapy', 'procedure', 'follow_up', 'other'], 'follow_up'),
                    'appointment_date' => $this->normalizeDate($item['appointment_date'] ?? null) ?? $docDate,
                    'start_time' => $startTime,
                    'doctor_name' => $item['doctor_name'] ?? $defaultDoctor,
                    'department' => $item['department'] ?? null,
                    'purpose' => $item['purpose'] ?? null,
                    'preparation_instructions' => $item['preparation_instructions'] ?? null,
                    'required_documents' => is_array($item['required_documents'] ?? null) ? array_values(array_filter($item['required_documents'])) : null,
                    'status' => 'scheduled',
                    'supporting_document_id' => $docUlid,
                ], fn ($v) => $v !== null);
                $appointment = $this->records->create(Appointment::class, $patient, $payload, $actor);
                $applied['appointments'][] = $appointment->ulid;
                $this->link($document, $extraction, $patient, $appointment, 'appointment', $actor);
            }

            $applied['document_id'] = $docUlid;
            $applied['document_type'] = $docType;

            $extraction->forceFill([
                'status' => 'verified',
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'applied_records' => $applied,
            ])->save();

            ExtractionVerification::create([
                'ai_extraction_id' => $extraction->id,
                'patient_id' => $patient->id,
                'medical_document_id' => $document?->id,
                'verified_by' => $actor->id,
                'decision' => 'verified',
                'verified_data' => $data,
                'applied_records' => $applied,
                'created_at' => now(),
            ]);

            $this->audit->log('ai_extraction.verified', $document, $patient->id, $patient->family_id, null, [
                'extraction' => $extraction->ulid,
                'applied' => $applied,
                'counts' => $this->counts($applied),
            ], null, $actor);

            return $extraction->refresh();
        });
    }

    public function reject(AiExtraction $extraction, User $actor, ?string $reason = null): AiExtraction
    {
        $extraction->forceFill([
            'status' => 'rejected',
            'verified_by' => $actor->id,
            'verified_at' => now(),
        ])->save();

        ExtractionVerification::create([
            'ai_extraction_id' => $extraction->id,
            'patient_id' => $extraction->patient_id,
            'medical_document_id' => $extraction->document_id,
            'verified_by' => $actor->id,
            'decision' => 'rejected',
            'verified_data' => null,
            'applied_records' => null,
            'reason' => $reason,
            'created_at' => now(),
        ]);

        $this->audit->log('ai_extraction.rejected', null, $extraction->patient_id, null, null, ['extraction' => $extraction->ulid], $reason, $actor);

        return $extraction->refresh();
    }

    protected function link(?MedicalDocument $document, AiExtraction $extraction, Patient $patient, $record, string $type, User $actor): ?DocumentRecordLink
    {
        if (! $document) {
            return null;
        }

        return DocumentRecordLink::firstOrCreate(
            [
                'medical_document_id' => $document->id,
                'record_type' => $type,
                'record_id' => $record->id,
            ],
            [
                'patient_id' => $patient->id,
                'document_version_id' => $extraction->document_version_id,
                'ai_extraction_id' => $extraction->id,
                'record_ulid' => $record->ulid ?? null,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]
        );
    }

    protected function allowed(mixed $value, array $allowed, mixed $default): mixed
    {
        if ($value === null || $value === '') {
            return $default;
        }

        $value = strtolower(str_replace([' ', '-'], '_', (string) $value));

        return in_array($value, $allowed, true) ? $value : $default;
    }

    protected function numericFields(array $item, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (isset($item[$field]) && is_numeric($item[$field])) {
                $out[$field] = $item[$field] + 0;
            }
        }

        return $out;
    }

    protected function normalizeDate(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function namesMatch(?string $a, ?string $b): bool
    {
        $norm = fn ($s) => preg_replace('/[^a-z0-9 ]/', '', Str::lower(Str::ascii((string) $s)));
        $a = trim(preg_replace('/\s+/', ' ', $norm($a)));
        $b = trim(preg_replace('/\s+/', ' ', $norm($b)));

        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }

    protected function counts(array $applied): array
    {
        $counts = [];
        foreach ($applied as $key => $value) {
            if (is_array($value)) {
                $counts[$key] = count($value);
            }
        }

        return $counts;
    }
}
