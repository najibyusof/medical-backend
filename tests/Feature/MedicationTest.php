<?php

use App\Models\AuditLog;
use App\Models\MedicationDosage;
use App\Models\MedicationHistory;
use App\Models\PatientMedication;

it('creates a medication with an initial dosage version and history', function () {
    $ctx = createFamilyWithPatient();

    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Insulin Glargine',
        'generic_name' => 'Insulin Glargine',
        'brand_name' => 'Lantus',
        'strength' => '100 U/mL',
        'current_dosage' => '30',
        'unit' => 'units',
        'route' => 'Subcutaneous',
        'frequency' => 'Once daily at night',
        'before_after_food' => 'none',
        'start_date' => '2025-10-01',
        'prescriber_name' => 'Dr. Tan',
        'prescription_source' => 'hospital',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($med['current_dosage'])->toBe('30');
    expect($med['current_dosage']['status'] ?? $med['status'])->not->toBeNull();

    $history = $this->getJson('/api/v1/medications/'.$med['id'].'/history', bearer($ctx['token']))
        ->assertOk()->json('data');

    expect($history['versions'])->toHaveCount(1);
    expect($history['versions'][0]['dosage'])->toBe('30');
    expect($history['versions'][0]['is_current'])->toBeTrue();
    expect($history['changes'])->toHaveCount(1);
    expect($history['changes'][0]['change_type'])->toBe('created');
});

it('records dosage changes without overwriting previous dosages', function () {
    $ctx = createFamilyWithPatient();
    $token = $ctx['token'];

    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Insulin',
        'current_dosage' => '30',
        'unit' => 'units',
        'frequency' => 'Once daily',
        'start_date' => '2025-10-01',
    ], bearer($token))->assertCreated()->json('data');

    $changed = $this->postJson('/api/v1/medications/'.$med['id'].'/changes', [
        'dosage' => '24',
        'unit' => 'units',
        'effective_date' => '2025-11-12',
        'reason' => 'Doctor reduced dose after hypoglycaemia',
        'prescriber_name' => 'Dr. Tan',
    ], bearer($token))->assertOk()->json('data');

    expect($changed['current_dosage'])->toBe('24');
    expect($changed['unit'])->toBe('units');

    $history = $this->getJson('/api/v1/medications/'.$med['id'].'/history', bearer($token))
        ->assertOk()->json('data');

    // Two versions preserved: Oct 1 (30 units) and Nov 12 (24 units).
    expect($history['versions'])->toHaveCount(2);

    $versions = collect($history['versions'])->keyBy(fn ($v) => substr((string) $v['effective_date'], 0, 10));
    expect($versions['2025-10-01']['dosage'])->toBe('30');
    expect($versions['2025-10-01']['is_current'])->toBeFalse();
    expect($versions['2025-10-01']['end_date'])->toStartWith('2025-11-12');
    expect($versions['2025-11-12']['dosage'])->toBe('24');
    expect($versions['2025-11-12']['is_current'])->toBeTrue();

    $changes = collect($history['changes'])->where('change_type', 'dosage_change')->values();
    expect($changes)->toHaveCount(1);
    expect($changes[0]['previous_values']['dosage'])->toBe('30');
    expect($changes[0]['new_values']['dosage'])->toBe('24');
    expect($changes[0]['reason'])->toBe('Doctor reduced dose after hypoglycaemia');

    expect(AuditLog::where('action', 'patient_medication.dosage_changed')->exists())->toBeTrue();
});

it('rejects a change with an effective date before the current version', function () {
    $ctx = createFamilyWithPatient();
    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Metformin',
        'current_dosage' => '500',
        'unit' => 'mg',
        'start_date' => '2025-10-01',
    ], bearer($ctx['token']))->json('data');

    $this->postJson('/api/v1/medications/'.$med['id'].'/changes', [
        'dosage' => '1000',
        'unit' => 'mg',
        'effective_date' => '2025-09-01',
    ], bearer($ctx['token']))->assertStatus(422);
});

it('discontinues a medication and keeps history', function () {
    $ctx = createFamilyWithPatient();
    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Amlodipine',
        'current_dosage' => '5',
        'unit' => 'mg',
        'start_date' => '2025-01-01',
    ], bearer($ctx['token']))->json('data');

    $result = $this->postJson('/api/v1/medications/'.$med['id'].'/discontinue', [
        'effective_date' => '2025-12-01',
        'reason' => 'Switched to another medication',
    ], bearer($ctx['token']))->assertOk()->json('data');

    expect($result['status'])->toBe('discontinued');
    expect($result['end_date'])->toStartWith('2025-12-01');

    $medication = PatientMedication::where('ulid', $med['id'])->first();
    expect(MedicationDosage::where('patient_medication_id', $medication->id)->where('is_current', true)->count())->toBe(0);
    expect(MedicationHistory::where('patient_medication_id', $medication->id)->where('change_type', 'discontinued')->exists())->toBeTrue();
});

it('supports direct edits that change dosage without losing history', function () {
    $ctx = createFamilyWithPatient();
    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Losartan',
        'current_dosage' => '50',
        'unit' => 'mg',
        'start_date' => now()->subMonths(2)->toDateString(),
    ], bearer($ctx['token']))->json('data');

    $this->putJson('/api/v1/medications/'.$med['id'], [
        'current_dosage' => '100',
        'notes' => 'Dose increased',
    ], bearer($ctx['token']))->assertOk()->assertJsonPath('data.current_dosage', '100');

    $history = $this->getJson('/api/v1/medications/'.$med['id'].'/history', bearer($ctx['token']))->json('data');
    expect($history['versions'])->toHaveCount(2);
    expect(collect($history['changes'])->pluck('change_type')->all())->toContain('dosage_change');
});

it('manages schedules, administrations and adverse reactions', function () {
    $ctx = createFamilyWithPatient();
    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Atorvastatin',
        'current_dosage' => '20',
        'unit' => 'mg',
        'start_date' => now()->toDateString(),
    ], bearer($ctx['token']))->json('data');

    $schedule = $this->postJson('/api/v1/medications/'.$med['id'].'/schedules', ['time_of_day' => '21:00'], bearer($ctx['token']))
        ->assertCreated()->json('data');
    $this->getJson('/api/v1/medications/'.$med['id'].'/schedules', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
    $this->deleteJson('/api/v1/medication-schedules/'.$schedule['id'], [], bearer($ctx['token']))->assertOk();

    $this->postJson('/api/v1/medications/'.$med['id'].'/administrations', [
        'administered_at' => now()->toIso8601String(),
        'status' => 'given',
        'dose_given' => '20 mg',
    ], bearer($ctx['token']))->assertCreated();

    $this->getJson('/api/v1/medications/'.$med['id'].'/administrations', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');

    $reaction = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/adverse-reactions', [
        'patient_medication_id' => $med['id'],
        'medication_name' => 'Atorvastatin',
        'reaction' => 'Muscle pain',
        'severity' => 'moderate',
        'onset_date' => now()->toDateString(),
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($reaction['verification_status'])->toBe('unverified');
});

it('requires editor permission for medication changes', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'viewer');

    $med = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Aspirin',
        'current_dosage' => '100',
        'unit' => 'mg',
        'start_date' => now()->toDateString(),
    ], bearer($ctx['token']))->json('data');

    $this->getJson('/api/v1/medications/'.$med['id'], bearer($member['token']))->assertOk();
    $this->getJson('/api/v1/medications/'.$med['id'].'/history', bearer($member['token']))->assertOk();
    $this->postJson('/api/v1/medications/'.$med['id'].'/changes', [
        'dosage' => '200', 'unit' => 'mg', 'effective_date' => now()->toDateString(),
    ], bearer($member['token']))->assertStatus(403);
    $this->postJson('/api/v1/medications/'.$med['id'].'/discontinue', [], bearer($member['token']))->assertStatus(403);
});
