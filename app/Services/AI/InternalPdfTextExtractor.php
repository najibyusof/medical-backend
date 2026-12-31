<?php

namespace App\Services\AI;

/**
 * Small fallback text extractor for simple, uncompressed or Flate-compressed
 * text PDFs when the pdftotext binary is not installed. It never performs OCR.
 */
class InternalPdfTextExtractor
{
    /**
     * @return array{pages: array<int, array{page: int, text: string, char_count: int}>, page_count: int, extractor: string}
     */
    public function extract(string $absolutePath): array
    {
        $content = (string) @file_get_contents($absolutePath);
        $objects = [];

        if (preg_match_all('/(\d+)\s+0\s+obj\b(.*?)endobj/s', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $objects[(int) $match[1]] = $match[2];
            }
        }

        $pageIds = [];
        foreach ($objects as $id => $body) {
            if (preg_match('/\/Type\s*\/Page\b/', $body)) {
                $pageIds[] = $id;
            }
        }

        if (empty($pageIds)) {
            // Malformed or minimal fixture: treat all text streams as one page.
            $text = $this->textFromBodies($objects);
            $plain = $this->normalize($text);

            return [
                'pages' => [['page' => 1, 'text' => $plain, 'char_count' => $this->charCount($plain)]],
                'page_count' => 1,
                'extractor' => 'internal',
            ];
        }

        $pages = [];
        foreach (array_values($pageIds) as $index => $id) {
            $texts = [];
            $body = $objects[$id];

            if (preg_match('/\/Contents\s*(\[(.*?)\]|(\d+)\s+0\s+R)/s', $body, $cm)) {
                $refs = [];
                if (! empty($cm[1]) && str_starts_with(trim($cm[1]), '[')) {
                    preg_match_all('/(\d+)\s+0\s+R/', $cm[2], $refMatches);
                    $refs = array_map('intval', $refMatches[1]);
                } elseif (! empty($cm[3])) {
                    $refs = [(int) $cm[3]];
                }

                foreach ($refs as $ref) {
                    if (isset($objects[$ref])) {
                        $texts[] = $this->textFromStreamObject($objects[$ref]);
                    }
                }
            }

            $plain = $this->normalize(implode("\n", array_filter($texts)));
            $pages[] = ['page' => $index + 1, 'text' => $plain, 'char_count' => $this->charCount($plain)];
        }

        return ['pages' => $pages, 'page_count' => count($pages), 'extractor' => 'internal'];
    }

    protected function textFromBodies(array $objects): string
    {
        $parts = [];
        foreach ($objects as $body) {
            if (str_contains($body, 'stream')) {
                $parts[] = $this->textFromStreamObject($body);
            }
        }

        return implode("\n", array_filter($parts));
    }

    protected function textFromStreamObject(string $body): string
    {
        if (! preg_match('/stream\r?\n(.*?)\r?\nendstream/s', $body, $m)) {
            return '';
        }

        $stream = $m[1];
        $decoded = $stream;

        if (preg_match('/\/Filter\s*(\[...?\]|\/\w+)/', $body, $filterMatch)) {
            if (str_contains($filterMatch[0], 'FlateDecode')) {
                $inflated = @gzuncompress($stream);
                if ($inflated === false) {
                    $inflated = @gzinflate($stream);
                }
                $decoded = $inflated === false ? '' : $inflated;
            }
        }

        return $this->extractTextOperators($decoded);
    }

    protected function extractTextOperators(string $content): string
    {
        $lines = [];
        $length = strlen($content);
        $buffer = '';
        $inText = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $content[$i];

            if ($char === '(') {
                $depth = 1;
                $literal = '';
                $i++;
                while ($i < $length && $depth > 0) {
                    $c = $content[$i];
                    if ($c === '\\') {
                        $i++;
                        $esc = $content[$i] ?? '';
                        $literal .= match ($esc) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            'b' => "\b",
                            'f' => "\f",
                            '(', ')', '\\' => $esc,
                            default => $esc,
                        };
                        $i++;
                        continue;
                    }
                    if ($c === '(') {
                        $depth++;
                    } elseif ($c === ')') {
                        $depth--;
                        if ($depth === 0) {
                            $i++;
                            break;
                        }
                    }
                    $literal .= $c;
                    $i++;
                }
                $buffer .= $this->decodePdfString($literal);
                $i--;
                continue;
            }

            if ($char === 'B' && $i + 1 < $length && $content[$i + 1] === 'T' && $inText === false) {
                $inText = true;
            }

            if ($char === 'T' && $i + 1 < $length) {
                $next = $content[$i + 1];
                if (in_array($next, ['j', 'J', "'", '"'], true)) {
                    $lines[] = trim($buffer);
                    $buffer = '';
                } elseif ($next === 'd' || $next === 'D' || $next === '*') {
                    if (trim($buffer) !== '') {
                        $lines[] = trim($buffer);
                        $buffer = '';
                    }
                }
            }

            if (trim($buffer) !== '' && $char === '-' && ($content[$i + 1] ?? '') === 'T' && ($content[$i + 2] ?? '') === 'D') {
                $lines[] = trim($buffer);
                $buffer = '';
            }
        }

        if (trim($buffer) !== '') {
            $lines[] = trim($buffer);
        }

        return implode("\n", array_filter($lines, fn ($line) => $line !== ''));
    }

    protected function decodePdfString(string $value): string
    {
        return preg_replace_callback('/\\\\([0-7]{1,3})/', function ($m) {
            return chr(octdec($m[1]));
        }, $value) ?? $value;
    }

    protected function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\f"], "\n", $text);

        return trim($text);
    }

    protected function charCount(string $text): int
    {
        return mb_strlen(trim(preg_replace('/\s+/u', ' ', $text)));
    }
}
