<?php

use App\Models\AuditLog;
use App\Models\Family;
use App\Models\User;

it('creates a family and makes the creator owner', function () {
    [$user, $token] = registerUser();

    $family = $this->postJson('/api/v1/families', ['name' => 'Keluarga Razak'], bearer($token))
        ->assertCreated()
        ->assertJsonPath('data.my_role', 'owner')
        ->json('data');

    expect(Family::where('ulid', $family['id'])->first()->owner_id)
        ->toBe(User::where('ulid', $user['id'])->first()->id);

    $this->getJson('/api/v1/families', bearer($token))
        ->assertOk()
        ->assertJsonPath('data.0.id', $family['id']);
});

it('invites a member and accepts the invitation', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token'], 'member');

    $members = $this->getJson('/api/v1/families/'.$ctx['family']['id'].'/members', bearer($ctx['token']))
        ->assertOk()->json('data');

    expect(count($members))->toBe(2);
    expect(collect($members)->pluck('role')->all())->toContain('member');

    $this->getJson('/api/v1/families', bearer($member['token']))
        ->assertOk()
        ->assertJsonPath('data.0.id', $ctx['family']['id']);
});

it('rejects invitation acceptance with wrong email or invalid token', function () {
    $ctx = createFamilyWithPatient();

    $invitation = $this->postJson('/api/v1/families/'.$ctx['family']['id'].'/invitations', [
        'email' => 'invited@example.test',
        'role' => 'member',
    ], bearer($ctx['token']))->assertCreated()->json('data');

    [, $otherToken] = registerUser('Other Person');

    $this->postJson('/api/v1/invitations/accept', ['token' => $invitation['invitation_token']], bearer($otherToken))
        ->assertStatus(422);

    $this->postJson('/api/v1/invitations/accept', ['token' => 'invalid-token'], bearer($otherToken))
        ->assertStatus(422);
});

it('prevents non-admins from inviting or viewing invitations', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token'], 'member');

    $this->postJson('/api/v1/families/'.$ctx['family']['id'].'/invitations', [
        'email' => 'x@example.test',
    ], bearer($member['token']))->assertStatus(403);

    $this->getJson('/api/v1/families/'.$ctx['family']['id'].'/invitations', bearer($member['token']))
        ->assertStatus(403);
});

it('lets the owner change member roles and remove members with access revoked', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token'], 'member');

    grantAccess($ctx['patient']['id'], $ctx['token'], $member['user']['id'], 'editor');

    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))->assertOk();

    $this->putJson('/api/v1/families/'.$ctx['family']['id'].'/members/'.$member['member_id'], [
        'role' => 'admin',
    ], bearer($ctx['token']))->assertOk()->assertJsonPath('data.role', 'admin');

    $this->deleteJson('/api/v1/families/'.$ctx['family']['id'].'/members/'.$member['member_id'], [], bearer($ctx['token']))
        ->assertOk();

    // Immediately loses patient access after removal.
    $this->getJson('/api/v1/patients/'.$ctx['patient']['id'], bearer($member['token']))->assertStatus(403);
    $this->getJson('/api/v1/auth/me', bearer($member['token']))->assertOk()->assertJsonPath('data.families', []);
});

it('does not allow removing the family owner', function () {
    $ctx = createFamilyWithPatient();
    $members = $this->getJson('/api/v1/families/'.$ctx['family']['id'].'/members', bearer($ctx['token']))->json('data');
    $ownerMember = collect($members)->firstWhere('role', 'owner');

    $this->deleteJson('/api/v1/families/'.$ctx['family']['id'].'/members/'.$ownerMember['id'], [], bearer($ctx['token']))
        ->assertStatus(422);
});

it('transfers ownership with password and explicit confirmation', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token'], 'member');
    $url = '/api/v1/families/'.$ctx['family']['id'].'/ownership-transfer';

    $this->postJson($url, [
        'new_owner_id' => $member['user']['id'],
        'password' => $ctx['password'],
        'confirm' => false,
    ], bearer($ctx['token']))->assertStatus(422);

    $this->postJson($url, [
        'new_owner_id' => $member['user']['id'],
        'password' => 'wrong-password',
        'confirm' => true,
    ], bearer($ctx['token']))->assertStatus(422);

    $this->postJson($url, [
        'new_owner_id' => $member['user']['id'],
        'password' => $ctx['password'],
        'confirm' => true,
    ], bearer($ctx['token']))->assertOk();

    $family = Family::where('ulid', $ctx['family']['id'])->first();
    expect($family->owner()->first()->ulid)->toBe($member['user']['id']);

    expect(AuditLog::where('action', 'family.ownership_transferred')->exists())->toBeTrue();

    // New owner can transfer it back; old owner no longer can.
    $this->postJson($url, [
        'new_owner_id' => $ctx['owner']['id'],
        'password' => $ctx['password'],
        'confirm' => true,
    ], bearer($ctx['token']))->assertStatus(403);
});

it('supports owner recovery approved by a platform admin', function () {
    $ctx = createFamilyWithPatient();
    $member = addMember($ctx['family']['id'], $ctx['token'], 'admin');

    [$adminUser, $adminToken] = registerUser('Platform Admin');
    User::where('email', $adminUser['email'])->first()->assignRole('platform_admin');

    $recovery = $this->postJson('/api/v1/families/'.$ctx['family']['id'].'/owner-recovery', [
        'reason' => 'Original owner is unavailable and cannot be contacted.',
        'new_owner_id' => $member['user']['id'],
    ], bearer($member['token']))->assertCreated()->json('data');

    // Non platform-admin cannot approve.
    $this->postJson('/api/v1/owner-recovery/'.$recovery['id'].'/approve', [], bearer($member['token']))
        ->assertStatus(403);

    $this->postJson('/api/v1/owner-recovery/'.$recovery['id'].'/approve', [], bearer($adminToken))
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $family = Family::where('ulid', $ctx['family']['id'])->first();
    expect($family->owner()->first()->ulid)->toBe($member['user']['id']);
    expect(AuditLog::where('action', 'family.owner_recovery_approved')->exists())->toBeTrue();
});

it('isolates families from each other', function () {
    $a = createFamilyWithPatient('Patient A');
    $b = createFamilyWithPatient('Patient B');

    $this->getJson('/api/v1/families/'.$a['family']['id'], bearer($b['token']))->assertStatus(403);
    $this->getJson('/api/v1/families/'.$a['family']['id'].'/members', bearer($b['token']))->assertStatus(403);
    $this->getJson('/api/v1/patients/'.$a['patient']['id'], bearer($b['token']))->assertStatus(403);
    $this->getJson('/api/v1/patients/'.$a['patient']['id'].'/conditions', bearer($b['token']))->assertStatus(403);
});
