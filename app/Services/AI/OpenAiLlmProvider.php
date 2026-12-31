<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\LlmProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * OpenAI-compatible chat completions provider (replaceable via configuration).
 */
class OpenAiLlmProvider implements LlmProvider
{
    public function __construct(
        protected string $baseUrl,
        protected ?string $apiKey,
        protected string $model = 'gpt-4o-mini',
        protected int $timeout = 90,
        protected int $maxTokens = 1500,
    ) {}

    public function name(): string
    {
        return 'openai';
    }

    public function generate(string $task, array $input): array
    {
        if (! $this->apiKey) {
            throw new RuntimeException('AI LLM API key is not configured.');
        }

        $system = implode("\n", [
            'You are a medical-record assistant that summarises RECORDED data only.',
            'STRICT RULES:',
            '- Do not diagnose, prescribe, recommend dosages, or change medications.',
            '- Do not invent facts that are not in the provided JSON.',
            '- If data is missing, say it is not recorded.',
            '- Always mention that this is not medical advice.',
            '- Respond with a JSON object: {"content": "plain text", "structured": {...}}.',
            'Task: '.$task,
        ]);

        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->withToken($this->apiKey)
            ->post(rtrim($this->baseUrl, '/').'/chat/completions', [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                ],
                'max_tokens' => $this->maxTokens,
                'temperature' => 0.2,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('AI provider error (HTTP '.$response->status().').');
        }

        $text = (string) $response->json('choices.0.message.content', '');
        $decoded = json_decode($text, true);

        if (is_array($decoded)) {
            $content = (string) ($decoded['content'] ?? $text);
            $structured = is_array($decoded['structured'] ?? null) ? $decoded['structured'] : [];
        } else {
            $content = $text;
            $structured = [];
        }

        return [
            'provider' => $this->name(),
            'model' => $this->model,
            'content' => $content,
            'structured' => $structured,
        ];
    }
}
