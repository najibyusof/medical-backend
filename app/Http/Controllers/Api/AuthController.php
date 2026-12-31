<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Models\FamilyMember;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends ApiController
{
    public function __construct(protected AuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->auth->register($request->validated());

        return $this->created([
            'user' => $result['user'],
            'token' => $result['token'],
            'device' => $result['device'],
        ]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->auth->login($request->validated());

        return $this->ok([
            'user' => $result['user'],
            'token' => $result['token'],
            'device' => $result['device'],
        ], __('api.messages.success'));
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->load('roles');

        $families = FamilyMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->with('family')
            ->get()
            ->filter(fn ($m) => $m->family !== null)
            ->map(fn ($m) => [
                'id' => $m->family->ulid,
                'name' => $m->family->name,
                'description' => $m->family->description,
                'role' => $m->role,
            ])->values();

        return $this->ok([
            'user' => $user,
            'roles' => $user->getRoleNames(),
            'permissions' => $user->getAllPermissions()->pluck('name'),
            'families' => $families,
            'locale' => app()->getLocale(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request->user(), $request->user()->currentAccessToken());

        return $this->message(__('api.messages.logged_out'));
    }

    public function refresh(Request $request): JsonResponse
    {
        $result = $this->auth->refresh($request->user(), $request->user()->currentAccessToken());

        return $this->ok([
            'token' => $result['token'],
            'device' => $result['device'],
        ], __('api.messages.token_refreshed'));
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->auth->forgotPassword($request->validated('email'));

        return $this->message(__('api.messages.password_reset_sent'));
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->auth->resetPassword($request->validated());

        return $this->message(__('api.messages.password_reset_success'));
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $this->auth->changePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
            $request->user()->currentAccessToken()
        );

        return $this->message(__('api.messages.password_updated'));
    }

    public function devices(Request $request): JsonResponse
    {
        $devices = $request->user()->devices()
            ->orderByDesc('last_seen_at')
            ->get();

        return $this->ok($devices);
    }

    public function revokeDevice(Request $request, UserDevice $device): JsonResponse
    {
        abort_unless($device->user_id === $request->user()->id, 404);

        $this->auth->revokeDevice($request->user(), $device);

        return $this->message(__('api.messages.device_revoked'));
    }

    public function searchUsers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', $request->query('email', '')));

        if ($q === '') {
            return $this->ok([]);
        }

        $users = User::query()
            ->where('status', 'active')
            ->where(function ($query) use ($q) {
                $query->where('email', 'like', '%'.$q.'%')
                    ->orWhere('name', 'like', '%'.$q.'%');
            })
            ->limit(10)
            ->get(['ulid', 'name', 'email']);

        return $this->ok($users->map(fn ($u) => [
            'id' => $u->ulid,
            'name' => $u->name,
            'email' => $u->email,
        ])->values());
    }
}
