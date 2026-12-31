<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\OcrProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Local OCR using the Tesseract command line tool. No data leaves the server.
 */
class CommandOcrProvider implements OcrProvider
{
    public function __construct(
        protected string $binary = 'tesseract',
        protected string $language = 'eng',
        protected int $timeout = 90,
    ) {}

    public function extract(string $absolutePath, string $mimeType, ?string $filename = null, array $options = []): array
    {
        try {
            $process = new Process([
                $this->binary,
                $absolutePath,
                'stdout',
                '-l',
                $this->language,
                '--psm',
                '6',
            ]);
            $process->setTimeout((float) $this->timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('OCR command failed (exit '.$process->getExitCode().').');
            }

            return ['text' => trim($process->getOutput())];
        } catch (Throwable $e) {
            throw new RuntimeException('OCR command unavailable: '.$e->getMessage());
        }
    }

    public function name(): string
    {
        return 'command';
    }
}
