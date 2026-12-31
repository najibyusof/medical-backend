<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(protected AuditService $audit) {}

    /**
     * @return array{user: User, token: string, device: UserDevice}
     */
    public function register(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'phone' => $data['phone'] ?? null,
                'locale' => $data['locale'] ?? 'en',
                'password' => $data['password'],
                'status' => 'active',
            ]);

            $user->assignRole('family_member');

            $this->audit->log('auth.registered', $user, null, null, null, ['email' => $user->email], null, $user);

            [$token, $device] = $this->issueToken($user, $data);

            return ['user' => $user->fresh(), 'token' => $token, 'device' => $device];
        });
    }

    /**
     * @return array{user: User, token: string, device: UserDevice}
     */
    public function login(array $data): array
    {
        $email = Str::lower((string) $data['email']);
        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check((string) $data['password'], $user->password)) {
            $this->audit->log('auth.login_failed', null, null, null, null, ['email' => $email]);

            throw ValidationException::withMessages([
                'email' => [__('api.messages.invalid_credentials')],
            ]);
        }

        if ($user->status !== 'active') {
            $this->audit->log('auth.login_blocked', $user, null, null, null, null, 'Suspended account', $user);

            throw ValidationException::withMessages([
                'email' => [__('api.messages.account_suspended')],
            ]);
        }

        [$token, $device] = $this->issueToken($user, $data);

        $this->audit->log('auth.login', $user, null, null, null, [
            'device' => $device->ulid,
            'platform' => $device->platform,
        ], null, $user);

        return ['user' => $user->fresh(), 'token' => $token, 'device' => $device];
    }

    public function logout(User $user, mixed $currentToken): void
    {
        if ($currentToken instanceof PersonalAccessToken) {
            if ($currentToken->device_id) {
                UserDevice::where('id', $currentToken->device_id)
                    ->where('user_id', $user->id)
                    ->update(['revoked_at' => now()]);

                PersonalAccessToken::where('device_id', $currentToken->device_id)
                    ->where('tokenable_id', $user->id)
                    ->delete();
            } else {
                $currentToken->delete();
            }
        }

        $this->audit->log('auth.logout', $user, null, null, null, null, null, $user);
    }

    /**
     * Rotate the current token.
     *
     * @return array{token: string, device: ?UserDevice}
     */
    public function refresh(User $user, mixed $currentToken): array
    {
        $device = null;

        if ($currentToken instanceof PersonalAccessToken) {
            $deviceId = $currentToken->device_id;
            $currentToken->delete();
            $device = $deviceId ? UserDevice::find($deviceId) : null;
        }

        $device ??= UserDevice::create([
            'user_id' => $user->id,
            'device_id' => 'api-'.Str::lower(Str::random(16)),
            'device_name' => 'API Device',
            'platform' => 'api',
            'last_seen_at' => now(),
        ]);

        $device->forceFill(['revoked_at' => null, 'last_seen_at' => now()])->save();

        $newToken = $user->createToken($device->device_name ?: 'API Device', ['*']);
        $newToken->accessToken->forceFill(['device_id' => $device->id])->save();

        $this->audit->log('auth.token_refreshed', $user, null, null, null, ['device' => $device->ulid], null, $user);

        return ['token' => $newToken->plainTextToken, 'device' => $device];
    }

    public function forgotPassword(string $email): void
    {
        $email = Str::lower($email);
        Password::sendResetLink(['email' => $email]);

        $user = User::where('email', $email)->first();
        $this->audit->log('auth.password_reset_requested', $user, null, null, null, null, null, $user);
    }

    public function resetPassword(array $data): void
    {
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password])->save();
            $user->tokens()->delete();
            $this->audit->log('auth.password_reset', $user, null, null, null, null, null, $user);
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }
    }

    public function changePassword(User $user, string $currentPassword, string $newPassword, mixed $currentToken): void
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => [__('api.messages.password_incorrect')],
            ]);
        }

        $user->forceFill(['password' => $newPassword])->save();

        $currentId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
        $user->tokens()->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))->delete();

        $this->audit->log('auth.password_changed', $user, null, null, null, null, null, $user);
    }

    public function revokeDevice(User $user, UserDevice $device): void
    {
        $device->forceFill(['revoked_at' => now()])->save();
        PersonalAccessToken::where('device_id', $device->id)->delete();

        $this->audit->log('auth.device_revoked', $device, null, null, null, ['device' => $device->ulid], null, $user);
    }

    /**
     * @return array{0: string, 1: UserDevice}
     */
    protected function issueToken(User $user, array $data): array
    {
        $deviceKey = $data['device_id'] ?? ('api-'.Str::lower(Str::random(16)));

        $device = UserDevice::query()->firstOrNew([
            'user_id' => $user->id,
            'device_id' => $deviceKey,
        ]);

        $device->fill([
            'device_name' => $data['device_name'] ?? 'API Device',
            'platform' => $data['platform'] ?? 'api',
            'app_version' => $data['app_version'] ?? null,
            'revoked_at' => null,
            'last_seen_at' => now(),
        ]);
        $device->save();

        $newToken = $user->createToken($device->device_name ?: 'API Device', ['*']);
        $newToken->accessToken->forceFill(['device_id' => $device->id])->save();

        return [$newToken->plainTextToken, $device->refresh()];
    }
}
