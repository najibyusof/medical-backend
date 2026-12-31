<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\StructuredProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Provider adapter for OpenAI-compatible chat completion APIs, including local
 * Ollama servers when configured through the ollama provider.
 */
class OpenAiCompatibleStructuredProvider implements StructuredProvider
{
    public function __construct(
        protected string $providerName,
        protected string $baseUrl,
        protected ?string $apiKey,
        protected string $model,
        protected int $timeout = 90,
        protected int $defaultMaxTokens = 1500,
        protected bool $jsonMode = true,
    ) {}

    public function complete(string $operation, string $systemPrompt, array $input, array $schema, array $options = []): array
    {
        if ($this->providerName === 'openai' && ! $this->apiKey) {
            throw new RuntimeException(__('api.messages.ai_provider_not_configured', ['provider' => $this->providerName]));
        }

        $maxTokens = (int) ($options['max_tokens'] ?? $this->defaultMaxTokens);
        $temperature = (float) ($options['temperature'] ?? 0.1);

        $system = $systemPrompt."\n\nReturn only a valid JSON object that matches this JSON Schema:\n"
            .json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $user = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $body = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];

        if ($this->jsonMode) {
            if ($this->providerName === 'ollama') {
                $body['format'] = 'json';
            } else {
                $body['response_format'] = ['type' => 'json_object'];
            }
        }

        $request = Http::timeout($this->timeout)->acceptJson();
        if ($this->apiKey) {
            $request = $request->withToken($this->apiKey);
        }

        $response = $request->post(rtrim($this->baseUrl, '/').'/chat/completions', $body);

        if (! $response->successful()) {
            throw new RuntimeException('AI provider error (HTTP '.$response->status().').');
        }

        $json = $response->json();
        $content = (string) data_get($json, 'choices.0.message.content', '');
        $structured = app(StructuredResponseParser::class)->decode($content);

        $usage = [
            'prompt_tokens' => (int) data_get($json, 'usage.prompt_tokens', 0),
            'completion_tokens' => (int) data_get($json, 'usage.completion_tokens', 0),
            'total_tokens' => (int) data_get($json, 'usage.total_tokens', 0),
            'image_count' => (int) ($options['image_count'] ?? 0),
        ];

        return [
            'provider' => $this->providerName,
            'model' => $this->model,
            'content' => $content,
            'structured' => $structured,
            'usage' => $usage,
            'raw' => ['response_id' => data_get($json, 'id')],
        ];
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function model(): string
    {
        return $this->model;
    }
}
