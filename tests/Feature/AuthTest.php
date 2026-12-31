<?php

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

it('registers a user and returns a token', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Siti Aminah',
        'email' => 'siti@example.test',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'locale' => 'ms',
        'device_name' => 'Android',
        'device_id' => 'device-1',
        'platform' => 'android',
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email'], 'token', 'device' => ['id']]]);

    $user = User::where('email', 'siti@example.test')->first();
    expect($user)->not->toBeNull();
    expect($user->hasRole('family_member'))->toBeTrue();
    expect($user->ulid)->toHaveLength(26);
    expect($response->json('data.user.id'))->toBe($user->ulid);
});

it('validates registration input', function () {
    $this->postJson('/api/v1/auth/register', ['email' => 'not-an-email', 'password' => 'short'])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['errors' => ['name', 'email', 'password']]);
});

it('logs in with valid credentials and rejects invalid ones', function () {
    [$user, , $email, $password] = registerUser();

    $this->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
        'device_name' => 'Web',
        'device_id' => 'web-1',
        'platform' => 'web',
    ])->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);

    $this->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => 'wrong-password',
    ])->assertStatus(422)->assertJsonPath('errors.email.0', __('api.messages.invalid_credentials'));
});

it('returns the authenticated profile with families', function () {
    $ctx = createFamilyWithPatient();

    $this->getJson('/api/v1/auth/me', bearer($ctx['token']))
        ->assertOk()
        ->assertJsonPath('data.user.id', $ctx['owner']['id'])
        ->assertJsonPath('data.families.0.id', $ctx['family']['id'])
        ->assertJsonPath('data.families.0.role', 'owner');
});

it('requires authentication for protected endpoints', function () {
    $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('success', false);
    $this->getJson('/api/v1/patients')->assertStatus(401);
});

it('logs out and revokes the token', function () {
    [$user, $token] = registerUser();

    $this->postJson('/api/v1/auth/logout', [], bearer($token))->assertOk();
    $this->getJson('/api/v1/auth/me', bearer($token))->assertStatus(401);
});

it('refreshes a token', function () {
    [$user, $token] = registerUser();

    $newToken = $this->postJson('/api/v1/auth/refresh', [], bearer($token))->assertOk()->json('data.token');

    expect($newToken)->not->toBe($token);
    $this->getJson('/api/v1/auth/me', bearer($newToken))->assertOk();
    $this->getJson('/api/v1/auth/me', bearer($token))->assertStatus(401);
});

it('blocks suspended users immediately', function () {
    [$user, $token] = registerUser();

    User::where('email', $user['email'])->update(['status' => 'suspended']);

    $this->getJson('/api/v1/auth/me', bearer($token))->assertStatus(403);

    $this->postJson('/api/v1/auth/login', ['email' => $user['email'], 'password' => 'password123'])
        ->assertStatus(422);
});

it('lists and revokes devices', function () {
    [$user, $token, $email, $password] = registerUser();

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
        'device_name' => 'Second Device',
        'device_id' => 'second-device',
        'platform' => 'android',
    ])->assertOk()->json('data');

    $devices = $this->getJson('/api/v1/auth/devices', bearer($token))->assertOk()->json('data');
    expect(count($devices))->toBe(2);

    $this->deleteJson('/api/v1/auth/devices/'.$login['device']['id'], [], bearer($token))->assertOk();

    $this->getJson('/api/v1/auth/me', bearer($login['token']))->assertStatus(401);
    $this->getJson('/api/v1/auth/me', bearer($token))->assertOk();
});

it('changes the password and revokes other tokens', function () {
    [$user, $token, $email, $password] = registerUser();

    $second = $this->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
        'device_id' => 'second-device',
    ])->assertOk()->json('data.token');

    $this->putJson('/api/v1/auth/password', [
        'current_password' => $password,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ], bearer($token))->assertOk();

    $this->getJson('/api/v1/auth/me', bearer($second))->assertStatus(401);

    $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'newpassword123'])->assertOk();
    $this->putJson('/api/v1/auth/password', [
        'current_password' => 'wrong',
        'password' => 'anotherpassword',
        'password_confirmation' => 'anotherpassword',
    ], bearer($token))->assertStatus(422);
});

it('responds generically to forgot password and resets with a valid token', function () {
    [$user, , $email] = registerUser();

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertOk();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk();

    $token = Password::broker()->createToken(User::where('email', $email)->first());

    $this->postJson('/api/v1/auth/reset-password', [
        'email' => $email,
        'token' => $token,
        'password' => 'resetpassword123',
        'password_confirmation' => 'resetpassword123',
    ])->assertOk();

    $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'resetpassword123'])->assertOk();
});

it('sends a password reset link that opens the web reset page', function () {
    Notification::fake();
    config(['app.web_url' => 'https://app.example.test/']);
    [$user, , $email] = registerUser();

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertOk();

    $notifiable = User::where('email', $email)->first();

    Notification::assertSentTo($notifiable, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use ($notifiable, $email) {
        $url = $notification->toMail($notifiable)->actionUrl;
        $parts = parse_url($url);
        $fragment = explode('?', $parts['fragment'] ?? '', 2);
        parse_str($fragment[1] ?? '', $query);
        $base = ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').($parts['path'] ?? '').'#'.($fragment[0] ?? '');

        return $base === 'https://app.example.test/#/reset-password'
            && ($query['email'] ?? null) === $email
            && strlen($query['token'] ?? '') === 64;
    });
});

it('returns localized API messages', function () {
    $this->withHeaders(['Accept-Language' => 'ms'])
        ->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'bad'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Data yang diberikan tidak sah.');

    $this->withHeaders(['Accept-Language' => 'en'])
        ->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'bad'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'The given data was invalid.');
});
