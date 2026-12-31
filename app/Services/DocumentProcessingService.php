<?php

namespace App\Services;

use App\Models\AiExtraction;
use App\Models\AiJob;
use App\Models\AiUsageLog;
use App\Models\DocumentCategory;
use App\Models\DocumentVersion;
use App\Models\MedicalDocument;
use App\Models\OcrResult;
use App\Models\Patient;
use App\Models\ProcessingError;
use App\Models\User;
use App\Services\AI\Contracts\OcrProvider;
use App\Services\AI\DocumentProcessingException;
use App\Services\AI\DocumentPromptLibrary;
use App\Services\AI\DocumentSchemas;
use App\Services\AI\FakeOcrProvider;
use App\Services\AI\LocalPdfTextExtractor;
use App\Services\AI\NullOcrProvider;
use App\Services\AI\PdfPageRenderer;
use App\Services\AI\StructuredOutputValidator;
use App\Services\AI\StructuredProviderFactory;
use App\Services\AI\StructuredResponseParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Optimised document processing pipeline:
 * local PDF text detection -> OCR only scanned pages/images -> classification ->
 * relevant page selection -> typed extraction -> validation -> cached result.
 * Never writes to clinical tables; outputs stay pending_verification.
 */
class DocumentProcessingService
{
    public function __construct(
        protected LocalPdfTextExtractor $pdfText,
        protected PdfPageRenderer $renderer,
        protected OcrProvider $ocr,
        protected StructuredProviderFactory $providers,
        protected DocumentSchemas $schemas,
        protected DocumentPromptLibrary $prompts,
        protected StructuredOutputValidator $validator,
        protected StructuredResponseParser $parser,
        protected AiUsageService $usage,
        protected DocumentService $documents,
        protected AuditService $audit,
    ) {}

    /**
     * @return array{job: AiJob, extraction: AiExtraction, cached: bool, duplicate_document_id: ?string}
     */
    public function process(
        User $actor,
        ?Patient $patient,
        ?MedicalDocument $document,
        ?UploadedFile $file = null,
        ?string $filename = null,
        ?AiJob $retryOf = null,
    ): array {
        $source = $this->resolveSource($actor, $patient, $document, $file, $filename);
        $patient = $source['patient'];
        $document = $source['document'];

        $cacheKey = $this->cacheKey($patient->id, $source['checksum']);
        $duplicate = $this->findDuplicateDocument($patient->id, $source['checksum'], $source['version_id']);

        $cached = $this->findCachedExtraction($patient->id, $cacheKey, $source['version_id']);
        if ($cached) {
            $result = $this->returnCached($actor, $patient, $document, $source, $cacheKey, $cached, $duplicate, $retryOf);

            return $result;
        }

        $job = AiJob::create([
            'user_id' => $actor->id,
            'patient_id' => $patient->id,
            'type' => 'ocr',
            'status' => 'processing',
            'document_id' => $document?->id,
            'document_version_id' => $source['version_id'],
            'parent_job_id' => $retryOf?->id,
            'attempt' => $retryOf ? ((int) $retryOf->attempt + 1) : 1,
            'input_payload' => array_filter([
                'document_id' => $document?->ulid,
                'filename' => $source['filename'],
                'mime' => $source['mime'],
                'checksum' => $source['checksum'],
                'retry_of' => $retryOf?->ulid,
                'duplicate_of_document_id' => $duplicate?->ulid,
            ], fn ($v) => $v !== null),
            'cache_key' => $cacheKey,
            'cached' => false,
            'started_at' => now(),
        ]);

        $cost = ['estimated' => 0.0, 'actual' => 0.0];
        $stage = 'analyze';

        try {
            $this->assertBudget($document, 0, 0.0, 'analyze');

            // 1. Local text detection and page-level OCR.
            $analysis = $this->pdfText->extract($source['absolute_path'], $source['mime']);
            $pages = $analysis['pages'];
            $pageCount = (int) $analysis['page_count'];

            $maxPages = (int) config('ai.limits.max_pages_per_document', 25);
            if ($maxPages > 0 && $pageCount > $maxPages) {
                throw new DocumentProcessingException(
                    __('api.messages.ai_limit_max_pages', ['limit' => $maxPages]),
                    'max_pages_exceeded',
                    'analyze',
                    false,
                );
            }

            $ocrPageNumbers = array_values(array_map(
                fn ($page) => (int) $page['page'],
                array_filter($pages, fn ($page) => ! empty($page['needs_ocr']))
            ));

            $maxImages = (int) config('ai.limits.max_images_per_document', 10);
            if ($maxImages > 0 && count($ocrPageNumbers) > $maxImages) {
                throw new DocumentProcessingException(
                    __('api.messages.ai_limit_max_images', ['limit' => $maxImages]),
                    'max_images_exceeded',
                    'ocr',
                    false,
                );
            }

            $stage = 'ocr';
            $ocrResult = $this->runOcrPages($actor, $patient, $document, $source, $job, $pages, $ocrPageNumbers, $cost);
            $pages = $ocrResult['pages'];
            $ocrPagesUsed = $ocrResult['ocr_pages'];

            // Store per-page OCR / embedded text results.
            $this->storeOcrResults($job, $patient, $document, $source, $pages);

            $allText = trim(implode("\n\n", array_filter(array_map(fn ($p) => trim((string) ($p['text'] ?? '')), $pages))));
            if ($allText === '') {
                throw new DocumentProcessingException(
                    __('api.messages.ai_no_text_extracted'),
                    'no_text_extracted',
                    'ocr',
                    true,
                );
            }

            // 2. Classify the document before choosing the extraction strategy.
            $stage = 'classify';
            $classificationText = Str::limit($this->pagesText($pages, 3, 8000), 8000, '');

            $classifier = $this->providers->forTask('classification');
            $classification = $this->classify(
                $actor, $patient, $document, $job, $classifier,
                $classificationText, $source['filename'], $source['category_slug'], $cost
            );
            $documentType = $classification['document_type'];
            $classificationConfidence = $classification['confidence'];

            // 3. Select only relevant pages for extraction.
            $stage = 'select_pages';
            $selection = $this->selectRelevantPages($pages, $documentType);
            $selectedPages = $selection['selected'];
            $extractionText = $this->pagesText($selectedPages, count($selectedPages) ?: 1, (int) config('ai.limits.max_input_chars', 48000));

            $processedPages = [
                'total' => $pageCount,
                'extractor' => $analysis['extractor'],
                'embedded_text' => array_values(array_map(fn ($p) => (int) $p['page'], array_filter($pages, fn ($p) => empty($p['needs_ocr'])))),
                'ocr' => $ocrPagesUsed,
                'selected_for_extraction' => $selection['selected_numbers'],
                'skipped' => $selection['skipped_numbers'],
                'locale' => substr((string) app()->getLocale(), 0, 2),
            ];

            $job->forceFill([
                'document_type' => $documentType,
                'classification_confidence' => $classificationConfidence,
                'strategy' => $classification['strategy'],
                'page_count' => $pageCount,
                'processed_pages' => $processedPages,
            ])->save();

            // 4. Extract structured data with the prompt/schema for this document type.
            $stage = 'extract';
            $task = 'extraction_' . $classification['strategy'];
            $extractor = $this->providers->forTask($task);
            $prompt = $this->prompts->extraction($documentType);
            $schema = $this->schemas->extraction($documentType);

            $extractionInput = [
                'document_type' => $documentType,
                'filename' => $source['filename'],
                'pages' => $selection['selected_numbers'],
                'text' => $extractionText !== '' ? $extractionText : $classificationText,
            ];

            $taskConfig = (array) config("ai.tasks.{$task}", []);
            $inputChars = mb_strlen($prompt) + mb_strlen(json_encode($extractionInput, JSON_UNESCAPED_UNICODE) ?: '');
            $preEstimate = $this->usage->estimateFromChars(
                $extractor->name(),
                $extractor->model(),
                $inputChars,
                (int) ($taskConfig['max_tokens'] ?? 2200),
                count($ocrPagesUsed)
            );
            $this->assertBudget($document, $preEstimate['total_tokens'], $preEstimate['estimated_cost'], 'extract');

            $extractResult = $extractor->complete('extraction', $prompt, $extractionInput, $schema, [
                'document_type' => $documentType,
                'temperature' => (float) ($taskConfig['temperature'] ?? 0.1),
                'max_tokens' => (int) ($taskConfig['max_tokens'] ?? 2200),
                'image_count' => count($ocrPagesUsed),
            ]);

            $extractedRaw = $extractResult['structured'];
            if (empty($extractedRaw) && trim((string) ($extractResult['content'] ?? '')) !== '') {
                $extractedRaw = $this->parser->decode($extractResult['content']);
            }
            if (! is_array($extractedRaw) || empty($extractedRaw)) {
                throw new DocumentProcessingException(
                    __('api.messages.ai_invalid_output'),
                    'invalid_ai_output',
                    'extract',
                    true,
                );
            }

            $this->recordStructuredUsage($actor, $patient, $document, $job, 'extraction', $extractor->name(), $extractor->model(), $extractResult, $preEstimate, mb_strlen($extractionText), count($selectedPages), $cost);

            // 5. Validate against the predefined schema.
            $stage = 'validate';
            $validated = $this->validator->validate($extractedRaw, $schema, $documentType);
            $extracted = $validated['data'];

            // The extraction provider can refine type, but invalid values already fall back to classification.
            $finalType = in_array($extracted['document_type'] ?? null, DocumentSchemas::DOCUMENT_TYPES, true)
                ? $extracted['document_type']
                : $documentType;

            $extracted['document_type'] = $finalType;
            $extracted['document_date'] = $this->normalizeDate($extracted['document_date'] ?? null);
            $extracted['patient_name_matches'] = $patient && ! empty($extracted['patient_name'])
                ? $this->namesMatch((string) $extracted['patient_name'], (string) $patient->full_name)
                : null;
            $extracted['requires_patient_confirmation'] = $extracted['patient_name_matches'] === false;
            $extracted['raw_text'] = Str::limit($allText !== '' ? $allText : $extractionText, 5000, '');
            if ($duplicate) {
                $extracted['duplicate_of_document_id'] = $duplicate->ulid;
            }
            $extracted['confidence'] = $validated['confidence'];
            $extracted['missing_fields'] = $validated['missing_fields'];
            $extracted['ambiguous_fields'] = $validated['ambiguous_fields'];

            $pageReferences = array_map(fn ($p) => [
                'page' => (int) $p['page'],
                'method' => $p['method'] ?? (! empty($p['needs_ocr']) ? 'ocr' : 'embedded_text'),
                'chars' => (int) ($p['char_count'] ?? mb_strlen(trim((string) ($p['text'] ?? '')))),
                'confidence' => $p['confidence'] ?? null,
            ], $pages);

            $providerName = $extractResult['provider'];
            $modelName = $extractResult['model'];

            $extraction = AiExtraction::create([
                'ai_job_id' => $job->id,
                'patient_id' => $patient->id,
                'document_id' => $document?->id,
                'document_version_id' => $source['version_id'],
                'document_type' => $finalType,
                'strategy' => $classification['strategy'] . ($selectedPages ? '' : '_no_pages'),
                'schema_version' => DocumentSchemas::SCHEMA_VERSION,
                'extracted_data' => $extracted,
                'confidence' => $validated['confidence'],
                'missing_fields' => $validated['missing_fields'],
                'ambiguous_fields' => $validated['ambiguous_fields'],
                'page_references' => $pageReferences,
                'provider' => $providerName,
                'model' => $modelName,
                'cache_key' => $cacheKey,
                'cached' => false,
                'status' => 'pending_verification',
            ]);

            $job->forceFill([
                'status' => 'completed',
                'provider' => $providerName,
                'model' => $modelName,
                'estimated_cost' => round($cost['estimated'], 8),
                'actual_cost' => round($cost['actual'], 8),
                'currency' => 'USD',
                'output_payload' => [
                    'extraction_id' => $extraction->ulid,
                    'document_type' => $finalType,
                    'cached' => false,
                    'duplicate_of_document_id' => $duplicate?->ulid,
                ],
                'completed_at' => now(),
            ])->save();

            if ($retryOf) {
                ProcessingError::where('ai_job_id', $retryOf->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);
            }

            $this->audit->log('ai.ocr_completed', $document, $patient->id, $patient->family_id, null, [
                'job' => $job->ulid,
                'extraction' => $extraction->ulid,
                'provider' => $providerName,
                'document_type' => $finalType,
                'strategy' => $classification['strategy'],
                'selected_pages' => $selection['selected_numbers'],
                'cached' => false,
            ], null, $actor);

            return [
                'job' => $job->refresh(),
                'extraction' => $extraction->refresh(),
                'cached' => false,
                'duplicate_document_id' => $duplicate?->ulid,
            ];
        } catch (Throwable $e) {
            $this->failJob($job, $e, $actor, $patient, $document, $stage, $cost);

            throw ValidationException::withMessages(['ai' => [$e->getMessage()]]);
        }
    }

    public function retry(User $actor, AiJob $job): array
    {
        if ($job->status !== 'failed') {
            throw ValidationException::withMessages(['job' => [__('api.messages.ai_retry_only_failed')]]);
        }

        $maxAttempts = (int) config('ai.limits.max_attempts', 3);
        if ((int) $job->attempt >= $maxAttempts) {
            throw ValidationException::withMessages(['job' => [__('api.messages.ai_limit_max_attempts', ['limit' => $maxAttempts])]]);
        }

        if (! $job->document_id) {
            throw ValidationException::withMessages(['job' => [__('api.messages.ai_retry_document_required')]]);
        }

        $document = MedicalDocument::findOrFail($job->document_id);
        $patient = Patient::findOrFail($document->patient_id);

        return $this->process($actor, $patient, $document, null, null, $job);
    }

    protected function resolveSource(User $actor, ?Patient $patient, ?MedicalDocument $document, ?UploadedFile $file, ?string $filename): array
    {
        if ($document) {
            $patient = Patient::findOrFail($document->patient_id);
        } elseif ($patient && $file) {
            // Persist direct AI uploads in private storage so the original is the source of truth.
            $category = DocumentCategory::where('slug', 'other-medical-documents')->first() ?? DocumentCategory::first();
            if (! $category) {
                $category = DocumentCategory::create([
                    'name' => 'Other Medical Documents',
                    'name_ms' => 'Dokumen Perubatan Lain',
                    'slug' => 'other-medical-documents',
                    'sort_order' => 99,
                ]);
            }

            $document = $this->documents->create($patient, $actor, [
                'title' => Str::limit($filename ?: $file->getClientOriginalName() ?: 'Uploaded document', 200, ''),
                'document_category_id' => $category->ulid,
                'document_date' => now()->toDateString(),
                'description' => 'Uploaded for AI document processing',
                'version_notes' => 'Original document uploaded for AI processing',
            ], $file);
            $patient = Patient::findOrFail($document->patient_id);
        } else {
            throw ValidationException::withMessages(['file' => [__('api.messages.validation_failed')]]);
        }

        $version = $document->currentVersion ?? $document->versions()->first();
        if (! $version) {
            throw ValidationException::withMessages(['document_id' => [__('api.messages.not_found')]]);
        }

        $disk = Storage::disk($version->storage_disk);
        if (! $disk->exists($version->storage_path)) {
            throw ValidationException::withMessages(['document_id' => [__('api.messages.not_found')]]);
        }

        $document->loadMissing('category');

        return [
            'patient' => $patient,
            'document' => $document,
            'version' => $version,
            'version_id' => $version->id,
            'absolute_path' => $disk->path($version->storage_path),
            'mime' => $version->mime_type,
            'filename' => $filename ?: $version->original_filename,
            'checksum' => $version->checksum_sha256,
            'category_slug' => (string) ($document->category?->slug ?? ''),
        ];
    }

    protected function cacheKey(int $patientId, string $checksum): string
    {
        $extractionSimple = config('ai.tasks.extraction_simple.provider') ?: config('ai.default_provider', 'template');
        $extractionComplex = config('ai.tasks.extraction_complex.provider') ?: config('ai.default_provider', 'template');
        $parts = [
            'v' => DocumentSchemas::SCHEMA_VERSION,
            'prompt' => (string) config('ai.prompt_version', '1'),
            'patient' => $patientId,
            'checksum' => $checksum,
            'default_provider' => (string) config('ai.default_provider', 'template'),
            'classification_provider' => (string) (config('ai.tasks.classification.provider') ?: config('ai.default_provider', 'template')),
            'simple_provider' => (string) $extractionSimple,
            'complex_provider' => (string) $extractionComplex,
            'ocr_driver' => (string) config('ai.ocr.driver', 'null'),
        ];

        return hash('sha256', json_encode($parts));
    }

    protected function findDuplicateDocument(int $patientId, string $checksum, ?int $versionId): ?MedicalDocument
    {
        $query = DocumentVersion::query()
            ->join('medical_documents', 'medical_documents.id', '=', 'document_versions.medical_document_id')
            ->where('medical_documents.patient_id', $patientId)
            ->whereNull('medical_documents.deleted_at')
            ->where('document_versions.checksum_sha256', $checksum)
            ->select('medical_documents.id', 'medical_documents.ulid', 'medical_documents.title');

        if ($versionId) {
            $query->where('document_versions.id', '!=', $versionId);
        }

        $row = $query->orderBy('document_versions.id')->first();

        if (! $row) {
            return null;
        }

        $doc = new MedicalDocument;
        $doc->forceFill(['id' => $row->id, 'ulid' => $row->ulid, 'title' => $row->title]);

        return $doc;
    }

    protected function findCachedExtraction(int $patientId, string $cacheKey, ?int $versionId): ?AiExtraction
    {
        $days = max(1, (int) config('ai.limits.cache_ttl_days', 30));

        $query = AiExtraction::query()
            ->where('patient_id', $patientId)
            ->where('cache_key', $cacheKey)
            ->whereIn('status', ['pending_verification', 'verified'])
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('id');

        if ($versionId) {
            $same = (clone $query)->where('document_version_id', $versionId)->first();
            if ($same) {
                return $same;
            }
        }

        return $query->first();
    }

    protected function returnCached(
        User $actor,
        Patient $patient,
        ?MedicalDocument $document,
        array $source,
        string $cacheKey,
        AiExtraction $cached,
        ?MedicalDocument $duplicate,
        ?AiJob $retryOf,
    ): array {
        $sameTarget = (int) $cached->document_version_id === (int) $source['version_id']
            && (int) $cached->document_id === (int) $document?->id;

        $job = AiJob::create([
            'user_id' => $actor->id,
            'patient_id' => $patient->id,
            'type' => 'ocr',
            'status' => 'completed',
            'provider' => $cached->provider,
            'model' => $cached->model,
            'document_id' => $document?->id,
            'document_version_id' => $source['version_id'],
            'parent_job_id' => $retryOf?->id,
            'attempt' => $retryOf ? ((int) $retryOf->attempt + 1) : 1,
            'document_type' => $cached->document_type,
            'classification_confidence' => $cached->confidence['overall'] ?? null,
            'strategy' => $cached->strategy,
            'page_count' => OcrResult::where('document_version_id', $source['version_id'])->count(),
            'processed_pages' => ['cached' => true],
            'cache_key' => $cacheKey,
            'cached' => true,
            'estimated_cost' => 0,
            'actual_cost' => 0,
            'currency' => 'USD',
            'started_at' => now(),
            'completed_at' => now(),
            'input_payload' => array_filter([
                'document_id' => $document?->ulid,
                'filename' => $source['filename'],
                'checksum' => $source['checksum'],
                'retry_of' => $retryOf?->ulid,
                'duplicate_of_document_id' => $duplicate?->ulid,
            ], fn ($v) => $v !== null),
        ]);

        if ($sameTarget) {
            $extraction = $cached->refresh();
            $job->forceFill(['output_payload' => ['extraction_id' => $extraction->ulid, 'cached' => true, 'duplicate_of_document_id' => $duplicate?->ulid]])->save();
        } else {
            $data = $cached->extracted_data ?? [];
            if ($duplicate) {
                $data['duplicate_of_document_id'] = $duplicate->ulid;
            }

            $extraction = AiExtraction::create([
                'ai_job_id' => $job->id,
                'patient_id' => $patient->id,
                'document_id' => $document?->id,
                'document_version_id' => $source['version_id'],
                'document_type' => $cached->document_type,
                'strategy' => $cached->strategy,
                'schema_version' => $cached->schema_version,
                'extracted_data' => $data,
                'confidence' => $cached->confidence,
                'missing_fields' => $cached->missing_fields,
                'ambiguous_fields' => $cached->ambiguous_fields,
                'page_references' => $cached->page_references,
                'provider' => $cached->provider,
                'model' => $cached->model,
                'cache_key' => $cacheKey,
                'cached' => true,
                'status' => 'pending_verification',
            ]);

            $job->forceFill(['output_payload' => ['extraction_id' => $extraction->ulid, 'cached' => true, 'duplicate_of_document_id' => $duplicate?->ulid]])->save();
        }

        $this->usage->record($job, $actor, $patient, $document, [
            'provider' => $cached->provider ?: 'cache',
            'model' => $cached->model ?: 'cache',
            'operation' => 'cache_hit',
            'cached' => true,
            'metadata' => ['cached_extraction_id' => $cached->ulid, 'source_version_id' => $cached->document_version_id],
        ]);

        $this->audit->log('ai.extraction_cache_hit', $document, $patient->id, $patient->family_id, null, [
            'job' => $job->ulid,
            'extraction' => $extraction->ulid,
            'cached_extraction' => $cached->ulid,
            'duplicate_of_document_id' => $duplicate?->ulid,
        ], null, $actor);

        return [
            'job' => $job->refresh(),
            'extraction' => $extraction->refresh(),
            'cached' => true,
            'duplicate_document_id' => $duplicate?->ulid,
        ];
    }

    protected function runOcrPages(
        User $actor,
        Patient $patient,
        ?MedicalDocument $document,
        array $source,
        AiJob $job,
        array $pages,
        array $ocrPageNumbers,
        array &$cost,
    ): array {
        $ocrUsed = [];
        $mimeIsPdf = str_contains((string) $source['mime'], 'pdf');
        $mimeIsImage = str_starts_with((string) $source['mime'], 'image/');

        foreach ($ocrPageNumbers as $pageNumber) {
            $index = $pageNumber - 1;
            $initialChars = (int) ($pages[$index]['char_count'] ?? 0);
            $existing = null;
            if ($source['version_id']) {
                $existing = OcrResult::query()
                    ->where('document_version_id', $source['version_id'])
                    ->where('page_number', $pageNumber)
                    ->whereIn('method', ['ocr', 'hybrid'])
                    ->whereNotNull('text')
                    ->where('text', '!=', '')
                    ->first();
            }

            if ($existing) {
                $text = (string) $existing->text;
                $confidence = $existing->confidence;
                $providerName = $existing->provider;
                $method = $existing->method;
                $usage = ['image_count' => 1];
                $cachedPage = true;
            } else {
                $ocrPath = $source['absolute_path'];
                $ocrMime = $source['mime'];
                $tempPath = null;

                if ($this->ocr instanceof NullOcrProvider) {
                    throw new DocumentProcessingException(
                        __('api.messages.ocr_not_configured'),
                        'ocr_not_configured',
                        'ocr',
                        false,
                    );
                }

                if ($mimeIsPdf) {
                    $rendered = $this->renderer->render($source['absolute_path'], $pageNumber);
                    if ($rendered) {
                        $ocrPath = $rendered;
                        $ocrMime = 'image/png';
                        $tempPath = $rendered;
                    } elseif ($this->ocr instanceof FakeOcrProvider) {
                        // Test provider accepts the PDF with an explicit page number.
                        $ocrPath = $source['absolute_path'];
                        $ocrMime = $source['mime'];
                    } else {
                        throw new DocumentProcessingException(
                            __('api.messages.ai_ocr_renderer_unavailable'),
                            'ocr_renderer_unavailable',
                            'ocr',
                            true,
                        );
                    }
                } elseif (! $mimeIsImage) {
                    throw new DocumentProcessingException(
                        __('api.messages.invalid_file_type'),
                        'unsupported_mime',
                        'ocr',
                        false,
                    );
                }

                try {
                    $result = $this->ocr->extract($ocrPath, $ocrMime, $source['filename'], [
                        'page' => $pageNumber,
                        'source' => 'document',
                        'mime_type' => $source['mime'],
                    ]);
                } catch (DocumentProcessingException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    throw new DocumentProcessingException($e->getMessage() ?: __('api.messages.ocr_not_configured'), 'ocr_failed', 'ocr', true);
                } finally {
                    if ($tempPath && is_file($tempPath)) {
                        @unlink($tempPath);
                    }
                }

                $text = trim((string) ($result['text'] ?? ''));
                $confidence = isset($result['confidence']) ? max(0.0, min(1.0, (float) $result['confidence'])) : null;
                $providerName = $this->ocr->name();
                $method = $initialChars > 0 ? 'hybrid' : 'ocr';
                $usage = is_array($result['usage'] ?? null) ? $result['usage'] : [];
                $cachedPage = false;

                $this->usage->record($job, $actor, $patient, $document, [
                    'provider' => $providerName,
                    'model' => (string) (config('ai.ocr.model') ?: 'ocr'),
                    'operation' => 'ocr',
                    'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                    'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
                    'image_count' => (int) ($usage['image_count'] ?? 1),
                    'page_count' => 1,
                    'metadata' => ['page' => $pageNumber, 'cached' => false],
                ]);

                $log = AiUsageLog::where('ai_job_id', $job->id)->latest('id')->first();
                if ($log) {
                    $cost['estimated'] += (float) $log->estimated_cost;
                    $cost['actual'] += (float) $log->actual_cost;
                }
            }

            if ($cachedPage) {
                $this->usage->record($job, $actor, $patient, $document, [
                    'provider' => $providerName ?: $this->ocr->name(),
                    'model' => (string) (config('ai.ocr.model') ?: 'ocr'),
                    'operation' => 'ocr_cache_hit',
                    'cached' => true,
                    'page_count' => 1,
                    'metadata' => ['page' => $pageNumber],
                ]);
            }

            $pages[$index]['text'] = $text;
            $pages[$index]['char_count'] = mb_strlen(trim(preg_replace('/\s+/u', ' ', $text)));
            $pages[$index]['method'] = $method;
            $pages[$index]['confidence'] = $confidence;
            $pages[$index]['provider'] = $providerName;
            $ocrUsed[] = $pageNumber;
        }

        foreach ($pages as &$page) {
            if (empty($page['needs_ocr'])) {
                $page['method'] = 'embedded_text';
                $page['provider'] = 'local_pdf';
                $page['confidence'] = 1.0;
            }
        }
        unset($page);

        return ['pages' => $pages, 'ocr_pages' => $ocrUsed];
    }

    protected function storeOcrResults(AiJob $job, Patient $patient, ?MedicalDocument $document, array $source, array $pages): void
    {
        foreach ($pages as $page) {
            if (! $source['version_id']) {
                continue;
            }

            OcrResult::updateOrCreate(
                [
                    'document_version_id' => $source['version_id'],
                    'page_number' => (int) $page['page'],
                ],
                [
                    'ai_job_id' => $job->id,
                    'patient_id' => $patient->id,
                    'medical_document_id' => $document?->id,
                    'method' => (string) ($page['method'] ?? 'embedded_text'),
                    'text' => (string) ($page['text'] ?? ''),
                    'char_count' => (int) ($page['char_count'] ?? 0),
                    'confidence' => $page['confidence'] ?? null,
                    'provider' => $page['provider'] ?? $source['mime'],
                    'metadata' => [
                        'needs_ocr' => (bool) ($page['needs_ocr'] ?? false),
                        'page' => (int) $page['page'],
                    ],
                ]
            );
        }
    }

    protected function classify(
        User $actor,
        Patient $patient,
        ?MedicalDocument $document,
        AiJob $job,
        $classifier,
        string $text,
        string $filename,
        string $categorySlug,
        array &$cost,
    ): array {
        $prompt = $this->prompts->classification();
        $input = ['filename' => $filename, 'category' => $categorySlug, 'text' => $text];
        $schema = $this->schemas->classification();
        $taskConfig = (array) config('ai.tasks.classification', []);

        $inputChars = mb_strlen($prompt) + mb_strlen(json_encode($input, JSON_UNESCAPED_UNICODE) ?: '');
        $preEstimate = $this->usage->estimateFromChars(
            $classifier->name(),
            $classifier->model(),
            $inputChars,
            (int) ($taskConfig['max_tokens'] ?? 300),
            0
        );
        $this->assertBudget($document, $preEstimate['total_tokens'], $preEstimate['estimated_cost'], 'classify');

        $result = $classifier->complete('classification', $prompt, $input, $schema, [
            'temperature' => (float) ($taskConfig['temperature'] ?? 0.0),
            'max_tokens' => (int) ($taskConfig['max_tokens'] ?? 300),
        ]);

        $data = $result['structured'];
        if (empty($data) && trim((string) ($result['content'] ?? '')) !== '') {
            $data = $this->parser->decode($result['content']);
        }

        $this->recordStructuredUsage($actor, $patient, $document, $job, 'classification', $classifier->name(), $classifier->model(), $result, $preEstimate, mb_strlen($text), 0, $cost);

        $type = is_array($data) ? ($data['document_type'] ?? null) : null;
        $confidence = is_array($data) && isset($data['confidence']) && is_numeric($data['confidence'])
            ? max(0.0, min(1.0, (float) $data['confidence']))
            : ($data ? 0.6 : 0.3);

        if (! in_array($type, DocumentSchemas::DOCUMENT_TYPES, true)) {
            $type = 'other';
        }

        $configType = (array) config("ai.document_types.{$type}", []);
        $strategy = ($configType['strategy'] ?? 'complex') === 'simple' ? 'simple' : 'complex';

        return [
            'document_type' => $type,
            'confidence' => round($confidence, 4),
            'strategy' => $strategy,
            'reason' => is_array($data) ? ($data['reason'] ?? null) : null,
        ];
    }

    protected function selectRelevantPages(array $pages, string $documentType): array
    {
        $withText = array_values(array_filter($pages, fn ($p) => trim((string) ($p['text'] ?? '')) !== ''));
        if (empty($withText)) {
            return ['selected' => [], 'selected_numbers' => [], 'skipped_numbers' => []];
        }

        $maxAiPages = max(1, (int) config('ai.limits.max_ai_pages', 12));

        $keywords = match ($documentType) {
            'prescription' => ['prescription', 'preskripsi', ' rx', 'take', 'tablet', 'capsule', 'medication', 'ubat', 'dosage', 'refill', 'drug', 'medicine'],
            'lab_report' => ['laboratory', 'lab', 'makmal', 'haemoglobin', 'hemoglobin', 'hba1c', 'cholesterol', 'creatinine', 'blood test', 'result', 'reference', 'specimen', 'parameter', 'mg/dl', 'mmol/l', 'u/l', 'g/dl', '%'],
            'discharge_summary' => ['discharge', 'admission', 'admitted', 'ward', 'hospital', 'diagnosis', 'summary', 'medication', 'follow-up', 'procedure', 'discaj'],
            'consultation_note' => ['consultation', 'clinic', 'diagnosis', 'symptom', 'treatment', 'plan', 'follow-up', 'review', 'examination', 'history', 'impression'],
            default => ['patient', 'diagnosis', 'medication', 'result', 'hospital', 'doctor', 'treatment', 'allergy', 'history', 'appointment', 'vital', 'lab', 'prescription'],
        };

        $scored = [];
        foreach ($withText as $page) {
            $text = Str::lower((string) $page['text']);
            $score = 0;
            foreach ($keywords as $keyword) {
                if (str_contains($text, $keyword)) {
                    $score += 2;
                }
            }
            if ((int) $page['page'] === 1) {
                $score += 3;
            }
            $scored[] = ['page' => $page, 'score' => $score];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score'] ?: (int) $a['page']['page'] <=> (int) $b['page']['page']);

        $relevant = array_values(array_filter($scored, fn ($s) => $s['score'] > 0));
        if (empty($relevant)) {
            $relevant = $scored;
        }

        $selectedScored = array_slice($relevant, 0, $maxAiPages);
        usort($selectedScored, fn ($a, $b) => (int) $a['page']['page'] <=> (int) $b['page']['page']);

        $selected = array_map(fn ($s) => $s['page'], $selectedScored);
        $selectedNumbers = array_values(array_map(fn ($p) => (int) $p['page'], $selected));
        $allNumbers = array_values(array_map(fn ($p) => (int) $p['page'], $withText));
        $skippedNumbers = array_values(array_diff($allNumbers, $selectedNumbers));

        return ['selected' => $selected, 'selected_numbers' => $selectedNumbers, 'skipped_numbers' => $skippedNumbers];
    }

    protected function pagesText(array $pages, int $maxPages, int $maxChars): string
    {
        $out = '';
        $maxPerPage = max(500, (int) config('ai.limits.max_chars_per_page', 12000));
        $count = 0;

        foreach ($pages as $page) {
            $text = trim((string) ($page['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            if ($count >= $maxPages) {
                break;
            }
            $chunk = '[Page ' . (int) $page['page'] . "]\n" . Str::limit($text, $maxPerPage, '');
            if (mb_strlen($out) + mb_strlen($chunk) + 2 > $maxChars) {
                $remaining = $maxChars - mb_strlen($out) - 2;
                if ($remaining > 50) {
                    $out .= "\n\n" . Str::limit($chunk, $remaining, '');
                }
                break;
            }
            $out .= ($out === '' ? '' : "\n\n") . $chunk;
            $count++;
        }

        return trim($out);
    }

    protected function recordStructuredUsage(
        User $actor,
        Patient $patient,
        ?MedicalDocument $document,
        AiJob $job,
        string $operation,
        string $provider,
        string $model,
        array $result,
        array $preEstimate,
        int $inputChars,
        int $pageCount,
        array &$cost,
    ): void {
        $usage = is_array($result['usage'] ?? null) ? $result['usage'] : [];
        $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
        $completionTokens = (int) ($usage['completion_tokens'] ?? 0);
        if ($promptTokens === 0) {
            $promptTokens = (int) $preEstimate['prompt_tokens'];
        }
        if ($completionTokens === 0) {
            $completionTokens = $this->parser->estimatedTokens((string) ($result['content'] ?? ''));
        }
        $totalTokens = max((int) ($usage['total_tokens'] ?? 0), $promptTokens + $completionTokens);

        $log = $this->usage->record($job, $actor, $patient, $document, [
            'provider' => $provider,
            'model' => $model,
            'operation' => $operation,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'image_count' => (int) ($usage['image_count'] ?? 0),
            'page_count' => $pageCount,
            'input_chars' => $inputChars,
            'estimated_cost' => (float) $preEstimate['estimated_cost'],
            'actual_cost' => $this->usage->cost($provider, $model, $promptTokens, $completionTokens, (int) ($usage['image_count'] ?? 0)),
        ]);

        $cost['estimated'] += (float) $log->estimated_cost;
        $cost['actual'] += (float) $log->actual_cost;

        $this->assertBudget($document, 0, 0.0, $operation);
    }

    protected function assertBudget(?MedicalDocument $document, int $estimatedTokens, float $estimatedCost, string $stage): void
    {
        $maxTokens = (int) config('ai.limits.max_tokens_per_document', 30000);
        $maxCost = (float) config('ai.limits.max_cost_per_document_usd', 1.00);

        $used = $this->usage->documentUsage($document?->id);

        if ($maxTokens > 0 && ($used['total_tokens'] + max(0, $estimatedTokens)) > $maxTokens) {
            throw new DocumentProcessingException(
                __('api.messages.ai_limit_tokens', ['limit' => $maxTokens]),
                'token_limit_exceeded',
                $stage,
                false,
            );
        }

        if ($maxCost > 0 && ($used['actual_cost'] + max(0, $estimatedCost)) > $maxCost) {
            throw new DocumentProcessingException(
                __('api.messages.ai_limit_cost', ['limit' => $maxCost]),
                'cost_limit_exceeded',
                $stage,
                false,
            );
        }
    }

    protected function failJob(
        AiJob $job,
        Throwable $e,
        User $actor,
        Patient $patient,
        ?MedicalDocument $document,
        string $stage,
        array $cost,
    ): void {
        $errorCode = $e instanceof DocumentProcessingException ? $e->errorCode : 'processing_error';
        $errorStage = $e instanceof DocumentProcessingException ? $e->stage : $stage;
        $retryable = $e instanceof DocumentProcessingException ? $e->retryable : true;
        $message = Str::limit($e->getMessage() ?: __('api.messages.ai_failed'), 1000, '');

        ProcessingError::create([
            'ai_job_id' => $job->id,
            'patient_id' => $patient->id,
            'medical_document_id' => $document?->id,
            'stage' => $errorStage,
            'error_code' => $errorCode,
            'message' => $message,
            'attempt' => (int) $job->attempt,
            'retryable' => $retryable,
        ]);

        $job->forceFill([
            'status' => 'failed',
            'error_message' => $message,
            'error_code' => $errorCode,
            'retryable' => $retryable,
            'estimated_cost' => round($cost['estimated'] ?? 0, 8),
            'actual_cost' => round($cost['actual'] ?? 0, 8),
            'currency' => 'USD',
            'completed_at' => now(),
        ])->save();

        $this->audit->log('ai.ocr_failed', $document, $patient->id, $patient->family_id, null, [
            'job' => $job->ulid,
            'stage' => $errorStage,
            'error_code' => $errorCode,
            'retryable' => $retryable,
        ], $message, $actor);
    }

    protected function normalizeDate(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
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
}
