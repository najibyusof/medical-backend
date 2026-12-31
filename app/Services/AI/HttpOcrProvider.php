<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\OcrProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Generic HTTP OCR provider.
 *
 * Sends the document as multipart form data to the configured endpoint and expects
 * a JSON response containing { "text": "...", "confidence": 0.0, "usage": {...} }.
 */
class HttpOcrProvider implements OcrProvider
{
    public function __construct(
        protected ?string $endpoint,
        protected ?string $apiKey,
        protected ?string $model = null,
        protected int $timeout = 90,
    ) {}

    public function extract(string $absolutePath, string $mimeType, ?string $filename = null, array $options = []): array
    {
        if (! $this->endpoint) {
            throw new RuntimeException(__('api.messages.ocr_not_configured'));
        }

        $request = Http::timeout($this->timeout)->acceptJson();

        if ($this->apiKey) {
            $request = $request->withToken($this->apiKey);
        }

        $response = $request->attach(
            'file',
            file_get_contents($absolutePath),
            $filename ?: basename($absolutePath),
            ['Content-Type' => $mimeType]
        )->post($this->endpoint, array_filter([
            'model' => $this->model,
            'mime_type' => $mimeType,
            'page' => $options['page'] ?? null,
        ]));

        if (! $response->successful()) {
            throw new RuntimeException('OCR provider error (HTTP '.$response->status().').');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('OCR provider returned an invalid response.');
        }

        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }

        return [
            'text' => (string) ($data['text'] ?? ''),
            'confidence' => isset($data['confidence']) ? (float) $data['confidence'] : null,
            'usage' => is_array($data['usage'] ?? null) ? $data['usage'] : null,
        ];
    }

    public function name(): string
    {
        return 'http';
    }
}
