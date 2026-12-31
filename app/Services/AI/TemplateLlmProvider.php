<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\LlmProvider;

/**
 * Deterministic local "LLM" that builds outputs only from supplied database facts.
 * No external service is called and no clinical facts are invented.
 */
class TemplateLlmProvider implements LlmProvider
{
    public function name(): string
    {
        return 'template';
    }

    public function generate(string $task, array $input): array
    {
        return match ($task) {
            'summary' => $this->summary($input),
            'comparison' => $this->comparison($input),
            'doctor_questions' => $this->questions($input),
            default => [
                'provider' => $this->name(),
                'model' => 'rule-based-v1',
                'content' => 'Unsupported AI task.',
                'structured' => [],
            ],
        };
    }

    protected function summary(array $input): array
    {
        $patient = $input['patient'] ?? [];
        $conditions = $input['conditions'] ?? [];
        $medications = $input['medications'] ?? [];
        $changes = $input['medication_changes'] ?? [];
        $labs = $input['lab_results'] ?? [];
        $vitals = $input['vitals'] ?? [];
        $appointments = $input['appointments'] ?? [];
        $consultations = $input['consultations'] ?? [];
        $admissions = $input['admissions'] ?? [];

        $lines = [];
        $lines[] = 'AI Health Summary (generated '.now()->toDateTimeString().')';
        $lines[] = 'Patient: '.($patient['name'] ?? '-').' ('.($patient['code'] ?? '-').')';
        $lines[] = '';

        $lines[] = 'Current conditions:';
        if (empty($conditions)) {
            $lines[] = '- None recorded.';
        } else {
            foreach ($conditions as $c) {
                $lines[] = sprintf('- %s [%s, %s, %s] (ref %s)', $c['name'], $c['status'], $c['source'], $c['verification'], $c['reference']);
            }
        }

        $lines[] = '';
        $lines[] = 'Current medications:';
        if (empty($medications)) {
            $lines[] = '- None recorded.';
        } else {
            foreach ($medications as $m) {
                $lines[] = sprintf('- %s %s %s, %s, since %s (ref %s)', $m['name'], $m['dosage'] ?? '', $m['unit'] ?? '', $m['frequency'] ?? '-', $m['start_date'] ?? '-', $m['reference']);
            }
        }

        if (! empty($changes)) {
            $lines[] = '';
            $lines[] = 'Recent medication changes:';
            foreach ($changes as $ch) {
                $lines[] = sprintf('- %s on %s: %s (ref %s)', $ch['medication'] ?? '-', $ch['effective_date'] ?? '-', $ch['change_type'], $ch['reference'] ?? '-');
            }
        }

        $lines[] = '';
        $lines[] = 'Latest laboratory results:';
        if (empty($labs)) {
            $lines[] = '- None recorded.';
        } else {
            foreach ($labs as $l) {
                $flag = in_array($l['flag'] ?? 'unknown', ['low', 'high', 'abnormal'], true) ? ' [FLAGGED: '.$l['flag'].']' : '';
                $lines[] = sprintf('- %s %s: %s %s (ref %s)%s on %s (ref %s)', $l['name'], '', $l['value'], $l['unit'] ?? '', $l['reference'] ?? '-', $flag, $l['date'] ?? '-', $l['reference_id']);
            }
        }

        $lines[] = '';
        $lines[] = 'Recent vital signs:';
        if (empty($vitals)) {
            $lines[] = '- None recorded.';
        } else {
            foreach ($vitals as $v) {
                $parts = [];
                if (! empty($v['bp'])) {
                    $parts[] = 'BP '.$v['bp'].' mmHg';
                }
                if (! empty($v['heart_rate'])) {
                    $parts[] = 'HR '.$v['heart_rate'].' bpm';
                }
                if (! empty($v['blood_glucose'])) {
                    $parts[] = 'Glucose '.$v['blood_glucose'];
                }
                if (! empty($v['weight_kg'])) {
                    $parts[] = 'Weight '.$v['weight_kg'].' kg';
                }
                if (! empty($v['spo2'])) {
                    $parts[] = 'SpO2 '.$v['spo2'].'%';
                }
                $lines[] = sprintf('- %s: %s (ref %s)', $v['date'] ?? '-', implode(', ', $parts) ?: '-', $v['reference']);
            }
        }

        $lines[] = '';
        $lines[] = 'Upcoming / recent appointments:';
        if (empty($appointments)) {
            $lines[] = '- None recorded.';
        } else {
            foreach ($appointments as $a) {
                $lines[] = sprintf('- %s: %s (%s) at %s (ref %s)', $a['date'] ?? '-', $a['title'] ?? '-', $a['status'] ?? '-', $a['location'] ?? '-', $a['reference']);
            }
        }

        if (! empty($admissions)) {
            $lines[] = '';
            $lines[] = 'Hospital admissions:';
            foreach ($admissions as $ad) {
                $lines[] = sprintf('- %s to %s: %s (ref %s)', $ad['admission_date'] ?? '-', $ad['discharge_date'] ?? 'ongoing', $ad['reason'] ?? '-', $ad['reference']);
            }
        }

        if (! empty($consultations)) {
            $lines[] = '';
            $lines[] = 'Recent consultations:';
            foreach ($consultations as $c) {
                $lines[] = sprintf('- %s: %s (ref %s)', $c['date'] ?? '-', $c['diagnosis'] ?? $c['symptoms'] ?? '-', $c['reference']);
            }
        }

        $lines[] = '';
        $lines[] = 'Note: '.config('ai.disclaimer');

        return [
            'provider' => $this->name(),
            'model' => 'rule-based-v1',
            'content' => implode("\n", $lines),
            'structured' => [
                'sections' => [
                    'conditions' => $conditions,
                    'medications' => $medications,
                    'medication_changes' => $changes,
                    'lab_results' => $labs,
                    'vitals' => $vitals,
                    'appointments' => $appointments,
                    'admissions' => $admissions,
                    'consultations' => $consultations,
                ],
                'generated_at' => now()->toIso8601String(),
            ],
        ];
    }

    protected function comparison(array $input): array
    {
        $comparison = $input['comparison'] ?? [];
        $series = $comparison['series'] ?? [];
        $observations = [];

        foreach ($series as $s) {
            $param = $s['parameter'] ?? 'Parameter';
            if (empty($s['unit_compatible'])) {
                $observations[] = sprintf('%s: results use different units (%s). Values are not converted, so no trend is reported.', $param, implode(', ', $s['units'] ?? []));
                continue;
            }

            if (! empty($s['trend'])) {
                $t = $s['trend'];
                $observations[] = sprintf('%s: %d results from %s to %s in %s. First %s, latest %s (%s %s).', $param, $s['count'] ?? count($s['points'] ?? []), $t['first_date'] ?? '-', $t['last_date'] ?? '-', implode(', ', $s['units'] ?? []) ?: 'no unit', $t['first_value'], $t['last_value'], $t['direction'], abs($t['change']));
            } else {
                $observations[] = sprintf('%s: %d results. Not enough comparable numeric data to describe a trend.', $param, $s['count'] ?? 0);
            }

            $flagged = array_values(array_filter($s['points'] ?? [], fn ($p) => in_array($p['flag'] ?? 'unknown', ['low', 'high', 'abnormal'], true)));
            if ($flagged) {
                $observations[] = sprintf('%s: %d result(s) outside their recorded reference range (informational only).', $param, count($flagged));
            }

            if (! empty($s['notes'])) {
                foreach ($s['notes'] as $note) {
                    $observations[] = $param.': '.$note;
                }
            }
        }

        $content = empty($observations)
            ? 'No matching laboratory results were found for the selected parameters.'
            : implode("\n", $observations);

        $content .= "\n\nNote: ".config('ai.disclaimer');

        return [
            'provider' => $this->name(),
            'model' => 'rule-based-v1',
            'content' => $content,
            'structured' => [
                'observations' => $observations,
                'disclaimer' => config('ai.disclaimer'),
            ],
        ];
    }

    protected function questions(array $input): array
    {
        $questions = [];
        $push = function (string $question, string $reason, string $sourceType, ?string $reference) use (&$questions) {
            $questions[] = [
                'question' => $question,
                'reason' => $reason,
                'source_type' => $sourceType,
                'source_reference' => $reference,
            ];
        };

        foreach (($input['conditions'] ?? []) as $c) {
            $push(sprintf('Is my current treatment for %s still appropriate, and what changes should I watch for?', $c['name']), 'Active condition on record', 'condition', $c['reference'] ?? null);
        }

        foreach (($input['medications'] ?? []) as $m) {
            $push(sprintf('Is %s %s still the right dose, and are there side effects or interactions I should watch for?', $m['name'], trim(($m['dosage'] ?? '').' '.($m['unit'] ?? ''))), 'Current medication on record', 'patient_medication', $m['reference'] ?? null);
        }

        foreach (($input['flagged_labs'] ?? []) as $l) {
            $push(sprintf('My %s result was %s %s on %s (reference %s). What does this mean, and should it be repeated?', $l['name'], $l['value'], $l['unit'] ?? '', $l['date'] ?? '-', $l['reference'] ?? '-'), 'Laboratory result flagged outside the recorded reference range', 'lab_result', $l['reference_id'] ?? null);
        }

        foreach (($input['consultations'] ?? []) as $c) {
            if (! empty($c['follow_up'])) {
                $push(sprintf('What follow-up is needed after the consultation on %s, where "%s" was recommended?', $c['date'] ?? '-', $c['follow_up']), 'Follow-up instruction recorded in consultation note', 'consultation', $c['reference'] ?? null);
            }
        }

        foreach (($input['symptoms'] ?? []) as $s) {
            $push(sprintf('The family noted "%s" on %s. What could cause this and how should it be monitored?', $s['description'] ?? '-', $s['date'] ?? '-'), 'Family-reported symptom/observation', 'medical_history', $s['reference'] ?? null);
        }

        if (empty($questions)) {
            $push('What routine health screenings are recommended for my age and medical history?', 'General preventive care question', 'patient', $input['patient']['id'] ?? null);
        }

        return [
            'provider' => $this->name(),
            'model' => 'rule-based-v1',
            'content' => collect($questions)->pluck('question')->implode("\n"),
            'structured' => [
                'questions' => $questions,
                'notice' => __('api.labels.suggested_questions_notice'),
                'disclaimer' => config('ai.disclaimer'),
            ],
        ];
    }
}
