<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\OcrProvider;
use RuntimeException;

class NullOcrProvider implements OcrProvider
{
    public function extract(string $absolutePath, string $mimeType, ?string $filename = null, array $options = []): array
    {
        throw new RuntimeException(__('api.messages.ocr_not_configured'));
    }

    public function name(): string
    {
        return 'null';
    }
}
