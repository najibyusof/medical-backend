<?php

namespace App\Services\AI\Contracts;

interface LlmProvider
{
    /**
     * Generate AI output for a task.
     *
     * Tasks: summary, comparison, doctor_questions.
     *
     * @return array{ provider: string, model: string, content: string, structured: array }
     */
    public function generate(string $task, array $input): array;

    public function name(): string;
}
