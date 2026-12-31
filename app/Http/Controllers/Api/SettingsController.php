<?php

namespace App\Http\Controllers\Api;

use App\Models\SystemSetting;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends ApiController
{
    public function __construct(protected AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->ok([
            'user' => $user,
            'locales' => ['en', 'ms'],
            'public_settings' => SystemSetting::where('group', 'public')->get()->mapWithKeys(fn ($s) => [$s->key => $s->value]),
            'synced_at' => $user->devices()->max('last_sync_at'),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'locale' => ['sometimes', 'in:en,ms'],
        ]);

        $user = $request->user();
        $old = $user->only(['name', 'phone', 'locale']);
        $user->fill($validated)->save();

        $this->audit->log('settings.profile_updated', $user, null, null, $old, $user->only(['name', 'phone', 'locale']), null, $user);

        return $this->ok($user->refresh(), __('api.messages.settings_updated'));
    }

    public function systemSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        return $this->ok(SystemSetting::orderBy('group')->orderBy('key')->get());
    }

    public function updateSystemSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403, __('api.messages.forbidden'));

        $validated = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'settings.*.key' => ['required', 'string', 'max:100'],
            'settings.*.value' => ['nullable'],
            'settings.*.group' => ['nullable', 'string', 'max:50'],
            'settings.*.description' => ['nullable', 'string', 'max:255'],
        ]);

        $old = SystemSetting::all()->keyBy('key')->map(fn ($s) => $s->value)->all();

        foreach ($validated['settings'] as $item) {
            $setting = SystemSetting::firstOrNew(['key' => $item['key']]);
            $setting->value = $item['value'] ?? null;
            $setting->group = $item['group'] ?? $setting->group ?? 'general';
            $setting->description = $item['description'] ?? $setting->description;
            $setting->updated_by = $request->user()->id;
            $setting->save();
        }

        $this->audit->log('settings.system_updated', null, null, null, $old, collect($validated['settings'])->pluck('value', 'key')->all(), null, $request->user());

        return $this->ok(SystemSetting::orderBy('group')->orderBy('key')->get(), __('api.messages.settings_updated'));
    }
}
