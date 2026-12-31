<?php

namespace App\Services\AI;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Renders one scanned PDF page to a PNG for local or remote OCR.
 */
class PdfPageRenderer
{
    /**
     * Render a single PDF page into a temporary PNG. Returns null when the
     * renderer binary is not available; callers decide how to handle it.
     */
    public function render(string $pdfPath, int $page, ?string $prefix = null): ?string
    {
        $binary = (string) config('ai.pdf.pdftoppm_binary', 'pdftoppm');
        if ($binary === '' || ! $this->binaryAvailable($binary)) {
            return null;
        }

        $prefix ??= sys_get_temp_dir().DIRECTORY_SEPARATOR.'mfh-ocr-'.uniqid('', true);
        $output = $prefix.'.png';

        try {
            $process = new Process([
                $binary,
                '-f', (string) $page,
                '-l', (string) $page,
                '-png',
                '-r', (string) config('ai.pdf.render_dpi', 150),
                '-singlefile',
                $pdfPath,
                $prefix,
            ]);
            $process->setTimeout((float) config('ai.pdf.timeout', 60));
            $process->run();

            if ($process->isSuccessful() && is_file($output)) {
                return $output;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    protected function binaryAvailable(string $binary): bool
    {
        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            return is_file($binary);
        }

        foreach (array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))) as $path) {
            if (is_file(rtrim($path, '/\\').DIRECTORY_SEPARATOR.$binary) || is_file(rtrim($path, '/\\').DIRECTORY_SEPARATOR.$binary.'.exe')) {
                return true;
            }
        }

        return false;
    }
}
