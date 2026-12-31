<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\LlmProvider;

/**
 * Test-only LLM provider. Wraps the deterministic template provider but
 * reports a distinct provider name so tests can verify provider metadata.
 */
class FakeLlmProvider implements LlmProvider
{
    public function name(): string
    {
        return 'fake';
    }

    public function generate(string $task, array $input): array
    {
        $result = (new TemplateLlmProvider)->generate($task, $input);
        $result['provider'] = $this->name();
        $result['model'] = 'fake-model';

        return $result;
    }
}
