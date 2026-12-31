<?php

use App\Models\ClinicalReferenceRange;
use App\Models\User;

it('records vital signs and flags values against configurable references', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'].'/vital-signs';

    $vital = $this->postJson($base, [
        'measured_at' => '2026-03-01T08:00:00Z',
        'systolic' => 152,
        'diastolic' => 78,
        'heart_rate' => 72,
        'blood_glucose' => 5.4,
        'blood_glucose_context' => 'fasting',
        'weight_kg' => 70,
        'height_cm' => 170,
        'temperature_c' => 36.6,
        'spo2' => 98,
        'source' => 'manual',
        'notes' => 'Home measurement',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($vital['bmi'])->toBe(24.2);
    $flags = collect($vital['abnormal_flags']);
    expect($flags->pluck('metric')->all())->toBe(['systolic']);
    expect($flags->first()['status'])->toBe('high');
    expect($flags->first()['note'])->toContain('not a diagnosis');

    // Normal readings produce no flags.
    $normal = $this->postJson($base, [
        'systolic' => 118, 'diastolic' => 76, 'heart_rate' => 68, 'spo2' => 99,
    ], bearer($ctx['token']))->assertCreated()->json('data');
    expect($normal['abnormal_flags'])->toBe([]);

    // Low flag.
    $low = $this->postJson($base, [
        'spo2' => 90,
    ], bearer($ctx['token']))->assertCreated()->json('data');
    expect($low['abnormal_flags'][0]['metric'])->toBe('spo2');
    expect($low['abnormal_flags'][0]['status'])->toBe('low');
});

it('requires at least one measurement value', function () {
    $ctx = createFamilyWithPatient();

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/vital-signs', [
        'notes' => 'Empty entry',
    ], bearer($ctx['token']))->assertStatus(422);
});

it('returns trends per metric with date filtering', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'].'/vital-signs';

    foreach ([
        ['2026-01-01T08:00:00Z', 72.5],
        ['2026-02-01T08:00:00Z', 71.2],
        ['2026-03-01T08:00:00Z', 70.0],
    ] as [$date, $weight]) {
        $this->postJson($base, ['measured_at' => $date, 'weight_kg' => $weight], bearer($ctx['token']))->assertCreated();
    }

    $trends = $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/vital-signs/trends?metrics[]=weight_kg&date_from=2026-02-01', bearer($ctx['token']))
        ->assertOk()->json('data.metrics');

    expect($trends['weight_kg'])->toHaveCount(2);
    expect($trends['weight_kg'][0]['value'])->toBe(71.2);

    // Validation rejects out-of-range values.
    $this->postJson($base, ['spo2' => 150], bearer($ctx['token']))->assertStatus(422);
    $this->postJson($base, ['systolic' => 'abc'], bearer($ctx['token']))->assertStatus(422);
});

it('allows only platform admins to change clinical reference ranges', function () {
    $ctx = createFamilyWithPatient();
    $range = ClinicalReferenceRange::where('metric', 'systolic')->whereNull('context')->first();

    $ranges = $this->getJson('/api/v1/clinical-reference-ranges', bearer($ctx['token']))->assertOk()->json('data');
    expect(count($ranges))->toBeGreaterThanOrEqual(7);

    $this->putJson('/api/v1/clinical-reference-ranges/'.$range->id, ['max_value' => 129], bearer($ctx['token']))
        ->assertStatus(403);

    [$admin, $adminToken] = registerUser('Admin');
    User::where('email', $admin['email'])->first()->assignRole('platform_admin');

    $updated = $this->putJson('/api/v1/clinical-reference-ranges/'.$range->id, ['max_value' => 129], bearer($adminToken))
        ->assertOk()->json('data');
    expect((float) $updated['max_value'])->toBe(129.0);

    // New reference is applied to new measurements (135 is above the new maximum of 129).
    $vital = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/vital-signs', [
        'systolic' => 135,
    ], bearer($ctx['token']))->assertCreated()->json('data');
    expect($vital['abnormal_flags'][0]['status'])->toBe('high');
});

it('manages additional health measurements', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'].'/measurements';

    $measurement = $this->postJson($base, [
        'type' => 'waist_circumference',
        'value' => 92.5,
        'unit' => 'cm',
        'measured_at' => now()->toIso8601String(),
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $this->getJson($base.'?type=waist_circumference', bearer($ctx['token']))->assertOk()->assertJsonCount(1, 'data');
    $this->deleteJson('/api/v1/measurements/'.$measurement['id'], [], bearer($ctx['token']))->assertOk();
});
