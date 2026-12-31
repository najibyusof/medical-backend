<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\LlmProvider;

class LlmProviderFactory
{
    public static function make($config): LlmProvider
    {
        $driver = $config->get('ai.llm.driver', 'template');
        $cfg = $config->get('ai.llm', []);

        return match ($driver) {
            'openai' => (function () use ($config, $cfg) {
                app(AiPrivacyGuard::class)->assertAllowed('openai');
                $provider = (array) $config->get('ai.providers.openai', []);

                return new OpenAiLlmProvider(
                    (string) ($provider['base_url'] ?? $cfg['base_url'] ?? 'https://api.openai.com/v1'),
                    $provider['api_key'] ?? $cfg['api_key'] ?? null,
                    (string) ($provider['models']['advanced'] ?? $cfg['model'] ?? 'gpt-4o-mini'),
                    (int) ($provider['timeout'] ?? $cfg['timeout'] ?? 90),
                    (int) ($cfg['max_tokens'] ?? 1500),
                );
            })(),
            'fake' => new FakeLlmProvider,
            default => new TemplateLlmProvider,
        };
    }
}
