<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\StructuredProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AnthropicStructuredProvider implements StructuredProvider
{
    public function __construct(
        protected string $baseUrl,
        protected ?string $apiKey,
        protected string $model,
        protected int $timeout = 90,
        protected int $defaultMaxTokens = 1500,
    ) {}

    public function complete(string $operation, string $systemPrompt, array $input, array $schema, array $options = []): array
    {
        if (! $this->apiKey) {
            throw new RuntimeException(__('api.messages.ai_provider_not_configured', ['provider' => 'anthropic']));
        }

        $system = $systemPrompt."\n\nReturn only a valid JSON object that matches this JSON Schema:\n"
            .json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $user = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'])
            ->post(rtrim($this->baseUrl, '/').'/messages', [
                'model' => $this->model,
                'max_tokens' => (int) ($options['max_tokens'] ?? $this->defaultMaxTokens),
                'temperature' => (float) ($options['temperature'] ?? 0.1),
                'system' => $system,
                'messages' => [
                    ['role' => 'user', 'content' => $user],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('AI provider error (HTTP '.$response->status().').');
        }

        $json = $response->json();
        $parts = data_get($json, 'content', []);
        $content = collect(is_array($parts) ? $parts : [])->pluck('text')->filter()->implode("\n");

        return [
            'provider' => 'anthropic',
            'model' => $this->model,
            'content' => $content,
            'structured' => app(StructuredResponseParser::class)->decode($content),
            'usage' => [
                'prompt_tokens' => (int) data_get($json, 'usage.input_tokens', 0),
                'completion_tokens' => (int) data_get($json, 'usage.output_tokens', 0),
                'total_tokens' => (int) data_get($json, 'usage.input_tokens', 0) + (int) data_get($json, 'usage.output_tokens', 0),
                'image_count' => (int) ($options['image_count'] ?? 0),
            ],
            'raw' => ['response_id' => data_get($json, 'id')],
        ];
    }

    public function name(): string
    {
        return 'anthropic';
    }

    public function model(): string
    {
        return $this->model;
    }
}
