<?php

namespace App\Services\AI\Contracts;

interface StructuredProvider
{
    /**
     * Request a structured JSON response from the configured provider.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $options
     * @return array{provider: string, model: string, content: string, structured: array, usage: array<string, mixed>, raw: array<string, mixed>}
     */
    public function complete(string $operation, string $systemPrompt, array $input, array $schema, array $options = []): array;

    public function name(): string;

    public function model(): string;
}
