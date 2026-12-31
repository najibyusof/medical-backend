<?php

namespace App\Services\AI;

use RuntimeException;

/**
 * Blocks external AI providers unless the deployment has explicitly enabled
 * external processing and approved the provider for medical data.
 */
class AiPrivacyGuard
{
    public function isExternal(string $provider, ?array $config = null): bool
    {
        $config ??= config("ai.providers.{$provider}", []);

        return (bool) ($config['external'] ?? false);
    }

    public function assertAllowed(string $provider, ?array $config = null): void
    {
        if (! $this->isExternal($provider, $config)) {
            return;
        }

        $enabled = (bool) config('ai.privacy.allow_external_providers', false);
        $approved = config('ai.privacy.approved_external_providers', []);
        $approved = array_map(fn ($value) => strtolower((string) $value), is_array($approved) ? $approved : []);

        if (! $enabled || ! in_array(strtolower($provider), $approved, true)) {
            throw new RuntimeException(__('api.messages.ai_provider_not_approved', ['provider' => $provider]));
        }
    }
}
