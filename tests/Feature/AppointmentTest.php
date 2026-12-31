<?php

use App\Models\Appointment;
use App\Models\AuditLog;

it('manages appointments with procedures, status and follow-up', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $appointment = $this->postJson($base.'/appointments', [
        'title' => 'Endocrinology review',
        'appointment_type' => 'specialist',
        'appointment_date' => now()->addWeek()->toDateString(),
        'start_time' => '09:30',
        'end_time' => '10:00',
        'department' => 'Endocrinology',
        'doctor_name' => 'Dr. Lim',
        'purpose' => 'Review diabetes control',
        'preparation_instructions' => 'Fast for 8 hours before blood test',
        'required_documents' => ['Referral letter', 'Previous lab results'],
        'status' => 'scheduled',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($appointment['required_documents'])->toBe(['Referral letter', 'Previous lab results']);

    $this->putJson('/api/v1/appointments/'.$appointment['id'], [
        'status' => 'confirmed',
        'consultation_notes' => null,
        'follow_up_instructions' => 'Bring medication list',
    ], bearer($ctx['token']))->assertOk()->assertJsonPath('data.status', 'confirmed');

    $procedure = $this->postJson('/api/v1/appointments/'.$appointment['id'].'/procedures', [
        'procedure_name' => 'Blood pressure check',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $this->getJson('/api/v1/appointments/'.$appointment['id'], bearer($ctx['token']))
        ->assertOk()->assertJsonCount(1, 'data.procedures');

    $this->deleteJson('/api/v1/appointment-procedures/'.$procedure['id'], [], bearer($ctx['token']))->assertOk();

    $this->getJson($base.'/appointments?upcoming=1&status=confirmed', bearer($ctx['token']))
        ->assertOk()->assertJsonCount(1, 'data');

    $this->deleteJson('/api/v1/appointments/'.$appointment['id'], [], bearer($ctx['token']))->assertOk();
    expect(Appointment::withTrashed()->where('ulid', $appointment['id'])->exists())->toBeTrue();
});

it('validates appointment times and dates', function () {
    $ctx = createFamilyWithPatient();

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/appointments', [
        'title' => 'Bad time',
        'appointment_date' => 'not-a-date',
        'start_time' => '10:00',
        'end_time' => '09:00',
    ], bearer($ctx['token']))->assertStatus(422);

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/appointments', [
        'title' => 'Bad type',
        'appointment_type' => 'teleport',
        'appointment_date' => now()->toDateString(),
    ], bearer($ctx['token']))->assertStatus(422);
});

it('manages treatment plans, treatment records and reference data', function () {
    $ctx = createFamilyWithPatient();
    $base = '/api/v1/patients/'.$ctx['patient']['id'];

    $hospital = $this->postJson('/api/v1/hospitals', [
        'family_id' => $ctx['family']['id'],
        'name' => 'Hospital Kuala Lumpur',
        'type' => 'hospital',
        'city' => 'Kuala Lumpur',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $doctor = $this->postJson('/api/v1/doctors', [
        'family_id' => $ctx['family']['id'],
        'name' => 'Dr. Faridah',
        'specialization' => 'Endocrinology',
        'hospital_id' => $hospital['id'],
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $plan = $this->postJson($base.'/treatment-plans', [
        'title' => 'Diabetes management plan',
        'start_date' => now()->toDateString(),
        'status' => 'active',
        'goals' => 'HbA1c below 7%',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $record = $this->postJson($base.'/treatment-records', [
        'treatment_plan_id' => $plan['id'],
        'treatment_name' => 'Dietitian consultation',
        'treatment_date' => now()->toDateString(),
        'hospital_id' => $hospital['id'],
        'outcome' => 'Good progress',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    expect($record['hospital_id'])->toBe($hospital['id']);
    expect($record['treatment_plan_id'])->toBe($plan['id']);

    $this->getJson($base.'/treatment-records?treatment_plan_id='.$plan['id'], bearer($ctx['token']))
        ->assertOk()->assertJsonCount(1, 'data');

    $this->deleteJson('/api/v1/treatment-records/'.$record['id'], [], bearer($ctx['token']))->assertOk();
    $this->deleteJson('/api/v1/treatment-plans/'.$plan['id'], [], bearer($ctx['token']))->assertOk();

    $this->putJson('/api/v1/doctors/'.$doctor['id'], ['department' => 'Internal Medicine'], bearer($ctx['token']))->assertOk();
    expect(AuditLog::where('action', 'doctor.updated')->exists())->toBeTrue();
});

it('isolates reference data between families', function () {
    $a = createFamilyWithPatient();
    $b = createFamilyWithPatient();

    $hospital = $this->postJson('/api/v1/hospitals', [
        'family_id' => $a['family']['id'],
        'name' => 'Family A Hospital',
    ], bearer($a['token']))->assertCreated()->json('data');

    $listB = $this->getJson('/api/v1/hospitals', bearer($b['token']))->assertOk()->json('data');
    expect(collect($listB)->pluck('id')->all())->not->toContain($hospital['id']);

    $this->putJson('/api/v1/hospitals/'.$hospital['id'], ['name' => 'Hijacked'], bearer($b['token']))->assertStatus(403);

    // Family B cannot attach Family A's hospital to its appointment.
    $this->postJson('/api/v1/patients/'.$b['patient']['id'].'/appointments', [
        'title' => 'Review',
        'appointment_date' => now()->toDateString(),
        'hospital_id' => $hospital['id'],
    ], bearer($b['token']))->assertStatus(422);

    // Family B cannot create reference data for Family A.
    $this->postJson('/api/v1/hospitals', [
        'family_id' => $a['family']['id'],
        'name' => 'Injected',
    ], bearer($b['token']))->assertStatus(403);
});
