<?php

use App\Models\LabReport;
use App\Models\LabResult;
use App\Models\LabTestCatalog;
use App\Models\RecordCorrection;

it('creates lab reports with multiple results, catalog defaults and flags', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'].'/lab-reports';
    $hba1c = LabTestCatalog::where('code', 'HBA1C')->first();
    $creat = LabTestCatalog::where('code', 'CREAT')->first();

    $report = $this->postJson($base, [
        'laboratory_name' => 'Pantai Laboratory',
        'report_date' => '2026-02-01',
        'lab_number' => 'LAB-123',
        'ordering_doctor' => 'Dr. Tan',
        'results' => [
            [
                'lab_test_catalog_id' => \App\Models\LabTestCatalog::where('code', 'HBA1C')->first()->ulid,
                'parameter_name' => 'HbA1c',
                'parameter_code' => 'HBA1C',
                'result_value' => '7.8',
                'unit' => '%',
                'reference_low' => 4.0,
                'reference_high' => 5.6,
                'reference_range_text' => '4.0 - 5.6',
            ],
            [
                'parameter_name' => 'Creatinine',
                'parameter_code' => 'CREAT',
                'result_value' => '90',
                'unit' => 'umol/L',
                'reference_low' => 62,
                'reference_high' => 106,
            ],
            [
                'parameter_name' => 'Sodium',
                'parameter_code' => 'NA',
                'result_value' => '138',
                'unit' => 'mmol/L',
            ],
        ],
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($report['results'])->toHaveCount(3);
    $byName = collect($report['results'])->keyBy('parameter_name');
    expect($byName['HbA1c']['flag'])->toBe('high');
    expect($byName['Creatinine']['flag'])->toBe('normal');
    expect($byName['Sodium']['flag'])->toBe('unknown');
    expect($byName['HbA1c']['verification_status'])->toBe('unverified');

    $results = $this->getJson('/api/v1/lab-reports/'.$report['id'].'/results', bearer($ctx['token']))->assertOk()->json('data');
    expect($results)->toHaveCount(3);

    $list = $this->getJson($base, bearer($ctx['token']))->assertOk()->json('data');
    expect($list[0]['results'])->toHaveCount(3);
    expect($list[0]['results'][0]['parameter_name'])->not->toBeEmpty();

    $single = $this->postJson('/api/v1/lab-reports/'.$report['id'].'/results', [
        'parameter_name' => 'Potassium',
        'parameter_code' => 'K',
        'result_value' => '3.1',
        'unit' => 'mmol/L',
        'reference_low' => 3.5,
        'reference_high' => 5.1,
    ], bearer($ctx['token']))->assertCreated()->json('data');
    expect($single['flag'])->toBe('low');
});

it('corrects a lab result and preserves the original values', function () {
    $ctx = createFamilyWithPatient();
    $report = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/lab-reports', [
        'laboratory_name' => 'Lab A',
        'report_date' => '2026-02-01',
        'results' => [[
            'parameter_name' => 'HbA1c',
            'parameter_code' => 'HBA1C',
            'result_value' => '9.9',
            'unit' => '%',
            'reference_low' => 4.0,
            'reference_high' => 5.6,
        ]],
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $resultId = $report['results'][0]['id'];

    $corrected = $this->postJson('/api/v1/lab-results/'.$resultId.'/corrections', [
        'corrected_value' => '6.9',
        'corrected_unit' => '%',
        'reason' => 'Transcription error; original report shows 6.9',
    ], bearer($ctx['token']))->assertOk()->json('data');

    expect($corrected['result']['result_value'])->toBe('6.9');
    expect($corrected['result']['flag'])->toBe('high');
    expect($corrected['result']['verification_status'])->toBe('corrected');
    expect($corrected['correction']['original_values']['result_value'])->toBe('9.9');
    expect($corrected['correction']['corrected_values']['result_value'])->toBe('6.9');
    expect($corrected['correction']['reason'])->toContain('Transcription error');

    $stored = RecordCorrection::where('ulid', $corrected['correction']['id'])->first();
    expect($stored->original_values['result_value'])->toBe('9.9');
    expect($stored->corrected_by)->not->toBeNull();
});

it('compares historical lab results with unit compatibility checks', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'].'/lab-reports';

    foreach ([
        ['2025-10-01', '8.2', '%'],
        ['2026-01-05', '7.4', '%'],
        ['2026-04-10', '6.9', '%'],
    ] as [$date, $value, $unit]) {
        $this->postJson($base, [
            'laboratory_name' => 'Lab A',
            'report_date' => $date,
            'results' => [[
                'parameter_name' => 'HbA1c',
                'parameter_code' => 'HBA1C',
                'result_value' => $value,
                'unit' => $unit,
                'reference_low' => 4.0,
                'reference_high' => 5.6,
            ]],
        ], bearer($ctx['token']))->assertCreated();
    }

    // Same parameter recorded in an incompatible unit by another lab.
    $this->postJson($base, [
        'laboratory_name' => 'Lab B',
        'report_date' => '2026-05-01',
        'results' => [[
            'parameter_name' => 'Haemoglobin',
            'parameter_code' => 'HB',
            'result_value' => '13.5',
            'unit' => 'g/dL',
        ]],
    ], bearer($ctx['token']))->assertCreated();
    $this->postJson($base, [
        'laboratory_name' => 'Lab C',
        'report_date' => '2026-06-01',
        'results' => [[
            'parameter_name' => 'Haemoglobin',
            'parameter_code' => 'HB',
            'result_value' => '135',
            'unit' => 'g/L',
        ]],
    ], bearer($ctx['token']))->assertCreated();

    $comparison = $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/lab-comparison?parameters[]=HBA1C&parameters[]=HB', bearer($ctx['token']))
        ->assertOk()->json('data');

    $series = collect($comparison['series'])->keyBy('parameter_code');

    expect($series['HBA1C']['unit_compatible'])->toBeTrue();
    expect($series['HBA1C']['trend']['direction'])->toBe('decreased');
    expect($series['HBA1C']['trend']['change'])->toBe(-1.3);
    expect($series['HBA1C']['points'])->toHaveCount(3);

    expect($series['HB']['unit_compatible'])->toBeFalse();
    expect($series['HB']['trend'])->toBeNull();
    expect(implode(' ', $series['HB']['notes']))->toContain('different units');
});

it('enforces permissions on lab reports', function () {
    $ctx = createFamilyWithPatient();
    $viewer = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $viewer['user']['id'], 'viewer');

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/lab-reports', [
        'laboratory_name' => 'Lab',
        'report_date' => now()->toDateString(),
    ], bearer($viewer['token']))->assertStatus(403);
    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/lab-reports', bearer($viewer['token']))->assertOk();

    expect(LabReport::count())->toBe(0);
    expect(LabResult::count())->toBe(0);
});

it('lists seeded lab categories and test catalog', function () {
    [$user, $token] = registerUser();

    $categories = $this->getJson('/api/v1/lab-categories', bearer($token))->assertOk()->json('data');
    expect(count($categories))->toBeGreaterThanOrEqual(6);
    $this->getJson('/api/v1/lab-test-catalog?search=HbA1c', bearer($token))
        ->assertOk()->assertJsonPath('data.0.code', 'HBA1C');
});
