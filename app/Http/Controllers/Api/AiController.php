<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\VerifyExtractionRequest;
use App\Models\AiComparison;
use App\Models\AiExtraction;
use App\Models\AiJob;
use App\Models\AiQuestionSet;
use App\Models\AiSummary;
use App\Models\MedicalDocument;
use App\Models\Patient;
use App\Models\Concerns\PublicId;
use App\Services\AiService;
use App\Services\AiUsageService;
use App\Services\AuditService;
use App\Services\DocumentProcessingService;
use App\Services\ExtractionVerificationService;
use App\Services\PatientAccessService;
use App\Services\AI\StructuredProviderFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiController extends ApiController
{
    public function __construct(
        protected AiService $ai,
        protected PatientAccessService $access,
        protected DocumentProcessingService $processing,
        protected ExtractionVerificationService $verifier,
        protected AiUsageService $usage,
        protected StructuredProviderFactory $providerFactory,
        protected AuditService $audit,
    ) {}

    public function ocr(Request $request): JsonResponse
    {
        $routeDocument = $request->route('document');

        $validated = $request->validate([
            'document_id' => ['nullable', 'string'],
            'patient_id' => [$routeDocument ? 'nullable' : 'required_without:document_id', 'nullable', 'string'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.config('documents.max_size_kb', 20480)],
        ]);

        $document = null;
        $patient = null;

        if (is_string($routeDocument) && $routeDocument !== '') {
            $routeDocument = MedicalDocument::where('ulid', $routeDocument)->firstOrFail();
        }

        if ($routeDocument instanceof MedicalDocument) {
            $document = $routeDocument;
            $patient = Patient::findOrFail($document->patient_id);
        } elseif (! empty($validated['document_id'])) {
            $document = MedicalDocument::where('ulid', $validated['document_id'])->firstOrFail();
            $patient = Patient::findOrFail($document->patient_id);
        } elseif (! empty($validated['patient_id'])) {
            $patient = Patient::where('ulid', $validated['patient_id'])->firstOrFail();
        }

        abort_unless($patient !== null, 422);

        $this->authorizePatient($patient, 'runAi');

        if (! $document && ! $request->hasFile('file')) {
            return $this->ok(null, __('api.messages.validation_failed'), 422);
        }

        $result = $this->processing->process($request->user(), $patient, $document, $request->file('file'));

        return $this->created([
            'job' => $result['job'],
            'extraction' => $result['extraction'],
            'requires_verification' => true,
            'ai_generated' => true,
            'cached' => (bool) ($result['cached'] ?? false),
            'duplicate_document_id' => $result['duplicate_document_id'] ?? null,
        ], __('api.messages.ai_generated'));
    }

    public function jobs(Request $request): JsonResponse
    {
        $query = AiJob::query()->where('user_id', $request->user()->id);

        if ($patientId = $request->query('patient_id')) {
            $query->where('patient_id', PublicId::toId(Patient::class, $patientId, 'patient_id'));
        }

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        if ($documentId = $request->query('document_id')) {
            $query->where('document_id', PublicId::toId(MedicalDocument::class, $documentId, 'document_id'));
        }

        $this->applySort($query, $request, ['created_at'], 'created_at');

        return $this->paginated($query->with(['extraction'])->paginate($this->perPage($request))->withQueryString());
    }

    public function showJob(Request $request, AiJob $aiJob): JsonResponse
    {
        abort_unless($aiJob->user_id === $request->user()->id || $request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        return $this->ok($aiJob);
    }

    public function showExtraction(Request $request, AiExtraction $aiExtraction): JsonResponse
    {
        $patient = $aiExtraction->patient_id ? Patient::find($aiExtraction->patient_id) : null;
        abort_unless($patient !== null, 404);
        $this->authorizePatient($patient, 'view');

        $this->audit->logSensitiveRead('ai.extraction_viewed', $patient, 'Extraction viewed: '.$aiExtraction->ulid);

        return $this->ok($aiExtraction->load(['job', 'verifications', 'document.currentVersion']));
    }

    public function retryJob(Request $request, AiJob $aiJob): JsonResponse
    {
        $patient = $aiJob->patient_id ? Patient::find($aiJob->patient_id) : null;
        abort_unless($patient !== null, 404);
        $this->authorizePatient($patient, 'runAi');

        $result = $this->processing->retry($request->user(), $aiJob);

        return $this->created([
            'job' => $result['job'],
            'extraction' => $result['extraction'],
            'requires_verification' => true,
            'ai_generated' => true,
            'cached' => (bool) ($result['cached'] ?? false),
            'duplicate_document_id' => $result['duplicate_document_id'] ?? null,
        ], __('api.messages.ai_retry_started'));
    }

    public function usage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_id' => ['nullable', 'string'],
            'document_id' => ['nullable', 'string'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $patient = null;
        $patientIds = null;
        if (! empty($validated['patient_id'])) {
            $patient = Patient::where('ulid', $validated['patient_id'])->firstOrFail();
            $this->authorizePatient($patient, 'useAi');
        } else {
            $patientIds = $this->access->accessiblePatientsQuery($request->user())->pluck('id')->all();
        }

        $documentId = null;
        if (! empty($validated['document_id'])) {
            $document = MedicalDocument::where('ulid', $validated['document_id'])->firstOrFail();
            $docPatient = Patient::findOrFail($document->patient_id);
            $this->authorizePatient($docPatient, 'useAi');
            if ($patient && (int) $patient->id !== (int) $docPatient->id) {
                abort(403, __('api.messages.forbidden'));
            }
            $documentId = $document->id;
            $patient = $docPatient;
            $patientIds = null;
        }

        $summary = $this->usage->summary($patient, $documentId, (int) ($validated['days'] ?? 30), $patientIds);
        $auditPatient = $patient ?? ($patientIds ? Patient::find($patientIds[0] ?? null) : null);
        if ($auditPatient) {
            $this->audit->logSensitiveRead('ai.usage_viewed', $auditPatient, 'AI usage dashboard viewed');
        }

        return $this->ok($summary);
    }

    public function options(): JsonResponse
    {
        return $this->ok($this->providerFactory->publicOptions());
    }

    public function verifyExtraction(VerifyExtractionRequest $request, AiExtraction $aiExtraction): JsonResponse
    {
        $patient = Patient::findOrFail($aiExtraction->patient_id);
        $this->authorizePatient($patient, 'applyExtraction');

        $extraction = $this->verifier->verify($aiExtraction, $request->user(), $request->validated());

        return $this->ok($extraction, __('api.messages.extraction_verified'));
    }

    public function rejectExtraction(Request $request, AiExtraction $aiExtraction): JsonResponse
    {
        $patient = Patient::findOrFail($aiExtraction->patient_id);
        $this->authorizePatient($patient, 'applyExtraction');

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $extraction = $this->verifier->reject($aiExtraction, $request->user(), $validated['reason'] ?? null);

        return $this->ok($extraction, __('api.messages.extraction_rejected'));
    }

    public function summarize(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_id' => ['required', 'string'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $patient = Patient::where('ulid', $validated['patient_id'])->firstOrFail();
        $this->authorizePatient($patient, 'runAi');

        $summary = $this->ai->summarize($patient, $request->user(), $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        return $this->created(array_merge($summary->toArray(), [
            'ai_generated' => true,
            'provider' => $summary->provider,
            'model' => $summary->model,
            'generated_at' => $summary->generated_at?->toIso8601String(),
            'disclaimer' => config('ai.disclaimer'),
        ]), __('api.messages.ai_generated'));
    }

    public function summaries(Request $request): JsonResponse
    {
        $query = AiSummary::query()->with([]);

        if ($patientId = $request->query('patient_id')) {
            $patient = Patient::where('ulid', $patientId)->firstOrFail();
            $this->authorizePatient($patient, 'useAi');
            $query->where('patient_id', $patient->id);
        } else {
            $ids = $this->access->accessiblePatientsQuery($request->user())->pluck('id');
            $query->whereIn('patient_id', $ids);
        }

        $this->applySort($query, $request, ['generated_at', 'created_at'], 'generated_at');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function acceptSummary(Request $request, AiSummary $aiSummary): JsonResponse
    {
        $patient = Patient::findOrFail($aiSummary->patient_id);
        $this->authorizePatient($patient, 'runAi');

        $summary = $this->ai->setSummaryStatus($aiSummary, $request->user(), 'accepted');

        return $this->ok($summary, __('api.messages.accepted'));
    }

    public function rejectSummary(Request $request, AiSummary $aiSummary): JsonResponse
    {
        $patient = Patient::findOrFail($aiSummary->patient_id);
        $this->authorizePatient($patient, 'runAi');

        $summary = $this->ai->setSummaryStatus($aiSummary, $request->user(), 'rejected');

        return $this->ok($summary, __('api.messages.rejected'));
    }

    public function compare(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_id' => ['required', 'string'],
            'parameters' => ['nullable', 'array'],
            'parameters.*' => ['string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $patient = Patient::where('ulid', $validated['patient_id'])->firstOrFail();
        $this->authorizePatient($patient, 'useAi');

        $comparison = $this->ai->compare($patient, $request->user(), $validated['parameters'] ?? [], $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        return $this->created(array_merge($comparison->toArray(), ['ai_generated' => true]), __('api.messages.ai_generated'));
    }

    public function showComparison(Request $request, AiComparison $aiComparison): JsonResponse
    {
        $patient = Patient::findOrFail($aiComparison->patient_id);
        $this->authorizePatient($patient, 'useAi');

        return $this->ok(array_merge($aiComparison->toArray(), ['ai_generated' => true]));
    }

    public function questions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_id' => ['required', 'string'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $patient = Patient::where('ulid', $validated['patient_id'])->firstOrFail();
        $this->authorizePatient($patient, 'runAi');

        $set = $this->ai->questions($patient, $request->user(), $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        return $this->created(array_merge($set->toArray(), [
            'ai_generated' => true,
            'notice' => __('api.labels.suggested_questions_notice'),
            'disclaimer' => config('ai.disclaimer'),
        ]), __('api.messages.ai_generated'));
    }

    public function questionSets(Request $request): JsonResponse
    {
        $query = AiQuestionSet::query();

        if ($patientId = $request->query('patient_id')) {
            $patient = Patient::where('ulid', $patientId)->firstOrFail();
            $this->authorizePatient($patient, 'useAi');
            $query->where('patient_id', $patient->id);
        } else {
            $ids = $this->access->accessiblePatientsQuery($request->user())->pluck('id');
            $query->whereIn('patient_id', $ids);
        }

        $this->applySort($query, $request, ['generated_at', 'created_at'], 'generated_at');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }
}
