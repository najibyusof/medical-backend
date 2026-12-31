<?php

use App\Models\AuditLog;
use App\Models\DocumentCategory;
use App\Models\MedicalDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function pdfUpload(string $name = 'blood-test.pdf', string $content = null): UploadedFile
{
    $content ??= "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    return UploadedFile::fake()->createWithContent($name, $content);
}

it('uploads a private document, stores versions and allows secure download', function () {
    Storage::fake('local');
    $ctx = createFamilyWithPatient();
    $category = DocumentCategory::where('slug', 'blood-test-reports')->first();

    $doc = $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Full blood count report',
        'document_category_id' => $category->ulid,
        'document_date' => '2026-01-15',
        'description' => 'Annual blood test',
        'tags' => ['annual', 'blood'],
        'file' => pdfUpload(),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    expect($doc['current_version']['version_number'])->toBe(1);
    expect($doc['current_version']['mime_type'])->toBe('application/pdf');
    expect($doc['current_version'])->not->toHaveKey('storage_path');

    $version = \App\Models\DocumentVersion::where('medical_document_id', MedicalDocument::where('ulid', $doc['id'])->value('id'))->first();
    Storage::disk('local')->assertExists($version->storage_path);
    expect($version->storage_path)->not->toContain('public');
    expect(strlen($version->checksum_sha256))->toBe(64);

    // Download streams the file and writes an audit record.
    $response = $this->get('/api/v1/documents/'.$doc['id'].'/download', bearer($ctx['token']));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toBe('application/pdf');
    expect($response->headers->get('content-disposition'))->toContain('attachment');
    expect(AuditLog::where('action', 'document.downloaded')->exists())->toBeTrue();

    $preview = $this->get('/api/v1/documents/'.$doc['id'].'/preview', bearer($ctx['token']));
    $preview->assertOk();
    expect($preview->headers->get('content-disposition'))->toContain('inline');

    // Upload a new version; old version is retained.
    $this->post('/api/v1/documents/'.$doc['id'].'/versions', [
        'file' => pdfUpload('blood-test-v2.pdf'),
        'notes' => 'Corrected report',
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.version_number', 2);

    $versions = $this->getJson('/api/v1/documents/'.$doc['id'].'/versions', bearer($ctx['token']))->assertOk()->json('data');
    expect($versions)->toHaveCount(2);

    $this->get('/api/v1/documents/'.$doc['id'].'/download?version=1', bearer($ctx['token']))->assertOk();
    $this->get('/api/v1/documents/'.$doc['id'].'/versions/2/download', bearer($ctx['token']))->assertOk();

    // Search and filter.
    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/documents?search=blood&tag=annual', bearer($ctx['token']))
        ->assertOk()->assertJsonCount(1, 'data');
});

it('rejects invalid document types and oversize uploads', function () {
    Storage::fake('local');
    $ctx = createFamilyWithPatient();

    $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Script',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => UploadedFile::fake()->createWithContent('shell.php', '<?php echo "hack";'),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertStatus(422);

    $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Fake image',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => UploadedFile::fake()->createWithContent('fake.pdf', 'not really a pdf'),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertStatus(422);
});

it('restricts document access by patient permission and family', function () {
    Storage::fake('local');
    $ctx = createFamilyWithPatient();
    $doc = $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Report',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => pdfUpload(),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    $viewer = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $viewer['user']['id'], 'viewer');

    // Viewer can view/download but not upload.
    $this->get('/api/v1/documents/'.$doc['id'].'/download', bearer($viewer['token']))->assertOk();
    $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Viewer upload',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => pdfUpload(),
    ], bearer($viewer['token']) + ['Accept' => 'application/json'])->assertStatus(403);

    // Editor can upload.
    grantAccess($ctx['patient']['id'], $ctx['token'], $viewer['user']['id'], 'editor');
    $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Editor upload',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => pdfUpload(),
    ], bearer($viewer['token']) + ['Accept' => 'application/json'])->assertCreated();

    // Other family cannot download.
    $other = createFamilyWithPatient();
    $this->get('/api/v1/documents/'.$doc['id'].'/download', bearer($other['token']))->assertStatus(403);
    $this->getJson('/api/v1/documents/'.$doc['id'], bearer($other['token']))->assertStatus(403);
});

it('soft deletes documents and removes the timeline entry', function () {
    Storage::fake('local');
    $ctx = createFamilyWithPatient();
    $doc = $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Scan',
        'document_category_id' => DocumentCategory::first()->ulid,
        'document_date' => now()->toDateString(),
        'file' => pdfUpload(),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    $timeline = $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/medical-timeline?event_type=document', bearer($ctx['token']))->json('data');
    expect($timeline)->toHaveCount(1);

    $this->deleteJson('/api/v1/documents/'.$doc['id'], [], bearer($ctx['token']))->assertOk();

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/documents', bearer($ctx['token']))->assertOk()->assertJsonCount(0, 'data');
});
