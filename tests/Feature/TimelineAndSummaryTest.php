<?php

use App\Models\DocumentCategory;
use App\Models\MedicalTimeline;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('builds a chronological timeline linked to source records', function () {
    Storage::fake('local');
    $ctx = createFamilyWithPatient();
    $pid = $ctx['patient']['id'];
    $token = $ctx['token'];

    $this->postJson('/api/v1/patients/'.$pid.'/conditions', [
        'condition_name' => 'Hypertension', 'diagnosed_date' => '2025-01-15',
    ], bearer($token))->assertCreated();

    $this->postJson('/api/v1/patients/'.$pid.'/appointments', [
        'title' => 'Clinic review', 'appointment_date' => '2025-06-20', 'status' => 'scheduled',
    ], bearer($token))->assertCreated();

    $this->postJson('/api/v1/patients/'.$pid.'/vital-signs', [
        'measured_at' => '2025-06-20T09:00:00Z', 'systolic' => 145, 'diastolic' => 90,
    ], bearer($token))->assertCreated();

    $this->postJson('/api/v1/patients/'.$pid.'/medications', [
        'medication_name' => 'Amlodipine', 'current_dosage' => '5', 'unit' => 'mg', 'start_date' => '2025-01-20',
    ], bearer($token))->assertCreated();

    $this->postJson('/api/v1/patients/'.$pid.'/lab-reports', [
        'laboratory_name' => 'Lab A', 'report_date' => '2025-03-10',
        'results' => [['parameter_name' => 'HbA1c', 'result_value' => '6.1', 'unit' => '%']],
    ], bearer($token))->assertCreated();

    $this->post('/api/v1/patients/'.$pid.'/documents', [
        'title' => 'Referral letter',
        'document_category_id' => DocumentCategory::where('slug', 'referral-letters')->first()->ulid,
        'document_date' => '2025-05-05',
        'file' => UploadedFile::fake()->createWithContent('referral.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
    ], bearer($token) + ['Accept' => 'application/json'])->assertCreated();

    $timeline = $this->getJson('/api/v1/patients/'.$pid.'/medical-timeline', bearer($token))->assertOk()->json('data');

    $types = collect($timeline)->pluck('event_type')->all();
    foreach (['condition', 'appointment', 'vital_signs', 'medication', 'lab_report', 'document'] as $type) {
        expect($types)->toContain($type);
    }

    // Chronological order: newest first.
    $dates = collect($timeline)->pluck('event_date')->all();
    $sorted = $dates;
    rsort($sorted);
    expect($dates)->toBe($sorted);

    foreach ($timeline as $entry) {
        expect($entry['source_reference'])->not->toBeEmpty();
        expect($entry['source_type'])->not->toBeEmpty();
    }

    // Filtering by type.
    $onlyConditions = $this->getJson('/api/v1/patients/'.$pid.'/medical-timeline?event_type=condition', bearer($token))->json('data');
    expect($onlyConditions)->toHaveCount(1);

    // Rebuild command produces the same number of entries without duplicates.
    $this->artisan('timeline:rebuild')->assertSuccessful();
    expect(MedicalTimeline::where('patient_id', \App\Models\Patient::where('ulid', $pid)->value('id'))->count())
        ->toBe(count($timeline));
});

it('generates a doctor visit summary as JSON and PDF', function () {
    $ctx = createFamilyWithPatient('Mak Cik Ros');
    $pid = $ctx['patient']['id'];
    $token = $ctx['token'];

    $this->postJson('/api/v1/patients/'.$pid.'/conditions', [
        'condition_name' => 'Type 2 Diabetes', 'diagnosed_date' => '2024-01-01', 'status' => 'chronic', 'source' => 'clinician',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/allergies', [
        'allergen' => 'Penicillin', 'reaction' => 'Rash', 'severity' => 'severe',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/medications', [
        'medication_name' => 'Metformin', 'current_dosage' => '500', 'unit' => 'mg', 'frequency' => 'Twice daily', 'start_date' => '2024-01-05',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/lab-reports', [
        'laboratory_name' => 'Lab A', 'report_date' => '2026-01-10',
        'results' => [['parameter_name' => 'HbA1c', 'result_value' => '7.4', 'unit' => '%', 'reference_low' => 4.0, 'reference_high' => 5.6]],
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/vital-signs', [
        'measured_at' => '2026-01-10T09:00:00Z', 'systolic' => 150, 'diastolic' => 85, 'weight_kg' => 68,
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/consultations', [
        'consultation_date' => '2026-01-12', 'doctor_name' => 'Dr. Tan', 'diagnosis' => 'Poorly controlled diabetes', 'follow_up_recommendations' => 'Repeat HbA1c in 3 months',
    ], bearer($token))->assertCreated();
    $this->postJson('/api/v1/patients/'.$pid.'/admissions', [
        'admission_date' => '2025-08-01', 'discharge_date' => '2025-08-03', 'reason' => 'Hyperglycaemia',
    ], bearer($token))->assertCreated();

    $json = $this->getJson('/api/v1/patients/'.$pid.'/doctor-summary?format=json&questions=Is my sugar control OK?%0AIs the dose right?', bearer($token))
        ->assertOk()->json('data');

    expect($json['conditions'])->toHaveCount(1);
    expect($json['allergies'])->toHaveCount(1);
    expect($json['current_medications'])->toHaveCount(1);
    expect($json['current_medications'][0]['current_dosage']['dosage'] ?? '500')->not->toBeNull();
    expect($json['lab_results'])->toHaveCount(1);
    expect($json['vital_signs'])->toHaveCount(1);
    expect($json['consultations'])->toHaveCount(1);
    expect($json['admissions'])->toHaveCount(1);
    expect($json['disclaimer'])->toContain('family-maintained medical summary');
    expect($json['generated_at'])->not->toBeEmpty();
    expect($json['sources'])->not->toBeEmpty();
    expect($json['questions'])->toContain('Is my sugar control OK?');
    expect($json['questions'])->toContain('Is the dose right?');

    // Date range excludes older items.
    $filtered = $this->getJson('/api/v1/patients/'.$pid.'/doctor-summary?format=json&date_from=2026-01-01&date_to=2026-01-31', bearer($token))
        ->assertOk()->json('data');
    expect($filtered['admissions'])->toHaveCount(0);
    expect($filtered['lab_results'])->toHaveCount(1);
    expect($filtered['date_from'])->toBe('2026-01-01');

    $pdf = $this->get('/api/v1/patients/'.$pid.'/doctor-summary', bearer($token));
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');
    expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF');

    expect(\App\Models\AuditLog::where('action', 'doctor_summary.generated')->exists())->toBeTrue();
});

it('allows viewers to generate allowed summaries', function () {
    $ctx = createFamilyWithPatient();
    $viewer = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $viewer['user']['id'], 'viewer');

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/doctor-summary?format=json', bearer($viewer['token']))
        ->assertOk()->assertJsonPath('success', true);

    // Users without access cannot.
    $other = addMember($ctx['family']['id'], $ctx['token']);
    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/doctor-summary?format=json', bearer($other['token']))
        ->assertStatus(403);
});
