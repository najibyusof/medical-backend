<?php

use App\Models\AuditLog;
use App\Models\ClinicalReferenceRange;
use App\Models\SystemSetting;
use App\Models\SyncMetadata;
use App\Models\User;
use App\Models\UserDevice;

it('bootstraps only authorized patient data for a device', function () {
    $ctx = createFamilyWithPatient('Mak');
    $second = $this->postJson('/api/v1/patients', [
        'family_id' => $ctx['family']['id'],
        'full_name' => 'Ayah',
        'gender' => 'male',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    // Data on both patients.
    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', ['condition_name' => 'Diabetes'], bearer($ctx['token']))->assertCreated();
    $this->postJson('/api/v1/patients/'.$second['id'].'/conditions', ['condition_name' => 'Secret Condition'], bearer($ctx['token']))->assertCreated();

    $member = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'viewer');

    $bootstrap = $this->getJson('/api/v1/sync/bootstrap?device_id=member-device', bearer($member['token']))
        ->assertOk()->json('data');

    expect($bootstrap['patients'])->toHaveCount(1);
    expect($bootstrap['patients'][0]['id'])->toBe($ctx['patient']['id']);
    expect($bootstrap['patients'][0]['conditions']['items'])->toHaveCount(1);
    expect(json_encode($bootstrap))->not->toContain('Secret Condition');
    expect($bootstrap['sync_version'])->not->toBeEmpty();
    expect($bootstrap['cache_ttl_hours'])->toBe(72);

    // Acknowledge stores last sync.
    $this->postJson('/api/v1/sync/acknowledge', [
        'device_id' => 'member-device',
        'sync_version' => $bootstrap['sync_version'],
        'entity_counts' => ['conditions' => 1],
    ], bearer($member['token']))->assertOk();

    expect(UserDevice::where('device_id', 'member-device')->first()->last_sync_at)->not->toBeNull();
    expect(AuditLog::where('action', 'sync.bootstrap')->exists())->toBeTrue();
});

it('returns incremental changes and revoked patients', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'viewer');

    $bootstrap = $this->getJson('/api/v1/sync/bootstrap?device_id=dev-changes', bearer($member['token']))->json('data');
    $since = $bootstrap['sync_version'];

    sleep(1);

    // Owner adds a condition and deletes nothing yet.
    $condition = $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', [
        'condition_name' => 'New Condition',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    $changes = $this->getJson('/api/v1/sync/changes?device_id=dev-changes&since='.urlencode($since), bearer($member['token']))
        ->assertOk()->json('data');

    expect($changes['patients'])->toHaveCount(1);
    expect($changes['patients'][0]['conditions']['items'])->toHaveCount(1);
    expect($changes['patients'][0]['conditions']['items'][0]['condition_name'])->toBe('New Condition');
    expect($changes['revoked_patient_ids'])->toBe([]);

    // Soft delete produces a removed entry. The sync cursor has second precision
    // and compares with ">", so use a cursor before the current second.
    $since2 = now()->startOfSecond()->subSecond()->toIso8601String();
    $this->deleteJson('/api/v1/conditions/'.$condition['id'], [], bearer($ctx['token']))->assertOk();
    $changes2 = $this->getJson('/api/v1/sync/changes?device_id=dev-changes&since='.urlencode($since2), bearer($member['token']))
        ->assertOk()->json('data');
    expect($changes2['patients'][0]['conditions']['removed'])->toContain($condition['id']);

    // Revoking access invalidates the patient on next sync.
    $this->deleteJson('/api/v1/patients/'.$ctx['patient']['id'].'/access/'.$member['user']['id'], [], bearer($ctx['token']))->assertOk();
    $changes3 = $this->getJson('/api/v1/sync/changes?device_id=dev-changes&since='.urlencode($since2), bearer($member['token']))
        ->assertOk()->json('data');
    expect($changes3['revoked_patient_ids'])->toContain($ctx['patient']['id']);
    expect($changes3['patients'])->toBe([]);

    $after = $this->getJson('/api/v1/sync/bootstrap?device_id=dev-changes', bearer($member['token']))->assertOk()->json('data');
    expect($after['patients'])->toBe([]);

    // Re-granting access returns the full patient bundle on the next sync even when
    // the patient has no record changes since the last sync.
    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/access', [
        'user_id' => $member['user']['id'],
        'role' => 'viewer',
    ], bearer($ctx['token']))->assertCreated();
    $changes4 = $this->getJson('/api/v1/sync/changes?device_id=dev-changes&since='.urlencode($since2), bearer($member['token']))
        ->assertOk()->json('data');
    expect($changes4['revoked_patient_ids'])->toBe([]);
    expect($changes4['patients'])->toHaveCount(1);
    expect($changes4['patients'][0]['id'])->toBe($ctx['patient']['id']);
    expect($changes4['patients'][0]['has_changes'])->toBeTrue();
    expect($changes4['patients'][0]['profile'])->not->toBeEmpty();

    // Phone path: the client sends known_patient_ids with only the remaining
    // patient while the saved device snapshot still lists the re-granted
    // patient. The re-granted patient must still get the full bundle even with
    // no record changes since the last sync.
    $second = $this->postJson('/api/v1/patients', [
        'family_id' => $ctx['family']['id'],
        'full_name' => 'Second Patient',
        'gender' => 'female',
    ], bearer($ctx['token']))->assertCreated()->json('data');
    $this->postJson('/api/v1/patients/'.$second['id'].'/conditions', [
        'condition_name' => 'Second Patient Condition',
    ], bearer($ctx['token']))->assertCreated();
    grantAccess($second['id'], $ctx['token'], $member['user']['id'], 'viewer');

    $bootstrapBoth = $this->getJson('/api/v1/sync/bootstrap?device_id=dev-changes', bearer($member['token']))
        ->assertOk()->json('data');
    expect(collect($bootstrapBoth['patients'])->pluck('id')->all())
        ->toContain($ctx['patient']['id'], $second['id']);
    $sinceBoth = $bootstrapBoth['sync_version'];

    // Revoke and re-grant without a sync in between, so the saved device
    // snapshot still lists the re-granted patient.
    $this->deleteJson('/api/v1/patients/'.$second['id'].'/access/'.$member['user']['id'], [], bearer($ctx['token']))->assertOk();
    $this->postJson('/api/v1/patients/'.$second['id'].'/access', [
        'user_id' => $member['user']['id'],
        'role' => 'viewer',
    ], bearer($ctx['token']))->assertCreated();

    $device = UserDevice::where('device_id', 'dev-changes')->firstOrFail();
    $snapshot = SyncMetadata::where('user_device_id', $device->id)
        ->where('entity_type', 'patient_snapshot')
        ->firstOrFail();
    expect($snapshot->meta['patient_ids'])
        ->toContain($ctx['patient']['id'], $second['id']);

    $changes5 = $this->getJson('/api/v1/sync/changes?device_id=dev-changes&since='.urlencode($sinceBoth)
        .'&known_patient_ids[]='.urlencode($ctx['patient']['id']), bearer($member['token']))
        ->assertOk()->json('data');
    expect($changes5['revoked_patient_ids'])->toBe([]);
    expect($changes5['patients'])->toHaveCount(1);
    expect($changes5['patients'][0]['id'])->toBe($second['id']);
    expect($changes5['patients'][0]['has_changes'])->toBeTrue();
    expect($changes5['patients'][0]['profile'])->not->toBeEmpty();
    expect($changes5['patients'][0]['conditions']['items'])->toHaveCount(1);
    expect($changes5['patients'][0]['conditions']['items'][0]['condition_name'])->toBe('Second Patient Condition');
});

it('requires device_id for sync and authentication', function () {
    $ctx = createFamilyWithPatient();

    $this->getJson('/api/v1/sync/bootstrap', bearer($ctx['token']))->assertStatus(422);
    $this->getJson('/api/v1/sync/bootstrap?device_id=x')->assertStatus(401);
    $this->getJson('/api/v1/sync/changes?device_id=x', bearer($ctx['token']))->assertStatus(422);
});

it('restricts audit logs to family owners/admins and platform admins', function () {
    $ctx = createFamilyWithPatient();
    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/conditions', ['condition_name' => 'Asthma'], bearer($ctx['token']))->assertCreated();

    $member = addMember($ctx['family']['id'], $ctx['token']);

    $this->getJson('/api/v1/audit-logs', bearer($member['token']))->assertStatus(403);

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($ctx['token']))->assertOk();

    $logs = $this->getJson('/api/v1/audit-logs?patient_id='.$ctx['patient']['id'], bearer($ctx['token']))
        ->assertOk()->json('data');
    expect(collect($logs)->pluck('action')->all())->toContain('patient.created', 'medical_condition.created', 'patient.viewed');

    // Other family admin cannot see this family's logs.
    $other = createFamilyWithPatient();
    $response = $this->getJson('/api/v1/audit-logs', bearer($other['token']))->assertOk()->json('data');
    expect(json_encode($response))->not->toContain($ctx['patient']['id']);
});

it('sends and reads notifications', function () {
    $ctx = createFamilyWithPatient();
    $invitation = $this->postJson('/api/v1/families/'.$ctx['family']['id'].'/invitations', [
        'email' => 'invitee@example.test',
    ], bearer($ctx['token']))->assertCreated();

    [$invitee, $inviteeToken] = registerUser('Invitee', 'invitee@example.test');
    $this->postJson('/api/v1/invitations/accept', ['token' => $invitation->json('data.invitation_token')], bearer($inviteeToken))->assertOk();

    // In inviter's notifications: invitation accepted.
    $notifications = $this->getJson('/api/v1/notifications', bearer($ctx['token']))->assertOk();
    expect($notifications->json('meta.unread_count'))->toBe(1);
    $id = $notifications->json('data.0.id');

    $this->postJson('/api/v1/notifications/'.$id.'/read', [], bearer($ctx['token']))->assertOk();
    expect($this->getJson('/api/v1/notifications', bearer($ctx['token']))->json('meta.unread_count'))->toBe(0);

    $this->postJson('/api/v1/notifications/read-all', [], bearer($ctx['token']))->assertOk();

    // Appointment reminder command.
    $this->postJson('/api/v1/patients/'.$ctx['patient']['id'].'/appointments', [
        'title' => 'Blood test', 'appointment_date' => now()->addDay()->toDateString(), 'status' => 'scheduled',
    ], bearer($ctx['token']))->assertCreated();

    $this->artisan('appointments:notify --days=2')->assertSuccessful();
    $unread = $this->getJson('/api/v1/notifications?unread=1', bearer($ctx['token']))->assertOk()->json('data');
    expect(collect($unread)->pluck('type')->all())->toContain('appointment_reminder');
});

it('updates profile and manages system settings for platform admins', function () {
    $ctx = createFamilyWithPatient();

    $this->putJson('/api/v1/settings/profile', ['name' => 'New Name', 'locale' => 'ms'], bearer($ctx['token']))
        ->assertOk()->assertJsonPath('data.locale', 'ms');

    $this->getJson('/api/v1/settings', bearer($ctx['token']))->assertOk()->assertJsonPath('data.locales', ['en', 'ms']);

    $this->getJson('/api/v1/system-settings', bearer($ctx['token']))->assertStatus(403);
    $this->putJson('/api/v1/system-settings', ['settings' => [['key' => 'x', 'value' => 'y']]], bearer($ctx['token']))->assertStatus(403);

    [$admin, $adminToken] = registerUser('Admin');
    User::where('email', $admin['email'])->first()->assignRole('platform_admin');

    $this->putJson('/api/v1/system-settings', [
        'settings' => [['key' => 'sync.cache_ttl_hours', 'value' => 48, 'group' => 'sync']],
    ], bearer($adminToken))->assertOk();

    expect(SystemSetting::where('key', 'sync.cache_ttl_hours')->first()->value)->toBe(48);
});
