<?php

namespace App\Services;

use App\Models\DocumentCategory;
use App\Models\Hospital;
use App\Models\MedicalDocument;
use App\Models\DocumentVersion;
use App\Models\Patient;
use App\Models\User;
use App\Models\Concerns\PublicId;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentService
{
    public function __construct(
        protected AuditService $audit,
        protected TimelineService $timeline,
    ) {}

    public function create(Patient $patient, User $actor, array $data, UploadedFile $file): MedicalDocument
    {
        $this->validateFile($file);

        return DB::transaction(function () use ($patient, $actor, $data, $file) {
            $doc = new MedicalDocument;
            $doc->fill($this->prepareMetadata($patient, $data));
            $doc->patient_id = $patient->id;
            $doc->created_by = $actor->id;
            $doc->updated_by = $actor->id;
            $doc->save();

            $version = $this->writeVersion($doc, $patient, $file, $actor, $data['version_notes'] ?? null);
            $doc->current_version_id = $version->id;
            $doc->save();

            $this->audit->log('medical_document.created', $doc, $patient->id, $patient->family_id, null, [
                'title' => $doc->title,
                'version' => $version->version_number,
                'filename' => $version->original_filename,
                'checksum' => $version->checksum_sha256,
            ], null, $actor);

            $this->timeline->sync($doc);

            return $doc->load(['category', 'currentVersion', 'versions']);
        });
    }

    public function update(MedicalDocument $doc, User $actor, array $data): MedicalDocument
    {
        return DB::transaction(function () use ($doc, $actor, $data) {
            $patient = Patient::findOrFail($doc->patient_id);
            $old = $doc->only(['title', 'description', 'document_category_id', 'document_date', 'hospital_id', 'tags']);
            $doc->fill($this->prepareMetadata($patient, $data));
            $doc->updated_by = $actor->id;
            $doc->save();

            $this->audit->log('medical_document.updated', $doc, $patient->id, $patient->family_id, $old, $doc->only(['title', 'description', 'document_category_id', 'document_date', 'hospital_id', 'tags']), null, $actor);
            $this->timeline->sync($doc);

            return $doc->refresh();
        });
    }

    public function addVersion(MedicalDocument $doc, User $actor, UploadedFile $file, ?string $notes = null): DocumentVersion
    {
        $this->validateFile($file);

        return DB::transaction(function () use ($doc, $actor, $file, $notes) {
            $patient = Patient::findOrFail($doc->patient_id);
            $version = $this->writeVersion($doc, $patient, $file, $actor, $notes);
            $doc->current_version_id = $version->id;
            $doc->updated_by = $actor->id;
            $doc->save();

            $this->audit->log('medical_document.version_added', $doc, $patient->id, $patient->family_id,
                ['current_version' => $doc->versions()->skip(1)->value('version_number')],
                ['version' => $version->version_number, 'filename' => $version->original_filename], null, $actor);

            return $version;
        });
    }

    public function delete(MedicalDocument $doc, User $actor): void
    {
        DB::transaction(function () use ($doc, $actor) {
            $old = $doc->only(['title', 'document_date']);
            $doc->delete();
            $this->audit->log('medical_document.deleted', $doc, $doc->patient_id, null, $old, null, 'Soft deleted; files retained for retention policy', $actor);
            $this->timeline->remove($doc);
        });
    }

    public function stream(MedicalDocument $doc, ?int $versionNumber, bool $inline, User $actor, string $auditAction = 'document.viewed'): StreamedResponse
    {
        $version = $versionNumber
            ? $doc->versions()->where('version_number', $versionNumber)->first()
            : ($doc->currentVersion ?? $doc->versions()->first());

        if (! $version) {
            abort(404, __('api.messages.not_found'));
        }

        $disk = Storage::disk($version->storage_disk);

        if (! $disk->exists($version->storage_path)) {
            abort(404, __('api.messages.not_found'));
        }

        $patientId = $doc->patient_id;
        $patient = Patient::find($patientId);

        $this->audit->log($auditAction, $doc, $patientId, $patient?->family_id, null, [
            'version' => $version->version_number,
            'inline' => $inline,
        ], null, $actor);

        $disposition = ($inline ? 'inline' : 'attachment').'; filename="'.addslashes($version->original_filename).'"';

        return response()->stream(function () use ($disk, $version) {
            $stream = $disk->readStream($version->storage_path);
            if ($stream) {
                fpassthru($stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, 200, [
            'Content-Type' => $version->mime_type,
            'Content-Length' => (string) $version->size_bytes,
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function validateFile(UploadedFile $file): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $allowed = config('documents.allowed_extensions', ['pdf', 'jpg', 'jpeg', 'png']);

        if (! in_array($ext, $allowed, true)) {
            throw ValidationException::withMessages(['file' => [__('api.messages.invalid_file_type')]]);
        }

        $mime = $file->getMimeType();

        if (! in_array($mime, config('documents.allowed_mimes', []), true)) {
            throw ValidationException::withMessages(['file' => [__('api.messages.invalid_file_type')]]);
        }

        if (! $this->hasValidSignature($file, $ext)) {
            throw ValidationException::withMessages(['file' => [__('api.messages.invalid_file_type')]]);
        }

        if ($file->getSize() > config('documents.max_size_kb', 20480) * 1024) {
            throw ValidationException::withMessages(['file' => [__('validation.max.file', ['attribute' => 'file', 'max' => config('documents.max_size_kb', 20480)])]]);
        }
    }

    /**
     * Check the file magic bytes so a renamed file cannot bypass MIME checks.
     */
    protected function hasValidSignature(UploadedFile $file, string $ext): bool
    {
        $handle = @fopen($file->getRealPath(), 'rb');

        if (! $handle) {
            return false;
        }

        $head = (string) fread($handle, 8);
        fclose($handle);

        return match ($ext) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            default => false,
        };
    }

    protected function prepareMetadata(Patient $patient, array $data): array
    {
        unset($data['file'], $data['version_notes'], $data['id'], $data['patient_id']);

        if (! empty($data['document_category_id'])) {
            $data['document_category_id'] = PublicId::toId(DocumentCategory::class, $data['document_category_id'], 'document_category_id');
        }

        if (! empty($data['hospital_id'])) {
            $hospitalId = PublicId::toId(Hospital::class, $data['hospital_id'], 'hospital_id');
            $hospital = Hospital::find($hospitalId);
            if ($hospital && $hospital->family_id !== null && (int) $hospital->family_id !== (int) $patient->family_id) {
                throw ValidationException::withMessages(['hospital_id' => [__('api.messages.invalid_reference')]]);
            }
            $data['hospital_id'] = $hospitalId;
        }

        if (isset($data['tags']) && is_string($data['tags'])) {
            $data['tags'] = array_values(array_filter(array_map('trim', explode(',', $data['tags']))));
        }

        return $data;
    }

    protected function writeVersion(MedicalDocument $doc, Patient $patient, UploadedFile $file, User $actor, ?string $notes): DocumentVersion
    {
        $number = ((int) $doc->versions()->max('version_number')) + 1;
        $ext = strtolower($file->getClientOriginalExtension()) ?: 'bin';
        $diskName = config('documents.disk', 'local');
        $path = sprintf('documents/%s/%s/%s/v%d.%s', $patient->family->ulid ?? $patient->family_id, $patient->ulid, $doc->ulid, $number, $ext);

        $stream = fopen($file->getRealPath(), 'rb');
        Storage::disk($diskName)->put($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        return DocumentVersion::create([
            'medical_document_id' => $doc->id,
            'version_number' => $number,
            'original_filename' => Str::limit($file->getClientOriginalName(), 200, ''),
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'storage_disk' => $diskName,
            'storage_path' => $path,
            'checksum_sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $actor->id,
            'notes' => $notes,
        ]);
    }
}
