<?php

namespace App\Services;

use App\Models\AiComparison;
use App\Models\AiJob;
use App\Models\AiQuestionSet;
use App\Models\AiSourceReference;
use App\Models\AiSummary;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\HospitalAdmission;
use App\Models\LabResult;
use App\Models\MedicalCondition;
use App\Models\MedicalHistory;
use App\Models\MedicationHistory;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\FollowUpAction;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\AI\Contracts\LlmProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AiService
{
    public function __construct(
        protected LlmProvider $llm,
        protected AuditService $audit,
        protected LabService $labs,
    ) {}

    public function summarize(Patient $patient, User $actor, ?string $from = null, ?string $to = null): AiSummary
    {
        $context = $this->summaryContext($patient, $from, $to);

        $job = AiJob::create([
            'user_id' => $actor->id,
            'patient_id' => $patient->id,
            'type' => 'summary',
            'status' => 'processing',
            'provider' => $this->llm->name(),
            'input_payload' => ['date_from' => $from, 'date_to' => $to],
            'started_at' => now(),
        ]);

        try {
            $output = $this->llm->generate('summary', $context);

            $summary = AiSummary::create([
                'ai_job_id' => $job->id,
                'patient_id' => $patient->id,
                'date_from' => $from,
                'date_to' => $to,
                'content' => $output['content'],
                'structured' => $output['structured'],
                'source_references' => $context['sources'],
                'provider' => $output['provider'],
                'model' => $output['model'],
                'generated_at' => now(),
                'status' => 'draft',
            ]);

            $this->storeSourceReferences('summary', $summary->id, $context['sources']);

            $job->forceFill([
                'status' => 'completed',
                'model' => $output['model'],
                'provider' => $output['provider'],
                'output_payload' => ['summary_id' => $summary->ulid],
                'completed_at' => now(),
            ])->save();

            $this->audit->log('ai.summary_generated', $summary, $patient->id, $patient->family_id, null, ['job' => $job->ulid, 'provider' => $output['provider']], null, $actor);

            return $summary->refresh();
        } catch (\Throwable $e) {
            $this->failJob($job, $e, $actor, $patient);
            throw ValidationException::withMessages(['ai' => [__('api.messages.ai_failed').' '.$e->getMessage()]]);
        }
    }

    public function compare(Patient $patient, User $actor, array $parameters, ?string $from = null, ?string $to = null): AiComparison
    {
        $comparison = $this->labs->comparison($patient, $parameters, $from, $to);

        $job = AiJob::create([
            'user_id' => $actor->id,
            'patient_id' => $patient->id,
            'type' => 'laboratory_comparison',
            'status' => 'processing',
            'provider' => $this->llm->name(),
            'input_payload' => ['parameters' => $parameters, 'date_from' => $from, 'date_to' => $to],
            'started_at' => now(),
        ]);

        try {
            $output = $this->llm->generate('comparison', [
                'comparison' => $comparison,
                'patient' => ['id' => $patient->ulid, 'name' => $patient->full_name],
            ]);

            $sources = [];
            foreach ($comparison['series'] as $series) {
                foreach ($series['points'] as $point) {
                    $sources[] = [
                        'type' => 'lab_result',
                        'reference' => $point['result_id'],
                        'label' => $series['parameter'].' '.$point['value'].' '.($point['unit'] ?? '').' ('.$point['test_date'].')',
                    ];
                }
            }

            $record = AiComparison::create([
                'ai_job_id' => $job->id,
                'patient_id' => $patient->id,
                'parameters' => $parameters,
                'date_from' => $from,
                'date_to' => $to,
                'result' => [
                    'comparison' => $comparison,
                    'analysis' => $output['structured'],
                    'analysis_text' => $output['content'],
                    'ai_generated' => true,
                    'provider' => $output['provider'],
                    'model' => $output['model'],
                    'generated_at' => now()->toIso8601String(),
                    'disclaimer' => config('ai.disclaimer'),
                ],
                'generated_at' => now(),
                'status' => 'draft',
            ]);

            $this->storeSourceReferences('comparison', $record->id, $sources);

            $job->forceFill([
                'status' => 'completed',
                'model' => $output['model'],
                'provider' => $output['provider'],
                'output_payload' => ['comparison_id' => $record->ulid],
                'completed_at' => now(),
            ])->save();

            $this->audit->log('ai.comparison_generated', $record, $patient->id, $patient->family_id, null, ['job' => $job->ulid], null, $actor);

            return $record->refresh();
        } catch (\Throwable $e) {
            $this->failJob($job, $e, $actor, $patient);
            throw ValidationException::withMessages(['ai' => [__('api.messages.ai_failed').' '.$e->getMessage()]]);
        }
    }

    public function questions(Patient $patient, User $actor, ?string $from = null, ?string $to = null): AiQuestionSet
    {
        $context = $this->questionsContext($patient, $from, $to);

        $job = AiJob::create([
            'user_id' => $actor->id,
            'patient_id' => $patient->id,
            'type' => 'doctor_questions',
            'status' => 'processing',
            'provider' => $this->llm->name(),
            'input_payload' => ['date_from' => $from, 'date_to' => $to],
            'started_at' => now(),
        ]);

        try {
            $output = $this->llm->generate('doctor_questions', $context);

            $questions = $output['structured']['questions'] ?? collect(explode("\n", $output['content']))->filter()->map(fn ($q) => [
                'question' => trim($q),
                'reason' => null,
                'source_type' => null,
                'source_reference' => null,
            ])->values()->all();

            $record = AiQuestionSet::create([
                'ai_job_id' => $job->id,
                'patient_id' => $patient->id,
                'questions' => $questions,
                'source_references' => $context['sources'],
                'generated_at' => now(),
                'status' => 'draft',
            ]);

            $this->storeSourceReferences('question_set', $record->id, $context['sources']);

            $job->forceFill([
                'status' => 'completed',
                'model' => $output['model'],
                'provider' => $output['provider'],
                'output_payload' => ['question_set_id' => $record->ulid],
                'completed_at' => now(),
            ])->save();

            $this->audit->log('ai.question_set_generated', $record, $patient->id, $patient->family_id, null, ['job' => $job->ulid], null, $actor);

            return $record->refresh();
        } catch (\Throwable $e) {
            $this->failJob($job, $e, $actor, $patient);
            throw ValidationException::withMessages(['ai' => [__('api.messages.ai_failed').' '.$e->getMessage()]]);
        }
    }

    public function setSummaryStatus(AiSummary $summary, User $actor, string $status): AiSummary
    {
        $summary->forceFill([
            'status' => $status,
            'accepted_by' => $status === 'accepted' ? $actor->id : null,
            'accepted_at' => $status === 'accepted' ? now() : null,
        ])->save();

        $this->audit->log('ai.summary_'.$status, $summary, $summary->patient_id, null, null, ['summary' => $summary->ulid], null, $actor);

        return $summary->refresh();
    }

    protected function failJob(AiJob $job, \Throwable $e, User $actor, Patient $patient): void
    {
        $job->forceFill([
            'status' => 'failed',
            'error_message' => Str::limit($e->getMessage(), 1000),
            'completed_at' => now(),
        ])->save();

        $this->audit->log('ai.job_failed', null, $patient->id, $patient->family_id, null, ['job' => $job->ulid, 'type' => $job->type], $e->getMessage(), $actor);
    }

    protected function summaryContext(Patient $patient, ?string $from, ?string $to): array
    {
        $sources = [];
        $addSource = function (string $type, $record, string $label) use (&$sources) {
            $sources[] = [
                'type' => $type,
                'reference' => class_basename($record).':'.($record->ulid ?? $record->id),
                'label' => $label,
            ];
        };

        $conditions = MedicalCondition::where('patient_id', $patient->id)
            ->whereIn('status', ['active', 'chronic'])
            ->get()
            ->map(function ($c) use ($addSource) {
                $addSource('condition', $c, $c->condition_name);

                return [
                    'name' => $c->condition_name,
                    'status' => $c->status,
                    'source' => $c->source,
                    'verification' => $c->verification_status,
                    'diagnosed_date' => $c->diagnosed_date?->toDateString(),
                    'reference' => 'MedicalCondition:'.$c->ulid,
                ];
            })->all();

        $medications = PatientMedication::where('patient_id', $patient->id)->where('status', 'active')->get()
            ->map(function ($m) use ($addSource) {
                $addSource('patient_medication', $m, $m->medication_name);

                return [
                    'name' => $m->medication_name,
                    'dosage' => $m->current_dosage,
                    'unit' => $m->unit,
                    'frequency' => $m->frequency,
                    'route' => $m->route,
                    'start_date' => $m->start_date?->toDateString(),
                    'reference' => 'PatientMedication:'.$m->ulid,
                ];
            })->all();

        $changesQuery = MedicationHistory::whereHas('medication', fn ($q) => $q->withTrashed()->where('patient_id', $patient->id))
            ->with(['medication' => fn ($q) => $q->withTrashed()]);
        if ($from) {
            $changesQuery->whereDate('effective_date', '>=', $from);
        }
        if ($to) {
            $changesQuery->whereDate('effective_date', '<=', $to);
        }
        $changes = $changesQuery->orderByDesc('effective_date')->limit(10)->get()
            ->map(function ($h) use ($addSource) {
                $addSource('medication_history', $h, ($h->medication?->medication_name ?? 'Medication').' '.$h->change_type);

                return [
                    'medication' => $h->medication?->medication_name,
                    'change_type' => $h->change_type,
                    'effective_date' => $h->effective_date?->toDateString(),
                    'previous' => $h->previous_values,
                    'new' => $h->new_values,
                    'reference' => 'MedicationHistory:'.$h->id,
                ];
            })->all();

        $labsQuery = LabResult::where('patient_id', $patient->id);
        if ($from) {
            $labsQuery->whereDate('test_date', '>=', $from);
        }
        if ($to) {
            $labsQuery->whereDate('test_date', '<=', $to);
        }
        $labs = $labsQuery->orderByDesc('test_date')->limit(20)->get()
            ->map(function ($l) use ($addSource) {
                $addSource('lab_result', $l, $l->parameter_name.' '.$l->result_value.' '.($l->unit ?? ''));

                return [
                    'name' => $l->parameter_name,
                    'value' => $l->result_value,
                    'unit' => $l->unit,
                    'reference' => $l->reference_range_text,
                    'flag' => $l->flag,
                    'date' => $l->test_date?->toDateString(),
                    'reference_id' => 'LabResult:'.$l->ulid,
                ];
            })->all();

        $vitalsQuery = VitalSign::where('patient_id', $patient->id);
        if ($from) {
            $vitalsQuery->whereDate('measured_at', '>=', $from);
        }
        if ($to) {
            $vitalsQuery->whereDate('measured_at', '<=', $to);
        }
        $vitals = $vitalsQuery->orderByDesc('measured_at')->limit(10)->get()
            ->map(function ($v) use ($addSource) {
                $addSource('vital_signs', $v, 'Vital signs '.$v->measured_at?->toDateString());

                return [
                    'date' => $v->measured_at?->toDateTimeString(),
                    'bp' => $v->systolic && $v->diastolic ? $v->systolic.'/'.$v->diastolic : null,
                    'heart_rate' => $v->heart_rate,
                    'blood_glucose' => $v->blood_glucose ? $v->blood_glucose.' '.$v->blood_glucose_context : null,
                    'weight_kg' => $v->weight_kg,
                    'spo2' => $v->spo2,
                    'temperature_c' => $v->temperature_c,
                    'flags' => collect($v->abnormal_flags ?? [])->pluck('metric')->all(),
                    'reference' => 'VitalSign:'.$v->ulid,
                ];
            })->all();

        $appointmentsQuery = Appointment::where('patient_id', $patient->id)->with(['hospital', 'clinic']);
        if ($from) {
            $appointmentsQuery->whereDate('appointment_date', '>=', $from);
        }
        if ($to) {
            $appointmentsQuery->whereDate('appointment_date', '<=', $to);
        }
        $appointments = $appointmentsQuery->orderByDesc('appointment_date')->limit(5)->get()
            ->map(function ($a) use ($addSource) {
                $addSource('appointment', $a, $a->title);

                return [
                    'title' => $a->title,
                    'date' => $a->appointment_date?->toDateString(),
                    'status' => $a->status,
                    'location' => $a->hospital?->name ?? $a->clinic?->name,
                    'reference' => 'Appointment:'.$a->ulid,
                ];
            })->all();

        $admissionsQuery = HospitalAdmission::where('patient_id', $patient->id);
        if ($from) {
            $admissionsQuery->whereDate('admission_date', '>=', $from);
        }
        if ($to) {
            $admissionsQuery->whereDate('admission_date', '<=', $to);
        }
        $admissions = $admissionsQuery->orderByDesc('admission_date')->limit(3)->get()
            ->map(function ($a) use ($addSource) {
                $addSource('hospital_admission', $a, $a->reason);

                return [
                    'reason' => $a->reason,
                    'admission_date' => $a->admission_date?->toDateString(),
                    'discharge_date' => $a->discharge_date?->toDateString(),
                    'reference' => 'HospitalAdmission:'.$a->ulid,
                ];
            })->all();

        $consultationsQuery = ConsultationNote::where('patient_id', $patient->id);
        if ($from) {
            $consultationsQuery->whereDate('consultation_date', '>=', $from);
        }
        if ($to) {
            $consultationsQuery->whereDate('consultation_date', '<=', $to);
        }
        $consultations = $consultationsQuery->orderByDesc('consultation_date')->limit(5)->get()
            ->map(function ($c) use ($addSource) {
                $addSource('consultation', $c, 'Consultation '.$c->consultation_date?->toDateString());

                return [
                    'date' => $c->consultation_date?->toDateString(),
                    'diagnosis' => $c->diagnosis,
                    'symptoms' => $c->symptoms,
                    'follow_up' => $c->follow_up_recommendations,
                    'reference' => 'ConsultationNote:'.$c->ulid,
                ];
            })->all();

        $pendingFollowUps = FollowUpAction::where('patient_id', $patient->id)->where('status', 'pending')->orderBy('due_date')->limit(5)->get()
            ->map(fn ($f) => [
                'action' => $f->action,
                'due_date' => $f->due_date?->toDateString(),
            ])->all();

        return [
            'patient' => [
                'id' => $patient->ulid,
                'name' => $patient->full_name,
                'code' => $patient->patient_code,
                'gender' => $patient->gender,
                'date_of_birth' => $patient->date_of_birth?->toDateString(),
                'known_allergies' => $patient->known_allergies,
            ],
            'date_from' => $from,
            'date_to' => $to,
            'conditions' => $conditions,
            'medications' => $medications,
            'medication_changes' => $changes,
            'lab_results' => $labs,
            'vitals' => $vitals,
            'appointments' => $appointments,
            'admissions' => $admissions,
            'consultations' => $consultations,
            'pending_follow_ups' => $pendingFollowUps,
            'disclaimer' => config('ai.disclaimer'),
            'sources' => $sources,
        ];
    }

    protected function questionsContext(Patient $patient, ?string $from, ?string $to): array
    {
        $sources = [];

        $conditions = MedicalCondition::where('patient_id', $patient->id)->whereIn('status', ['active', 'chronic'])->get()
            ->map(function ($c) use (&$sources) {
                $sources[] = ['type' => 'condition', 'reference' => 'MedicalCondition:'.$c->ulid, 'label' => $c->condition_name];

                return ['name' => $c->condition_name, 'reference' => 'MedicalCondition:'.$c->ulid];
            })->all();

        $medications = PatientMedication::where('patient_id', $patient->id)->where('status', 'active')->get()
            ->map(function ($m) use (&$sources) {
                $sources[] = ['type' => 'patient_medication', 'reference' => 'PatientMedication:'.$m->ulid, 'label' => $m->medication_name];

                return ['name' => $m->medication_name, 'dosage' => $m->current_dosage, 'unit' => $m->unit, 'reference' => 'PatientMedication:'.$m->ulid];
            })->all();

        $labsQuery = LabResult::where('patient_id', $patient->id)->whereIn('flag', ['low', 'high', 'abnormal'])->orderByDesc('test_date')->limit(10);
        $flagged = $labsQuery->get()->map(function ($l) use (&$sources) {
            $sources[] = ['type' => 'lab_result', 'reference' => 'LabResult:'.$l->ulid, 'label' => $l->parameter_name.' '.$l->result_value.' '.($l->unit ?? '')];

            return [
                'name' => $l->parameter_name,
                'value' => $l->result_value,
                'unit' => $l->unit,
                'date' => $l->test_date?->toDateString(),
                'reference' => $l->reference_range_text,
                'reference_id' => 'LabResult:'.$l->ulid,
            ];
        })->all();

        $consultationsQuery = ConsultationNote::where('patient_id', $patient->id)->orderByDesc('consultation_date')->limit(5);
        $consultations = $consultationsQuery->get()->map(function ($c) use (&$sources) {
            $sources[] = ['type' => 'consultation', 'reference' => 'ConsultationNote:'.$c->ulid, 'label' => 'Consultation '.$c->consultation_date?->toDateString()];

            return [
                'date' => $c->consultation_date?->toDateString(),
                'diagnosis' => $c->diagnosis,
                'symptoms' => $c->symptoms,
                'follow_up' => $c->follow_up_recommendations,
                'reference' => 'ConsultationNote:'.$c->ulid,
            ];
        })->all();

        $symptoms = MedicalHistory::where('patient_id', $patient->id)->where('record_type', 'family_reported')->orderByDesc('record_date')->limit(10)->get()
            ->map(function ($h) use (&$sources) {
                $sources[] = ['type' => 'medical_history', 'reference' => 'MedicalHistory:'.$h->ulid, 'label' => $h->title];

                return ['description' => $h->description ?: $h->title, 'date' => $h->record_date?->toDateString(), 'reference' => 'MedicalHistory:'.$h->ulid];
            })->all();

        $followUps = FollowUpAction::where('patient_id', $patient->id)->where('status', 'pending')->orderBy('due_date')->limit(5)->get()
            ->map(fn ($f) => ['action' => $f->action, 'due_date' => $f->due_date?->toDateString()])->all();

        return [
            'patient' => ['id' => $patient->ulid, 'name' => $patient->full_name],
            'date_from' => $from,
            'date_to' => $to,
            'conditions' => $conditions,
            'medications' => $medications,
            'flagged_labs' => $flagged,
            'consultations' => $consultations,
            'symptoms' => $symptoms,
            'pending_follow_ups' => $followUps,
            'disclaimer' => config('ai.disclaimer'),
            'sources' => $sources,
        ];
    }

    protected function storeSourceReferences(string $entityType, int $entityId, array $sources): void
    {
        foreach ($sources as $source) {
            AiSourceReference::create([
                'ai_entity_type' => $entityType,
                'ai_entity_id' => $entityId,
                'source_type' => $source['type'] ?? 'unknown',
                'source_id' => null,
                'source_reference' => $source['reference'] ?? null,
                'label' => Str::limit((string) ($source['label'] ?? ''), 250, ''),
                'created_at' => now(),
            ]);
        }
    }
}
