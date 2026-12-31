<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\DocumentRequest;
use App\Http\Requests\DocumentVersionRequest;
use App\Models\AiExtraction;
use App\Models\AiJob;
use App\Models\DocumentCategory;
use App\Models\DocumentRecordLink;
use App\Models\MedicalDocument;
use App\Models\OcrResult;
use App\Models\Patient;
use App\Models\ProcessingError;
use App\Models\Concerns\PublicId;
use App\Services\AuditService;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends ApiController
{
    public function __construct(
        protected DocumentService $documents,
        protected AuditService $audit,
    ) {}

    public function index(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'viewDocuments');

        $query = MedicalDocument::query()
            ->where('patient_id', $patient->id)
            ->with(['category', 'currentVersion', 'hospital']);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('tags', 'like', '%'.$search.'%');
            });
        }

        if ($category = $request->query('document_category_id')) {
            $query->where('document_category_id', PublicId::toId(DocumentCategory::class, $category, 'document_category_id'));
        }

        if ($tag = trim((string) $request->query('tag', ''))) {
            $query->where('tags', 'like', '%'.$tag.'%');
        }

        $this->applyDateRange($query, $request, 'document_date');
        $this->applySort($query, $request, ['title', 'document_date', 'created_at'], 'created_at');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(DocumentRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, 'uploadDocument');

        $doc = $this->documents->create($patient, $request->user(), $request->validated(), $request->file('file'));

        return $this->created($doc, __('api.messages.document_uploaded'));
    }

    public function show(Request $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'viewDocuments');

        $document->load(['category', 'hospital', 'currentVersion', 'versions']);
        $payload = $document->toArray();
        $payload['record_links'] = $this->recordLinks($document);
        $payload['processing_summary'] = [
            'jobs' => AiJob::where('document_id', $document->id)->count(),
            'extractions' => AiExtraction::where('document_id', $document->id)->count(),
            'ocr_pages' => OcrResult::where('medical_document_id', $document->id)->count(),
            'linked_records' => count($payload['record_links']),
        ];
        $this->audit->logSensitiveRead('medical_document.viewed', $patient, 'Document metadata viewed: '.$document->ulid);

        return $this->ok($payload);
    }

    public function records(Request $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'viewDocuments');

        $this->audit->logSensitiveRead('medical_document.records_viewed', $patient, 'Document traceability viewed: '.$document->ulid);

        return $this->ok([
            'document_id' => $document->ulid,
            'title' => $document->title,
            'record_links' => $this->recordLinks($document),
        ]);
    }

    public function processing(Request $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'viewDocuments');

        $this->audit->logSensitiveRead('medical_document.processing_viewed', $patient, 'Document processing viewed: '.$document->ulid);

        $jobs = AiJob::query()
            ->where('document_id', $document->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function (AiJob $job) {
                $row = $job->toArray();
                $row['errors'] = ProcessingError::where('ai_job_id', $job->id)->orderByDesc('id')->get()->map(fn (ProcessingError $error) => [
                    'stage' => $error->stage,
                    'error_code' => $error->error_code,
                    'message' => $error->message,
                    'attempt' => $error->attempt,
                    'retryable' => $error->retryable,
                    'resolved' => $error->resolved_at !== null,
                    'created_at' => $error->created_at?->toIso8601String(),
                ])->all();

                return $row;
            })->all();

        $extractions = AiExtraction::query()
            ->where('document_id', $document->id)
            ->with('verifications')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $ocr = OcrResult::query()
            ->where('medical_document_id', $document->id)
            ->orderBy('page_number')
            ->get()
            ->map(fn (OcrResult $result) => [
                'page_number' => $result->page_number,
                'method' => $result->method,
                'char_count' => $result->char_count,
                'confidence' => $result->confidence,
                'provider' => $result->provider,
                'metadata' => $result->metadata,
            ])->all();

        return $this->ok([
            'document_id' => $document->ulid,
            'title' => $document->title,
            'jobs' => $jobs,
            'extractions' => $extractions,
            'ocr_results' => $ocr,
            'record_links' => $this->recordLinks($document),
        ]);
    }

    public function update(DocumentRequest $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'uploadDocument');

        $document = $this->documents->update($document, $request->user(), $request->validated());

        return $this->ok($document->load(['category', 'currentVersion']), __('api.messages.updated'));
    }

    public function destroy(Request $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'deleteRecord');

        $this->documents->delete($document, $request->user());

        return $this->message(__('api.messages.deleted'));
    }

    public function versions(Request $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'viewDocuments');

        return $this->ok($document->versions()->get());
    }

    public function storeVersion(DocumentVersionRequest $request, MedicalDocument $document): JsonResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'uploadDocument');

        $version = $this->documents->addVersion($document, $request->user(), $request->file('file'), $request->validated('notes'));

        return $this->created($version, __('api.messages.document_version_uploaded'));
    }

    public function preview(Request $request, MedicalDocument $document): StreamedResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'viewDocuments');

        $version = $request->integer('version') ?: null;

        return $this->documents->stream($document, $version, true, $request->user(), 'document.viewed');
    }

    public function download(Request $request, MedicalDocument $document): StreamedResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'downloadDocument');

        $version = $request->integer('version') ?: null;

        return $this->documents->stream($document, $version, false, $request->user(), 'document.downloaded');
    }

    public function downloadVersion(Request $request, MedicalDocument $document, string $version): StreamedResponse
    {
        $patient = Patient::findOrFail($document->patient_id);
        $this->authorizePatient($patient, 'downloadDocument');

        return $this->documents->stream($document, (int) $version, false, $request->user(), 'document.downloaded');
    }

    /**
     * Map document links to public records and a reader-friendly label.
     */
    protected function recordLinks(MedicalDocument $document): array
    {
        $links = DocumentRecordLink::where('medical_document_id', $document->id)->orderByDesc('id')->get();
        $modules = [
            'medical_condition' => '#/conditions',
            'allergy' => '#/allergies',
            'medical_history' => '#/history',
            'patient_medication' => '#/medications',
            'lab_report' => '#/labs',
            'lab_result' => '#/labs',
            'vital_sign' => '#/vitals',
            'hospital_admission' => '#/admissions',
            'consultation_note' => '#/consultations',
            'treatment_record' => '#/treatment-records',
            'appointment' => '#/appointments',
        ];

        return $links->map(function (DocumentRecordLink $link) use ($modules) {
            $class = 'App\\Models\\'.Str::studly($link->record_type);
            $record = class_exists($class) ? $class::find($link->record_id) : null;
            $label = $link->record_type;
            if ($record) {
                foreach (['title', 'condition_name', 'medication_name', 'parameter_name', 'allergen', 'treatment_name', 'laboratory_name', 'reason', 'diagnosis', 'action'] as $field) {
                    if (! empty($record->{$field})) {
                        $label = (string) $record->{$field};
                        if ($link->record_type === 'patient_medication' && ! empty($record->current_dosage)) {
                            $label .= ' '.$record->current_dosage.($record->unit ? ' '.$record->unit : '');
                        }
                        break;
                    }
                }
                if ($label === $link->record_type && $link->record_type === 'vital_sign' && $record->measured_at) {
                    $label = 'Vital signs '.$record->measured_at->toDateString();
                }
            }

            return [
                'id' => $link->id,
                'record_type' => $link->record_type,
                'record_id' => $link->record_ulid,
                'label' => $label,
                'module' => $modules[$link->record_type] ?? null,
                'ai_extraction_id' => $link->ai_extraction_id ? AiExtraction::whereKey($link->ai_extraction_id)->value('ulid') : null,
                'created_at' => $link->created_at?->toIso8601String(),
            ];
        })->all();
    }
}
