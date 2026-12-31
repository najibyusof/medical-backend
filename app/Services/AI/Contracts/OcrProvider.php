<?php

namespace App\Services\AI\Contracts;

interface OcrProvider
{
    /**
     * Extract text from one image or document page.
     *
     * Options can include: page (int), source (document|upload), mime_type.
     *
     * @return array{text: string, confidence?: float|null, usage?: array<string, mixed>|null}
     */
    public function extract(string $absolutePath, string $mimeType, ?string $filename = null, array $options = []): array;

    public function name(): string;
}
