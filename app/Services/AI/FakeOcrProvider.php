<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\OcrProvider;

/**
 * Deterministic OCR provider for automated tests. Records each call so tests
 * can prove OCR runs only for scanned pages or images.
 */
class FakeOcrProvider implements OcrProvider
{
    /** @var array<int, array<string, mixed>> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public function extract(string $absolutePath, string $mimeType, ?string $filename = null, array $options = []): array
    {
        $page = $options['page'] ?? null;
        self::$calls[] = [
            'path' => basename($absolutePath),
            'mime' => $mimeType,
            'filename' => $filename,
            'page' => $page,
            'options' => $options,
        ];

        $text = (string) (config('ai.fake_ocr_response') ?? 'Sample extracted text (fake provider).');

        return ['text' => $text];
    }

    public function name(): string
    {
        return 'fake';
    }
}
