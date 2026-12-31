<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\StructuredProvider;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

class StructuredProviderFactory
{
    public function __construct(
        protected Repository $config,
        protected AiPrivacyGuard $guard,
    ) {}

    public function forTask(string $task, ?string $providerName = null): StructuredProvider
    {
        $taskConfig = (array) $this->config->get("ai.tasks.{$task}", []);
        $providerName = $providerName
            ?: ($taskConfig['provider'] ?? null)
            ?: $this->config->get('ai.default_provider', 'template');

        $providers = (array) $this->config->get('ai.providers', []);
        if (! isset($providers[$providerName]) || ! is_array($providers[$providerName])) {
            throw new RuntimeException(__('api.messages.ai_provider_unknown', ['provider' => (string) $providerName]));
        }

        $providerConfig = (array) $providers[$providerName];
        $this->guard->assertAllowed((string) $providerName, $providerConfig);

        $tier = (string) ($taskConfig['model_tier'] ?? 'fast');
        $models = (array) ($providerConfig['models'] ?? []);
        $model = (string) ($models[$tier] ?? $models['fast'] ?? '');
        if ($model === '') {
            throw new RuntimeException(__('api.messages.ai_provider_unknown', ['provider' => (string) $providerName]));
        }

        $driver = (string) ($providerConfig['driver'] ?? $providerName);
        $timeout = (int) ($providerConfig['timeout'] ?? 90);
        $maxTokens = (int) ($taskConfig['max_tokens'] ?? 1500);

        return match ($driver) {
            'openai' => new OpenAiCompatibleStructuredProvider(
                (string) $providerName,
                (string) ($providerConfig['base_url'] ?? 'https://api.openai.com/v1'),
                $providerConfig['api_key'] ?? null,
                $model,
                $timeout,
                $maxTokens,
                true,
            ),
            'ollama' => new OpenAiCompatibleStructuredProvider(
                (string) $providerName,
                (string) ($providerConfig['base_url'] ?? 'http://127.0.0.1:11434/v1'),
                $providerConfig['api_key'] ?? null,
                $model,
                $timeout,
                $maxTokens,
                true,
            ),
            'anthropic' => new AnthropicStructuredProvider(
                (string) ($providerConfig['base_url'] ?? 'https://api.anthropic.com/v1'),
                $providerConfig['api_key'] ?? null,
                $model,
                $timeout,
                $maxTokens,
            ),
            'gemini' => new GeminiStructuredProvider(
                (string) ($providerConfig['base_url'] ?? 'https://generativelanguage.googleapis.com/v1beta'),
                $providerConfig['api_key'] ?? null,
                $model,
                $timeout,
                $maxTokens,
            ),
            'template', 'fake' => new RuleBasedStructuredProvider(
                (string) $providerName,
                $model,
                $driver === 'fake' || $providerName === 'fake',
            ),
            default => throw new RuntimeException(__('api.messages.ai_provider_unknown', ['provider' => (string) $providerName])),
        };
    }

    /**
     * Safe public configuration summary (no API keys).
     */
    public function publicOptions(): array
    {
        $providers = [];
        foreach ((array) $this->config->get('ai.providers', []) as $name => $cfg) {
            $providers[$name] = [
                'driver' => $cfg['driver'] ?? $name,
                'external' => (bool) ($cfg['external'] ?? false),
                'approved' => ! ($cfg['external'] ?? false) || (config('ai.privacy.allow_external_providers') && in_array(strtolower((string) $name), array_map('strtolower', (array) config('ai.privacy.approved_external_providers', [])), true)),
                'models' => array_values(array_unique(array_filter((array) ($cfg['models'] ?? [])))),
            ];
        }

        return [
            'default_provider' => $this->config->get('ai.default_provider', 'template'),
            'external_ai_allowed' => (bool) $this->config->get('ai.privacy.allow_external_providers', false),
            'approved_external_providers' => array_values((array) $this->config->get('ai.privacy.approved_external_providers', [])),
            'providers' => $providers,
            'tasks' => $this->config->get('ai.tasks', []),
            'ocr_driver' => $this->config->get('ai.ocr.driver', 'null'),
            'document_types' => $this->config->get('ai.document_types', []),
            'limits' => $this->config->get('ai.limits', []),
            'pricing' => $this->config->get('ai.pricing', []),
        ];
    }
}
