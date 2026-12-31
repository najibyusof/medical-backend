<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

pest()->beforeEach(function () {
    \App\Models\Concerns\PublicId::flushCache();
})->in('Feature');

if (! function_exists('bearer')) {
    function bearer(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ];
    }
}

if (! function_exists('registerUser')) {
    /**
     * @return array{0: array, 1: string, 2: string, 3: string} [user, token, email, password]
     */
    function registerUser(string $name = 'Test User', ?string $email = null, string $password = 'password123'): array
    {
        $email ??= uniqid('user_').'@example.test';

        $response = test()->postJson('/api/v1/auth/register', [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'device_name' => 'Pest',
            'device_id' => 'pest-'.uniqid(),
            'platform' => 'api',
        ])->assertCreated();

        $data = $response->json('data');

        return [$data['user'], $data['token'], $email, $password];
    }
}

if (! function_exists('createFamilyWithPatient')) {
    /**
     * Create owner + family + patient as owner.
     *
     * @return array{owner: array, token: string, email: string, password: string, family: array, patient: array}
     */
    function createFamilyWithPatient(string $patientName = 'Ahmad bin Ali'): array
    {
        [$owner, $token, $email, $password] = registerUser('Owner '.uniqid());

        $family = test()->postJson('/api/v1/families', ['name' => 'Family '.uniqid()], bearer($token))
            ->assertCreated()->json('data');

        $patient = test()->postJson('/api/v1/patients', [
            'family_id' => $family['id'],
            'full_name' => $patientName,
            'date_of_birth' => '1960-05-12',
            'gender' => 'male',
            'blood_group' => 'O+',
        ], bearer($token))->assertCreated()->json('data');

        return compact('owner', 'token', 'email', 'password', 'family', 'patient');
    }
}

if (! function_exists('addMember')) {
    /**
     * Invite a new user to a family and accept the invitation.
     *
     * @return array{user: array, token: string, email: string, password: string, member_id: string}
     */
    function addMember(string $familyId, string $ownerToken, string $role = 'member'): array
    {
        $email = uniqid('member_').'@example.test';

        $invitation = test()->postJson('/api/v1/families/'.$familyId.'/invitations', [
            'email' => $email,
            'role' => $role,
        ], bearer($ownerToken))->assertCreated()->json('data');

        [$user, $token] = registerUser('Member '.uniqid(), $email);

        test()->postJson('/api/v1/invitations/accept', [
            'token' => $invitation['invitation_token'],
        ], bearer($token))->assertOk();

        $members = test()->getJson('/api/v1/families/'.$familyId.'/members', bearer($ownerToken))->assertOk()->json('data');
        $member = collect($members)->firstWhere('user.email', $email);

        return [
            'user' => $user,
            'token' => $token,
            'email' => $email,
            'password' => 'password123',
            'member_id' => $member['id'],
        ];
    }
}

if (! function_exists('grantAccess')) {
    function grantAccess(string $patientId, string $ownerToken, string $userUlid, string $role = 'viewer'): array
    {
        return test()->postJson('/api/v1/patients/'.$patientId.'/access', [
            'user_id' => $userUlid,
            'role' => $role,
        ], bearer($ownerToken))->assertCreated()->json('data');
    }
}
