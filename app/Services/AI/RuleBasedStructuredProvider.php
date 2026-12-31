<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\StructuredProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Deterministic local structured provider for the "template" driver and the
 * test-only "fake" driver. It never calls an external network service.
 */
class RuleBasedStructuredProvider implements StructuredProvider
{
    /** @var array<int, array<string, mixed>> */
    public static array $calls = [];

    public static function resetCalls(): void
    {
        self::$calls = [];
    }

    public function __construct(
        protected string $providerName = 'template',
        protected string $model = 'rule-based-v1',
        protected bool $fake = false,
    ) {}

    public function complete(string $operation, string $systemPrompt, array $input, array $schema, array $options = []): array
    {
        $inputJson = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        self::$calls[] = [
            'operation' => $operation,
            'provider' => $this->providerName,
            'model' => $this->model,
            'system_prompt' => $systemPrompt,
            'schema_keys' => array_keys($schema['properties'] ?? []),
            'input_chars' => mb_strlen($inputJson),
            'options' => $options,
        ];

        $promptText = $systemPrompt."\n".$inputJson;
        $promptTokens = $this->estimateTokens($promptText);

        $structured = $operation === 'classification'
            ? $this->classification($input)
            : $this->extraction($input, $options);

        $content = json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $completionTokens = $this->estimateTokens($content);

        return [
            'provider' => $this->providerName,
            'model' => $this->model,
            'content' => $content,
            'structured' => $structured,
            'usage' => [
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $promptTokens + $completionTokens,
                'image_count' => (int) ($options['image_count'] ?? 0),
            ],
            'raw' => ['driver' => $this->fake ? 'fake' : 'template'],
        ];
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function model(): string
    {
        return $this->model;
    }

    protected function classification(array $input): array
    {
        if ($this->fake && is_array(config('ai.fake_classification'))) {
            return config('ai.fake_classification');
        }

        $text = Str::lower((string) ($input['text'] ?? ''));
        $filename = Str::lower((string) ($input['filename'] ?? ''));
        $category = Str::lower((string) ($input['category'] ?? ''));
        $haystack = $filename.' '.$category.' '.$text;

        $scores = [
            'prescription' => $this->keywordScore($haystack, ['prescription', 'preskripsi', ' rx', 'take one', 'take 1', 'tablet', 'capsule', 'ubat', 'dosage', 'signa', 'sig:']),
            'lab_report' => $this->keywordScore($haystack, ['laboratory', 'lab report', 'makmal', 'haemoglobin', 'hemoglobin', 'hba1c', 'cholesterol', 'creatinine', 'blood test', 'reference range', 'result']),
            'discharge_summary' => $this->keywordScore($haystack, ['discharge summary', 'discharge', 'admission', 'admitted', 'discaj', 'keluar wad', 'ward', 'hospitalisation', 'hospitalization']),
            'consultation_note' => $this->keywordScore($haystack, ['consultation', 'clinic note', 'konsultasi', 'impression', 'treatment plan', 'follow up', 'follow-up', 'rawatan']),
        ];

        $categoryMap = [
            'prescriptions' => 'prescription',
            'blood-test-reports' => 'lab_report',
            'discharge-summaries' => 'discharge_summary',
            'medical-reports' => 'consultation_note',
        ];
        foreach ($categoryMap as $needle => $type) {
            if (str_contains($category, $needle)) {
                $scores[$type] += 3;
            }
        }

        arsort($scores);
        $bestType = (string) array_key_first($scores);
        $bestScore = (int) reset($scores);
        $nextScore = (int) (array_values($scores)[1] ?? 0);

        if ($bestScore <= 0) {
            return ['document_type' => 'other', 'confidence' => 0.35, 'reason' => 'No strong type keywords found.'];
        }

        $confidence = min(0.9, 0.5 + ($bestScore * 0.08) + max(0, $bestScore - $nextScore) * 0.03);

        return [
            'document_type' => $bestType,
            'confidence' => round($confidence, 2),
            'reason' => 'Keyword score: '.$bestScore.' (next: '.$nextScore.').',
        ];
    }

    protected function extraction(array $input, array $options): array
    {
        $documentType = (string) ($options['document_type'] ?? 'other');

        if ($this->fake) {
            $byType = config('ai.fake_extraction_by_type');
            $override = is_array($byType) && isset($byType[$documentType])
                ? $byType[$documentType]
                : config('ai.fake_extraction');
            if (is_array($override)) {
                return $override;
            }
        }

        return $this->heuristicExtraction((string) ($input['text'] ?? ''), $documentType);
    }

    protected function heuristicExtraction(string $text, string $documentType): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));
        $date = $this->findFirstDate($text);

        $data = [
            'document_type' => $documentType,
            'patient_name' => $this->matchValue($lines, ['patient', 'patient name', 'nama', 'name']),
            'document_date' => $date,
            'hospital' => $this->matchValue($lines, ['hospital', 'hospital name', 'klinik', 'clinic']),
            'clinic' => null,
            'doctor_name' => $this->matchDoctor($lines),
            'laboratory_name' => $this->matchValue($lines, ['laboratory', 'lab', 'makmal']),
            'medical_notes' => null,
            'medical_history' => [],
            'conditions' => [],
            'allergies' => [],
            'medications' => [],
            'lab_results' => [],
            'vitals' => [],
            'admissions' => [],
            'consultations' => [],
            'treatment_records' => [],
            'appointments' => [],
            'missing_fields' => [],
            'ambiguous_fields' => [],
            'confidence' => 0.55,
        ];

        if (empty($data['patient_name'])) {
            $data['missing_fields'][] = 'patient_name';
        }
        if (empty($data['document_date'])) {
            $data['missing_fields'][] = 'document_date';
        }

        $medUnits = 'mg|mcg|µg|g|ml|iu|units?|tablet|tablets|capsule|capsules|puff|puffs';
        $labUnits = '%|g\/dL|mg\/dL|mmol\/L|µmol\/L|umol\/L|U\/L|IU\/L|10\^9\/L|10\^12\/L|fL|pg|ng\/mL|mIU\/L';

        foreach ($lines as $line) {
            if (preg_match('/^(?:allerg(?:y|ies)|alahan)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $value = trim($m[1]);
                if (! in_array(Str::lower($value), ['none', 'nil', 'no known allergies', 'tiada'], true)) {
                    foreach (preg_split('/[,;]+/', $value) as $allergen) {
                        $allergen = trim($allergen);
                        if ($allergen !== '') {
                            $data['allergies'][] = [
                                'allergen' => $allergen,
                                'category' => 'other',
                                'reaction' => null,
                                'severity' => 'mild',
                                'recorded_date' => $date,
                                'notes' => null,
                                'confidence' => 0.55,
                            ];
                        }
                    }
                }
                continue;
            }

            if (preg_match('/^(?:diagnosis|diagnosa|impression|condition|keadaan)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                foreach (preg_split('/[,;]+| and /i', $m[1]) as $condition) {
                    $condition = trim($condition);
                    if ($condition !== '' && mb_strlen($condition) <= 250) {
                        $data['conditions'][] = [
                            'condition_name' => $condition,
                            'description' => null,
                            'diagnosed_date' => $date,
                            'status' => 'active',
                            'severity' => null,
                            'confidence' => 0.6,
                        ];
                    }
                }
                continue;
            }

            if (preg_match('/^(?:past medical history|medical history|sejarah|pmh)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $data['medical_history'][] = [
                    'title' => Str::limit(trim($m[1]), 100, ''),
                    'description' => trim($m[1]),
                    'record_type' => 'family_reported',
                    'record_date' => $date,
                    'confidence' => 0.55,
                ];
                continue;
            }

            if (preg_match('/^(?:admission date|tarikh kemasukan|admitted)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $data['admissions'][] = [
                    'admission_date' => $this->parseDate($m[1]) ?? $date,
                    'discharge_date' => null,
                    'ward' => $this->matchValue($lines, ['ward', 'wad']),
                    'reason' => $this->matchValue($lines, ['reason', 'sebab']),
                    'diagnosis' => $this->matchValue($lines, ['diagnosis', 'diagnosa']),
                    'treatment_summary' => null,
                    'doctor_name' => $data['doctor_name'],
                    'confidence' => 0.55,
                ];
                continue;
            }

            if (preg_match('/^(?:consultation|follow[- ]?up|susulan|treatment plan|rawatan)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $data['consultations'][] = [
                    'consultation_date' => $date,
                    'doctor_name' => $data['doctor_name'],
                    'department' => null,
                    'symptoms' => $this->matchValue($lines, ['symptoms', 'simptom']),
                    'diagnosis' => $this->matchValue($lines, ['diagnosis', 'diagnosa']),
                    'treatment_instructions' => trim($m[1]),
                    'follow_up_recommendations' => null,
                    'confidence' => 0.5,
                ];
                continue;
            }

            if (preg_match('/^(?:treatment|procedure|rawatan|tindakan)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $data['treatment_records'][] = [
                    'treatment_name' => Str::limit(trim($m[1]), 100, ''),
                    'treatment_date' => $date,
                    'description' => trim($m[1]),
                    'doctor_name' => $data['doctor_name'],
                    'outcome' => null,
                    'notes' => null,
                    'confidence' => 0.55,
                ];
                continue;
            }

            if (preg_match('/^(?:appointment|temujanji|next visit|follow[- ]?up date)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $apptDate = $this->parseDate($m[1]) ?? $date;
                $data['appointments'][] = [
                    'title' => 'Follow-up appointment',
                    'appointment_type' => 'follow_up',
                    'appointment_date' => $apptDate,
                    'start_time' => null,
                    'doctor_name' => $data['doctor_name'],
                    'department' => null,
                    'purpose' => trim($m[1]),
                    'preparation_instructions' => null,
                    'required_documents' => [],
                    'confidence' => 0.5,
                ];
                continue;
            }

            if (preg_match('/\b(?:bp|blood pressure|tekanan darah)\s*[:\-]?\s*(\d{2,3})\s*\/\s*(\d{2,3})\b/i', $line, $m)) {
                $data['vitals'][] = [
                    'measured_at' => $date,
                    'systolic' => (int) $m[1],
                    'diastolic' => (int) $m[2],
                    'confidence' => 0.65,
                ];
                continue;
            }

            if (preg_match('/\b(?:heart rate|pulse|hr|nadi)\s*[:\-]?\s*(\d{2,3})\b/i', $line, $m)) {
                $data['vitals'][] = ['measured_at' => $date, 'heart_rate' => (int) $m[1], 'confidence' => 0.6];
                continue;
            }

            if (preg_match('/\b(?:weight|berat)\s*[:\-]?\s*(\d{1,3}(?:\.\d+)?)\s*kg\b/i', $line, $m)) {
                $data['vitals'][] = ['measured_at' => $date, 'weight_kg' => (float) $m[1], 'confidence' => 0.6];
                continue;
            }

            if (preg_match('/\b(?:temperature|suhu)\s*[:\-]?\s*(\d{2}(?:\.\d+)?)\s*(?:°?c)?\b/i', $line, $m)) {
                $data['vitals'][] = ['measured_at' => $date, 'temperature_c' => (float) $m[1], 'confidence' => 0.6];
                continue;
            }

            if (preg_match('/\b(?:spo2|oxygen saturation)\s*[:\-]?\s*(\d{2,3})\s*%?/i', $line, $m)) {
                $data['vitals'][] = ['measured_at' => $date, 'spo2' => (float) $m[1], 'confidence' => 0.6];
                continue;
            }

            if (preg_match('/\b(?:blood glucose|glucose|gula darah)\s*[:\-]?\s*(\d+(?:\.\d+)?)\s*(?:mmol\/L|mg\/dL)?/i', $line, $m)) {
                $data['vitals'][] = ['measured_at' => $date, 'blood_glucose' => (float) $m[1], 'confidence' => 0.55];
                continue;
            }

            if (preg_match('/^([A-Za-z][A-Za-z0-9\s\-\/()]{1,45}?)\s+' . '(' . $labUnits . ')\s*$/i', $line, $m)) {
                $data['lab_results'][] = [
                    'parameter_name' => trim($m[1]),
                    'parameter_code' => null,
                    'result_value' => '',
                    'unit' => trim($m[2]),
                    'reference_range_text' => null,
                    'reference_low' => null,
                    'reference_high' => null,
                    'test_date' => $date,
                    'confidence' => 0.55,
                ];
                continue;
            }

            if (preg_match('/^([A-Za-z][A-Za-z0-9\s\-()\/]{1,45}?)\s*[:=]?\s*(\d+(?:\.\d+)?)\s*(' . $labUnits . ')(?![A-Za-z])(.*)$/i', $line, $m)) {
                $rangeText = trim($m[4] ?? '');
                $low = null;
                $high = null;
                if (preg_match('/(\d+(?:\.\d+)?)\s*(?:-|–|to)\s*(\d+(?:\.\d+)?)/i', $rangeText, $rm)) {
                    $low = (float) $rm[1];
                    $high = (float) $rm[2];
                }
                $data['lab_results'][] = [
                    'parameter_name' => trim($m[1]),
                    'parameter_code' => null,
                    'result_value' => $m[2],
                    'unit' => trim($m[3]),
                    'reference_range_text' => $rangeText !== '' ? $rangeText : null,
                    'reference_low' => $low,
                    'reference_high' => $high,
                    'test_date' => $date,
                    'confidence' => 0.6,
                ];
                continue;
            }

            if (preg_match('/^([A-Za-z][A-Za-z0-9\-\s]{2,45}?)\s+(\d+(?:\.\d+)?)\s*(' . $medUnits . ')\b(.*)$/i', $line, $m)) {
                $rest = trim($m[4] ?? '');
                $data['medications'][] = [
                    'medication_name' => trim($m[1]),
                    'current_dosage' => $m[2],
                    'unit' => trim($m[3]),
                    'frequency' => $rest !== '' ? Str::limit($rest, 100, '') : null,
                    'route' => null,
                    'before_after_food' => 'none',
                    'start_date' => $date,
                    'instructions' => null,
                    'confidence' => 0.6,
                ];
                continue;
            }

            if (preg_match('/\b(?:follow[- ]?up|susulan)\b/i', $line)) {
                $data['consultations'][] = [
                    'consultation_date' => $date,
                    'doctor_name' => $data['doctor_name'],
                    'diagnosis' => $this->matchValue($lines, ['diagnosis', 'diagnosa']),
                    'follow_up_recommendations' => Str::limit($line, 500, ''),
                    'confidence' => 0.45,
                ];
            }
        }

        if (mb_strlen(trim($text)) < 20) {
            $data['ambiguous_fields'][] = ['field' => 'document', 'reason' => 'Text is short or unclear; check the original document.'];
        }

        if (empty($data['medications']) && empty($data['lab_results']) && empty($data['conditions'])
            && empty($data['allergies']) && empty($data['vitals']) && empty($data['consultations'])
            && empty($data['admissions']) && empty($data['medical_history']) && empty($data['treatment_records'])) {
            $data['ambiguous_fields'][] = ['field' => 'extraction', 'reason' => 'No structured medical fields were recognised by the local extractor.'];
        }

        return $data;
    }

    protected function matchValue(array $lines, array $labels): ?string
    {
        $labelPattern = implode('|', array_map(fn ($l) => preg_quote($l, '/'), $labels));
        foreach ($lines as $line) {
            if (preg_match('/^(?:' . $labelPattern . ')\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $value = trim($m[1]);
                if ($value !== '' && mb_strlen($value) <= 255) {
                    return $value;
                }
            }
        }

        return null;
    }

    protected function matchDoctor(array $lines): ?string
    {
        foreach ($lines as $line) {
            if (preg_match('/^(?:doctor|doktor|seen by|attending)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                return Str::limit(trim($m[1]), 255, '');
            }
            if (preg_match('/^(Dr\.?\s+[A-Z][A-Za-z.\- ]{2,80})/i', $line, $m)) {
                return trim($m[1]);
            }
        }

        return null;
    }

    protected function findFirstDate(string $text): ?string
    {
        if (preg_match('/\b(\d{4}-\d{1,2}-\d{1,2})\b/', $text, $m)) {
            return $this->parseDate($m[1]);
        }
        if (preg_match('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\b/', $text, $m)) {
            return $this->parseDate($m[1]);
        }
        if (preg_match('/\b(\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{4})\b/i', $text, $m)) {
            return $this->parseDate($m[1]);
        }

        return null;
    }

    protected function parseDate(string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }

        if (preg_match('/\b(\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4})\b/', $value, $m)) {
            $value = $m[1];
        }

        try {
            if (preg_match('/^\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}$/', $value)) {
                $parts = preg_split('/[\/\-]/', $value);
                if ((int) $parts[0] > 12) {
                    return Carbon::createFromDate((int) $parts[2], (int) $parts[1], (int) $parts[0])->toDateString();
                }
            }

            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function keywordScore(string $haystack, array $keywords): int
    {
        $score = 0;
        foreach ($keywords as $keyword) {
            if (str_contains($haystack, $keyword)) {
                $score++;
            }
        }

        return $score;
    }

    protected function estimateTokens(string $text): int
    {
        return max(1, (int) ceil(mb_strlen($text) / 4));
    }
}
