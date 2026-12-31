<?php

use App\Models\AccessPermissionLog;
use App\Models\PatientAccess;

it('creates a patient with auto code, encrypted identity and contacts/consents', function () {
    [$owner, $token] = registerUser();
    $family = $this->postJson('/api/v1/families', ['name' => 'Keluarga Test'], bearer($token))->json('data');

    $patient = $this->postJson('/api/v1/patients', [
        'family_id' => $family['id'],
        'full_name' => 'Mak Timah',
        'identity_type' => 'MyKad',
        'identity_number' => '600512-10-1234',
        'date_of_birth' => '1960-05-12',
        'gender' => 'female',
        'blood_group' => 'A+',
        'height_cm' => 158,
        'weight_kg' => 62.5,
        'known_allergies' => 'Penicillin',
    ], bearer($token))->assertCreated()
        ->assertJsonPath('data.patient_code', 'PT-0001')
        ->assertJsonPath('data.identity_number_masked', '**********1234')
        ->assertJsonMissingPath('data.identity_number')
        ->json('data');

    $this->postJson('/api/v1/patients/'.$patient['id'].'/contacts', [
        'name' => 'Ali',
        'relationship' => 'Son',
        'phone' => '0123456789',
        'is_primary' => true,
    ], bearer($token))->assertCreated();

    $this->postJson('/api/v1/patients/'.$patient['id'].'/consents', [
        'consent_type' => 'data_sharing_with_family_members',
        'status' => 'granted',
    ], bearer($token))->assertCreated();

    $show = $this->getJson('/api/v1/patients/'.$patient['id'], bearer($token))->assertOk()->json('data');
    expect($show['contacts'])->toHaveCount(1);
    expect($show['consents'])->toHaveCount(1);
    expect($show['identity_number_masked'])->toBe('**********1234');
    expect($show['age'])->toBe(\Carbon\Carbon::parse('1960-05-12')->age);

    $list = $this->getJson('/api/v1/patients', bearer($token))->assertOk()->json('data');
    expect($list[0]['age'])->toBe(\Carbon\Carbon::parse('1960-05-12')->age);
});

it('gives a family member no patient access until granted', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token']);

    $this->getJson('/api/v1/patients', bearer($member['token']))
        ->assertOk()->assertJsonPath('data', []);

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))
        ->assertStatus(403);

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', bearer($member['token']))
        ->assertStatus(403);

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', [
        'condition_name' => 'Hypertension',
    ], bearer($member['token']))->assertStatus(403);
});

it('applies viewer, editor and admin roles per patient', function () {
    $ctx = createFamilyWithPatient('Mak');
    $second = $this->postJson('/api/v1/patients', [
        'family_id' => $ctx['family']['id'],
        'full_name' => 'Ayah',
        'gender' => 'male',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $member = addMember($ctx['family']['id'], $ctx['token']);

    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'viewer');
    grantAccess($second['id'], $ctx['token'], $member['user']['id'], 'editor');

    // Viewer can view Mak but cannot write.
    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))->assertOk();
    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', [
        'condition_name' => 'Diabetes',
    ], bearer($member['token']))->assertStatus(403);

    // Editor can write Ayah's records but cannot manage access or delete.
    $condition = $this->postJson('/api/v1/patients/'.$second['id'].'/conditions', [
        'condition_name' => 'Diabetes',
        'diagnosed_date' => '2024-01-10',
    ], bearer($member['token']))->assertCreated()->json('data');

    $this->deleteJson('/api/v1/conditions/'.$condition['id'], [], bearer($member['token']))->assertStatus(403);
    $this->postJson('/api/v1/patients/'.$second['id'].'/access', [
        'user_id' => $member['user']['id'],
        'role' => 'admin',
    ], bearer($member['token']))->assertStatus(403);

    // Editor can see Ayah in list, and only Ayah (Mak grant is viewer but still visible).
    $list = $this->getJson('/api/v1/patients', bearer($member['token']))->assertOk()->json('data');
    expect(collect($list)->pluck('id')->all())->toContain($second['id'])->toContain($ctx['patient']['id']);
});

it('revokes access immediately and records access logs', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token']);

    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'editor');
    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))->assertOk();

    $this->putJson('/api/v1/patients/'.$ctx['patient']['id'].'/access/'.$member['user']['id'], [
        'role' => 'viewer',
    ], bearer($ctx['token']))->assertOk();

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', [
        'condition_name' => 'Asthma',
    ], bearer($member['token']))->assertStatus(403);

    $this->deleteJson('/api/v1/patients/'.$ctx['patient']['id'].'/access/'.$member['user']['id'], [], bearer($ctx['token']))
        ->assertOk();

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))->assertStatus(403);

    expect(AccessPermissionLog::where('patient_id', PatientAccess::first()->patient_id)->count())->toBe(3);

    $logs = $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/access', bearer($ctx['token']))
        ->assertOk()->json('data');
    expect($logs['logs'])->toHaveCount(3);
});

it('denies expired access grants', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token']);

    $grant = grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'viewer');
    PatientAccess::where('ulid', $grant['id'])->update(['expires_at' => now()->subMinute()]);

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))->assertStatus(403);
});

it('prevents access grants to users outside the family', function () {
    $ctx = createFamilyWithPatient();
    [$stranger] = registerUser('Stranger');

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/access', [
        'user_id' => $stranger['id'],
        'role' => 'viewer',
    ], bearer($ctx['token']))->assertStatus(422);
});

it('does not allow the patient ID to be swapped across families', function () {
    $a = createFamilyWithPatient('Patient A');
    $b = createFamilyWithPatient('Patient B');

    $condition = $this->postJson('/api/v1/patients/'.$a['patient']['id'].'/conditions', [
        'condition_name' => 'Hypertension',
    ], bearer($a['token']))->assertCreated()->json('data');

    // Owner B cannot read, update or delete A's record.
    $this->getJson('/api/v1/conditions/'.$condition['id'], bearer($b['token']))->assertStatus(403);
    $this->putJson('/api/v1/conditions/'.$condition['id'], ['condition_name' => 'Hacked'], bearer($b['token']))->assertStatus(403);
    $this->deleteJson('/api/v1/conditions/'.$condition['id'], [], bearer($b['token']))->assertStatus(403);

    // Owner B cannot post into A's patient.
    $this->postJson('/api/v1/patients/'.$a['patient']['id'].'/conditions', ['condition_name' => 'X'], bearer($b['token']))
        ->assertStatus(403);
});

it('shows patient dashboard data', function () {
    $ctx = createFamilyWithPatient();

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/appointments', [
        'title' => 'Follow-up',
        'appointment_date' => now()->addDays(3)->toDateString(),
        'status' => 'scheduled',
    ], bearer($ctx['token']))->assertCreated();

    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/medications', [
        'medication_name' => 'Metformin',
        'current_dosage' => '500',
        'unit' => 'mg',
        'frequency' => 'Twice daily',
        'start_date' => now()->toDateString(),
    ], bearer($ctx['token']))->assertCreated();

    $dashboard = $this->getJson('/api/v1/patients/'.$ctx['patient']['id'].'/dashboard', bearer($ctx['token']))
        ->assertOk()->json('data');

    expect($dashboard['counts']['upcoming_appointments'])->toBe(1);
    expect($dashboard['counts']['active_medications'])->toBe(1);
    expect($dashboard['my_role'])->toBe('admin');
});
