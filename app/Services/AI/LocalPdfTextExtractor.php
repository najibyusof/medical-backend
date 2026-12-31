<?php

namespace App\Services\AI;

use Symfony\Component\Process\Process;
use Throwable;

class LocalPdfTextExtractor
{
    public function __construct(
        protected InternalPdfTextExtractor $internal,
    ) {}

    /**
     * Return per-page selectable text. PDFs use pdftotext when available;
     * simple PDFs fall back to the internal parser. Images have no embedded text.
     *
     * @return array{pages: array<int, array{page: int, text: string, char_count: int, needs_ocr: bool}>, page_count: int, extractor: string}
     */
    public function extract(string $absolutePath, string $mimeType): array
    {
        if (! str_contains($mimeType, 'pdf')) {
            return [
                'pages' => [['page' => 1, 'text' => '', 'char_count' => 0, 'needs_ocr' => true]],
                'page_count' => 1,
                'extractor' => 'image',
            ];
        }

        $result = null;

        if ($this->binaryAvailable()) {
            try {
                $process = new Process([
                    (string) config('ai.pdf.pdftotext_binary', 'pdftotext'),
                    '-layout',
                    '-enc',
                    'UTF-8',
                    $absolutePath,
                    '-',
                ]);
                $process->setTimeout((float) config('ai.pdf.timeout', 60));
                $process->run();

                if ($process->isSuccessful()) {
                    $result = $this->fromPdfText($process->getOutput());
                    $result['extractor'] = 'pdftotext';
                }
            } catch (Throwable) {
                $result = null;
            }
        }

        $result ??= $this->internal->extract($absolutePath);

        $minChars = (int) config('ai.pdf.min_text_chars_per_page', 30);
        foreach ($result['pages'] as &$page) {
            $page['needs_ocr'] = $page['char_count'] < $minChars;
        }
        unset($page);

        return $result;
    }

    protected function binaryAvailable(): bool
    {
        $binary = (string) config('ai.pdf.pdftotext_binary', 'pdftotext');
        if ($binary === '') {
            return false;
        }

        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            return is_file($binary);
        }

        $paths = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
        foreach ($paths as $path) {
            if (is_file(rtrim($path, '/\\').DIRECTORY_SEPARATOR.$binary) || is_file(rtrim($path, '/\\').DIRECTORY_SEPARATOR.$binary.'.exe')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split pdftotext output on form-feed page separators.
     */
    protected function fromPdfText(string $output): array
    {
        $output = str_replace(["\r\n", "\r"], "\n", $output);
        $chunks = explode("\f", $output);

        if (count($chunks) > 1 && trim((string) end($chunks)) === '') {
            array_pop($chunks);
        }

        if (empty($chunks)) {
            $chunks = [''];
        }

        $pages = [];
        $minChars = (int) config('ai.pdf.min_text_chars_per_page', 30);
        foreach (array_values($chunks) as $index => $chunk) {
            $text = trim($chunk);
            $charCount = mb_strlen(trim(preg_replace('/\s+/u', ' ', $text)));
            $pages[] = [
                'page' => $index + 1,
                'text' => $text,
                'char_count' => $charCount,
                'needs_ocr' => $charCount < $minChars,
            ];
        }

        return [
            'pages' => $pages,
            'page_count' => count($pages),
            'extractor' => 'pdftotext',
        ];
    }
}
