<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\OcrProvider;

class OcrProviderFactory
{
    public static function make($config): OcrProvider
    {
        $driver = $config->get('ai.ocr.driver', 'null');
        $cfg = $config->get('ai.ocr', []);

        return match ($driver) {
            'http' => (function () use ($config, $cfg) {
                app(AiPrivacyGuard::class)->assertAllowed('http', ['external' => true]);

                return new HttpOcrProvider($cfg['endpoint'] ?? null, $cfg['api_key'] ?? null, $cfg['model'] ?? null, (int) ($cfg['timeout'] ?? 90));
            })(),
            'command' => new CommandOcrProvider(
                (string) ($cfg['tesseract_binary'] ?? 'tesseract'),
                (string) ($cfg['language'] ?? 'eng'),
                (int) ($cfg['timeout'] ?? 90),
            ),
            'fake' => new FakeOcrProvider,
            default => new NullOcrProvider,
        };
    }
}
