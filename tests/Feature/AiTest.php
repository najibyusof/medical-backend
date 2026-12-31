<?php

use App\Models\AiJob;
use App\Models\AiSourceReference;
use App\Models\DocumentCategory;
use App\Models\LabReport;
use App\Models\LabResult;
use App\Models\MedicalHistory;
use App\Models\PatientMedication;
use App\Services\AI\Contracts\OcrProvider;
use App\Services\AI\OcrProviderFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function sampleExtraction(array $overrides = []): array
{
    return array_merge([
        'document_type' => 'lab_report',
        'patient_name' => 'Ahmad bin Ali',
        'document_date' => '2026-02-10',
        'hospital' => 'Sample Laboratory',
        'medications' => [[
            'medication_name' => 'Metformin',
            'current_dosage' => '500',
            'unit' => 'mg',
            'frequency' => 'Twice daily',
            'route' => 'Oral',
        ]],
        'lab_results' => [[
            'parameter_name' => 'HbA1c',
            'parameter_code' => 'HBA1C',
            'result_value' => '7.2',
            'unit' => '%',
            'reference_range_text' => '4.0 - 6.0',
            'reference_low' => 4.0,
            'reference_high' => 6.0,
        ]],
        'medical_notes' => 'Follow up in 3 months.',
    ], $overrides);
}

function fakeOcrPipelineConfig(array $extractionOverrides = []): array
{
    $extraction = sampleExtraction($extractionOverrides);
    $patientName = $extraction['patient_name'] ?? 'Unknown patient';

    return [
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_simple.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.fake_ocr_response' => "Patient: {$patientName}\nLaboratory report dated 2026-02-10\nHbA1c 7.2 %",
        'ai.fake_classification' => ['document_type' => 'lab_report', 'confidence' => 0.9, 'reason' => 'Test'],
        'ai.fake_extraction' => $extraction,
    ];
}

it('runs OCR and keeps the extraction unverified until human confirmation', function () {
    Storage::fake('local');
    config(fakeOcrPipelineConfig());
    $ctx = createFamilyWithPatient('Ahmad bin Ali');

    // Upload the source document first.
    $doc = $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Lab report',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => UploadedFile::fake()->createWithContent('lab.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    $result = $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');

    expect($result['requires_verification'])->toBeTrue();
    expect($result['job']['status'])->toBe('completed');
    expect($result['extraction']['status'])->toBe('pending_verification');
    expect($result['extraction']['extracted_data']['lab_results'][0]['parameter_name'])->toBe('HbA1c');
    expect($result['extraction']['extracted_data']['patient_name_matches'])->toBeTrue();

    // Nothing is saved into medical records yet.
    expect(LabReport::count())->toBe(0);
    expect(PatientMedication::count())->toBe(0);

    // User confirms selected fields.
    $verified = $this->postJson('/api/v1/ai/extractions/'.$result['extraction']['id'].'/verify', [
        'document_type' => 'lab_report',
        'document_date' => '2026-02-10',
        'hospital' => 'Sample Laboratory',
        'lab_results' => $result['extraction']['extracted_data']['lab_results'],
        'medications' => $result['extraction']['extracted_data']['medications'],
        'medical_notes' => $result['extraction']['extracted_data']['medical_notes'],
    ], bearer($ctx['token']))->assertOk()->json('data');

    expect($verified['status'])->toBe('verified');
    expect($verified['applied_records']['lab_report'])->not->toBeEmpty();
    expect($verified['applied_records']['medications'])->toHaveCount(1);

    // Records created are unverified and family/document sourced.
    $report = LabReport::with('results')->first();
    expect($report->verification_status)->toBe('unverified');
    expect($report->results[0]->flag)->toBe('high');
    expect($report->results[0]->verification_status)->toBe('unverified');
    expect(PatientMedication::first()->prescription_source)->toBe('document');
    expect(MedicalHistory::first()->source)->toBe('document');

    // Applying twice is rejected.
    $this->postJson('/api/v1/ai/extractions/'.$result['extraction']['id'].'/verify', [], bearer($ctx['token']))
        ->assertStatus(422);
});

it('requires explicit confirmation when the document patient name differs', function () {
    Storage::fake('local');
    config(fakeOcrPipelineConfig(['patient_name' => 'Someone Completely Different']));
    $ctx = createFamilyWithPatient('Ahmad bin Ali');

    $doc = $this->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
        'title' => 'Lab report',
        'document_category_id' => DocumentCategory::first()->ulid,
        'file' => UploadedFile::fake()->createWithContent('lab.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    $extraction = $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))->assertCreated()->json('data.extraction');

    expect($extraction['extracted_data']['requires_patient_confirmation'])->toBeTrue();

    $this->postJson('/api/v1/ai/extractions/'.$extraction['id'].'/verify', [
        'lab_results' => $extraction['extracted_data']['lab_results'],
    ], bearer($ctx['token']))->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_patient_match']]);

    expect(LabResult::count())->toBe(0);
});

it('rejects an extraction without saving records', function () {
    Storage::fake('local');
    config(fakeOcrPipelineConfig());
    $ctx = createFamilyWithPatient('Ahmad bin Ali');

    $result = $this->post('/api/v1/ai/ocr', [
        'patient_id' => $ctx['patient']['id'],
        'file' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    $this->postJson('/api/v1/ai/extractions/'.$result['extraction']['id'].'/reject', ['reason' => 'Wrong patient'], bearer($ctx['token']))
        ->assertOk()->assertJsonPath('data.status', 'rejected');

    expect(LabReport::count())->toBe(0);
});

it('fails clearly when OCR is not configured', function () {
    config(['ai.ocr.driver' => 'null']);
    $ctx = createFamilyWithPatient();

    // Rebind providers after config change.
    $this->app->forgetInstance(OcrProvider::class);
    $this->app->singleton(OcrProvider::class, fn ($app) => OcrProviderFactory::make($app['config']));

    $this->post('/api/v1/ai/ocr', [
        'patient_id' => $ctx['patient']['id'],
        'file' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n%%EOF\n"),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.ai.0', __('api.messages.ocr_not_configured'));
});

it('generates an AI health summary from verified records with sources', function () {
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $pid = $ctx['patient']['id'];
    $token = $ctx['token'];

    $this->postJson('/api/v1/patients/'.$pid.'/conditions', [
        'condition_name' => 'Type 2 Diabetes', 'status' => 'chronic',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/medications', [
        'medication_name' => 'Metformin', 'current_dosage' => '500', 'unit' => 'mg', 'frequency' => 'Twice daily', 'start_date' => '2025-01-01',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/lab-reports', [
        'laboratory_name' => 'Lab A', 'report_date' => '2026-01-10',
        'results' => [['parameter_name' => 'HbA1c', 'result_value' => '7.4', 'unit' => '%', 'reference_low' => 4.0, 'reference_high' => 5.6]],
    ], bearer($token))->assertCreated();

    $summary = $this->postJson('/api/v1/ai/summaries', [
        'patient_id' => $pid,
    ], bearer($token))->assertCreated()->json('data');

    expect($summary['ai_generated'])->toBeTrue();
    expect($summary['provider'])->toBe('template');
    expect($summary['status'])->toBe('draft');
    expect($summary['content'])->toContain('Type 2 Diabetes');
    expect($summary['content'])->toContain('Metformin');
    expect($summary['content'])->toContain('HbA1c');
    expect($summary['content'])->toContain('not a diagnosis');
    expect($summary['source_references'])->not->toBeEmpty();
    expect(collect($summary['source_references'])->pluck('type')->all())->toContain('condition', 'patient_medication', 'lab_result');

    // Saved AI job records provider/model/time.
    $job = AiJob::where('type', 'summary')->first();
    expect($job->provider)->toBe('template');
    expect($job->status)->toBe('completed');
    expect($job->completed_at)->not->toBeNull();

    // Never alters medications.
    expect(PatientMedication::first()->current_dosage)->toBe('500');

    $this->getJson('/api/v1/ai/summaries?patient_id='.$pid, bearer($token))->assertOk()->assertJsonCount(1, 'data');

    $this->postJson('/api/v1/ai/summaries/'.$summary['id'].'/accept', [], bearer($token))
        ->assertOk()->assertJsonPath('data.status', 'accepted');
    $this->postJson('/api/v1/ai/summaries/'.$summary['id'].'/reject', [], bearer($token))
        ->assertOk()->assertJsonPath('data.status', 'rejected');

    expect(AiSourceReference::where('ai_entity_type', 'summary')->count())->toBeGreaterThan(0);
});

it('compares laboratory results through AI without diagnosing or converting units', function () {
    $ctx = createFamilyWithPatient();
    $pid = $ctx['patient']['id'];
    $token = $ctx['token'];

    foreach ([['2025-10-01', '8.2', '%'], ['2026-01-05', '7.4', '%']] as [$date, $value, $unit]) {
        $this->postJson('/api/v1/patients/'.$pid.'/lab-reports', [
            'laboratory_name' => 'Lab A', 'report_date' => $date,
            'results' => [['parameter_name' => 'HbA1c', 'parameter_code' => 'HBA1C', 'result_value' => $value, 'unit' => $unit, 'reference_low' => 4, 'reference_high' => 5.6]],
        ], bearer($token))->assertCreated();
    }

    $comparison = $this->postJson('/api/v1/ai/comparisons', [
        'patient_id' => $pid,
        'parameters' => ['HBA1C'],
    ], bearer($token))->assertCreated()->json('data');

    expect($comparison['ai_generated'])->toBeTrue();
    expect($comparison['result']['comparison']['series'][0]['trend']['direction'])->toBe('decreased');
    expect($comparison['result']['analysis']['observations'])->not->toBeEmpty();
    expect($comparison['result']['analysis_text'])->toContain('not a diagnosis');
    expect($comparison['result']['disclaimer'])->not->toBeEmpty();

    $this->getJson('/api/v1/ai/comparisons/'.$comparison['id'], bearer($token))->assertOk();
});

it('generates suggested doctor questions with a clear notice', function () {
    $ctx = createFamilyWithPatient();
    $pid = $ctx['patient']['id'];
    $token = $ctx['token'];

    $this->postJson('/api/v1/patients/'.$pid.'/conditions', ['condition_name' => 'Hypertension', 'status' => 'active'], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/medications', [
        'medication_name' => 'Amlodipine', 'current_dosage' => '5', 'unit' => 'mg', 'start_date' => '2025-01-01',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/lab-reports', [
        'laboratory_name' => 'Lab A', 'report_date' => '2026-01-10',
        'results' => [['parameter_name' => 'Potassium', 'parameter_code' => 'K', 'result_value' => '3.1', 'unit' => 'mmol/L', 'reference_low' => 3.5, 'reference_high' => 5.1]],
    ], bearer($token))->assertCreated();

    $set = $this->postJson('/api/v1/ai/doctor-questions', ['patient_id' => $pid], bearer($token))
        ->assertCreated()->json('data');

    expect($set['ai_generated'])->toBeTrue();
    expect($set['notice'])->toContain('suggested questions');
    $questions = collect($set['questions'])->pluck('question')->implode(' ');
    expect($questions)->toContain('Hypertension');
    expect($questions)->toContain('Amlodipine');
    expect($questions)->toContain('Potassium');
    expect(strtolower($questions))->not->toContain('increase your dose');
    expect(strtolower($questions))->not->toContain('prescribe');

    $this->getJson('/api/v1/ai/question-sets?patient_id='.$pid, bearer($token))->assertOk()->assertJsonCount(1, 'data');
});

it('restricts AI write actions to editors', function () {
    $ctx = createFamilyWithPatient();
    $viewer = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $viewer['user']['id'], 'viewer');

    $this->postJson('/api/v1/ai/summaries', ['patient_id' => $ctx['patient']['id']], bearer($viewer['token']))
        ->assertStatus(403);
    $this->postJson('/api/v1/ai/doctor-questions', ['patient_id' => $ctx['patient']['id']], bearer($viewer['token']))
        ->assertStatus(403);

    // Viewer may use read-only comparison.
    $this->postJson('/api/v1/ai/comparisons', ['patient_id' => $ctx['patient']['id'], 'parameters' => []], bearer($viewer['token']))
        ->assertCreated();
});
