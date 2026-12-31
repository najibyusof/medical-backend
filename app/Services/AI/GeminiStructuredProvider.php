<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\StructuredProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiStructuredProvider implements StructuredProvider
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
            throw new RuntimeException(__('api.messages.ai_provider_not_configured', ['provider' => 'gemini']));
        }

        $system = $systemPrompt."\n\nReturn only a valid JSON object that matches this JSON Schema:\n"
            .json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $user = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $url = rtrim($this->baseUrl, '/').'/models/'.rawurlencode($this->model).':generateContent';

        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->post($url, [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [
                    ['role' => 'user', 'parts' => [['text' => $user]]],
                ],
                'generationConfig' => [
                    'temperature' => (float) ($options['temperature'] ?? 0.1),
                    'maxOutputTokens' => (int) ($options['max_tokens'] ?? $this->defaultMaxTokens),
                    'responseMimeType' => 'application/json',
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('AI provider error (HTTP '.$response->status().').');
        }

        $json = $response->json();
        $content = (string) data_get($json, 'candidates.0.content.parts.0.text', '');
        $promptTokens = (int) data_get($json, 'usageMetadata.promptTokenCount', 0);
        $completionTokens = (int) data_get($json, 'usageMetadata.candidatesTokenCount', 0);

        return [
            'provider' => 'gemini',
            'model' => $this->model,
            'content' => $content,
            'structured' => app(StructuredResponseParser::class)->decode($content),
            'usage' => [
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $promptTokens + $completionTokens,
                'image_count' => (int) ($options['image_count'] ?? 0),
            ],
            'raw' => [],
        ];
    }

    public function name(): string
    {
        return 'gemini';
    }

    public function model(): string
    {
        return $this->model;
    }
}
