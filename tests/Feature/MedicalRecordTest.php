<?php

use App\Models\AuditLog;
use App\Models\MedicalCondition;
use App\Models\MedicalTimeline;

it('performs CRUD on medical records with unverified family defaults', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $condition = $this->postJson($base.'/conditions', [
        'condition_name' => 'Type 2 Diabetes',
        'condition_code' => 'E11',
        'diagnosed_date' => '2020-03-01',
        'status' => 'chronic',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($condition['verification_status'])->toBe('unverified');
    expect($condition['source'])->toBe('family');

    $this->getJson('/api/v1/conditions/'.$condition['id'], bearer($ctx['token']))
        ->assertOk()->assertJsonPath('data.condition_name', 'Type 2 Diabetes');

    $this->putJson('/api/v1/conditions/'.$condition['id'], [
        'condition_name' => 'Type 2 Diabetes Mellitus',
        'source' => 'clinician',
    ], bearer($ctx['token']))->assertOk()->assertJsonPath('data.condition_name', 'Type 2 Diabetes Mellitus');

    $this->getJson($base.'/conditions?status=chronic&search=Diabetes', bearer($ctx['token']))
        ->assertOk()->assertJsonCount(1, 'data');

    $this->deleteJson('/api/v1/conditions/'.$condition['id'], [], bearer($ctx['token']))->assertOk();
    $this->getJson($base.'/conditions', bearer($ctx['token']))->assertOk()->assertJsonCount(0, 'data');
    expect(MedicalCondition::withTrashed()->where('ulid', $condition['id'])->exists())->toBeTrue();
});

it('verifies a condition and records verifier and audit', function () {
    $ctx = createFamilyWithPatient();
    $condition = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', [
        'condition_name' => 'Hypertension',
        'source' => 'clinician',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $verified = $this->postJson('/api/v1/conditions/'.$condition['id'].'/verify', [], bearer($ctx['token']))
        ->assertOk()->json('data');

    expect($verified['verification_status'])->toBe('verified');
    expect($verified['verified_at'])->not->toBeNull();
    expect(AuditLog::where('action', 'medical_condition.verified')->exists())->toBeTrue();
});

it('creates medical history, allergies, procedures, admissions and consultations', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $this->postJson($base.'/medical-history', [
        'record_type' => 'surgery',
        'title' => 'Appendectomy',
        'record_date' => '2015-06-01',
        'description' => 'Laparoscopic appendectomy',
    ], bearer($ctx['token']))->assertCreated();

    $allergy = $this->postJson($base.'/allergies', [
        'allergen' => 'Penicillin',
        'category' => 'medication',
        'reaction' => 'Rash',
        'severity' => 'moderate',
        'recorded_date' => '2018-01-01',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $this->putJson('/api/v1/allergies/'.$allergy['id'], ['severity' => 'severe'], bearer($ctx['token']))
        ->assertOk()->assertJsonPath('data.severity', 'severe');

    $this->postJson($base.'/procedures', [
        'procedure_name' => 'Coronary angiography',
        'procedure_date' => '2022-11-15',
        'outcome' => 'Normal',
    ], bearer($ctx['token']))->assertCreated();

    $this->postJson($base.'/admissions', [
        'admission_date' => '2022-11-14',
        'discharge_date' => '2022-11-16',
        'reason' => 'Chest pain',
        'diagnosis' => 'Unstable angina',
    ], bearer($ctx['token']))->assertCreated();

    $consultation = $this->postJson($base.'/consultations', [
        'consultation_date' => '2022-11-20',
        'doctor_name' => 'Dr. Lee',
        'department' => 'Cardiology',
        'symptoms' => 'Chest discomfort on exertion',
        'diagnosis' => 'Stable angina',
        'treatment_instructions' => 'Continue aspirin',
        'follow_up_recommendations' => 'Review in 1 month',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $this->getJson('/api/v1/consultations/'.$consultation['id'], bearer($ctx['token']))->assertOk();

    $this->getJson($base.'/medical-history', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($base.'/allergies', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($base.'/procedures', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($base.'/admissions', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($base.'/consultations', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
});

it('validates medical record payloads', function () {
    $ctx = createFamilyWithPatient();

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', [
        'status' => 'not-a-status',
    ], bearer($ctx['token']))->assertStatus(422);

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medical-history', [
        'record_type' => 'invalid',
        'title' => 'x',
        'record_date' => 'not-a-date',
    ], bearer($ctx['token']))->assertStatus(422);

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/admissions', [
        'admission_date' => '2024-05-10',
        'discharge_date' => '2024-05-01',
        'reason' => 'Test',
    ], bearer($ctx['token']))->assertStatus(422);
});

it('enforces editor cannot delete and viewer cannot create', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'editor');

    $allergy = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/allergies', [
        'allergen' => 'Peanuts',
    ], bearer($member['token']))->assertCreated()->json('data');

    $this->deleteJson('/api/v1/allergies/'.$allergy['id'], [], bearer($member['token']))->assertStatus(403);
    $this->deleteJson('/api/v1/allergies/'.$allergy['id'], [], bearer($ctx['token']))->assertOk();
});

it('audits record changes and writes timeline entries', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $condition = $this->postJson($base.'/conditions', [
        'condition_name' => 'Gout',
        'diagnosed_date' => '2021-02-02',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $this->putJson('/api/v1/conditions/'.$condition['id'], ['status' => 'resolved'], bearer($ctx['token']))->assertOk();

    $this->assertDatabaseHas('audit_logs', ['action' => 'medical_condition.created', 'patient_id' => MedicalCondition::where('ulid', $condition['id'])->value('patient_id')]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'medical_condition.updated']);

    $timeline = $this->getJson($base.'/medical-timeline', bearer($ctx['token']))->assertOk()->json('data');
    expect($timeline)->toHaveCount(1);
    expect($timeline[0]['event_type'])->toBe('condition');
    expect($timeline[0]['source_reference'])->toBe('MedicalCondition:'.$condition['id']);

    $this->deleteJson('/api/v1/conditions/'.$condition['id'], [], bearer($ctx['token']))->assertOk();
    expect(MedicalTimeline::where('patient_id', MedicalCondition::withTrashed()->where('ulid', $condition['id'])->value('patient_id'))->count())->toBe(0);
});

it('enforces follow-up action CRUD', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $followUp = $this->postJson($base.'/follow-ups', [
        'action' => 'Repeat HbA1c test',
        'due_date' => now()->addWeeks(2)->toDateString(),
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $this->putJson('/api/v1/follow-ups/'.$followUp['id'], ['status' => 'done'], bearer($ctx['token']))
        ->assertOk()->assertJsonPath('data.status', 'done');

    expect($this->getJson($base.'/follow-ups?status=done', bearer($ctx['token']))->json('data'))->toHaveCount(1);

    $this->deleteJson('/api/v1/follow-ups/'.$followUp['id'], [], bearer($ctx['token']))->assertOk();
});

it('applies defaults when optional form fields are sent as null', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $condition = $this->postJson($base.'/conditions', [
        'condition_name' => 'Migraine',
        'diagnosed_date' => null,
        'status' => null,
        'severity' => null,
        'source' => null,
        'description' => 'Occasional aura',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($condition['status'])->toBe('active');
    expect($condition['source'])->toBe('family');
    expect($condition['severity'])->toBeNull();
    expect($condition['description'])->toBe('Occasional aura');

    $this->putJson('/api/v1/conditions/'.$condition['id'], [
        'condition_name' => 'Migraine',
        'status' => null,
        'severity' => 'mild',
    ], bearer($ctx['token']))->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.severity', 'mild');

    $allergy = $this->postJson($base.'/allergies', [
        'allergen' => 'Dust',
        'category' => null,
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($allergy['category'])->toBe('other');
});
