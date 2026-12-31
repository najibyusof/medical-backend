<?php

namespace App\Services\AI;

/**
 * Validates and normalizes provider JSON against the predefined extraction
 * schema. Invalid values become null and are reported as ambiguous; missing
 * fields are collected for the verification screen.
 */
class StructuredOutputValidator
{
    public function validate(array $raw, array $schema, string $documentType): array
    {
        $missing = [];
        $ambiguous = [];

        $data = $this->normalize($raw, $schema, '', $missing, $ambiguous);

        if (! is_array($data)) {
            $data = [];
        }

        if (! in_array($data['document_type'] ?? null, DocumentSchemas::DOCUMENT_TYPES, true)) {
            if (! empty($data['document_type'])) {
                $ambiguous[] = ['field' => 'document_type', 'reason' => 'Unknown document type returned by AI.'];
            }
            $data['document_type'] = in_array($documentType, DocumentSchemas::DOCUMENT_TYPES, true) ? $documentType : 'other';
        }

        $moduleKeys = ['medical_history', 'conditions', 'allergies', 'medications', 'lab_results', 'vitals', 'admissions', 'consultations', 'treatment_records', 'appointments'];
        foreach ($moduleKeys as $key) {
            if (! isset($data[$key]) || ! is_array($data[$key])) {
                $data[$key] = [];
            }
        }

        foreach (['patient_name', 'document_date', 'hospital', 'clinic', 'doctor_name', 'laboratory_name', 'medical_notes'] as $key) {
            if (! array_key_exists($key, $data)) {
                $data[$key] = null;
            }
        }

        // Normalize AI-supplied missing and ambiguous field lists.
        $rawMissing = is_array($raw['missing_fields'] ?? null) ? $raw['missing_fields'] : [];
        foreach ($rawMissing as $field) {
            if (is_string($field) && trim($field) !== '') {
                $missing[] = trim($field);
            }
        }

        $rawAmbiguous = is_array($raw['ambiguous_fields'] ?? null) ? $raw['ambiguous_fields'] : [];
        foreach ($rawAmbiguous as $item) {
            if (is_string($item) && trim($item) !== '') {
                $ambiguous[] = ['field' => trim($item), 'reason' => 'Reported as unclear by AI.'];
            } elseif (is_array($item)) {
                $field = trim((string) ($item['field'] ?? ''));
                $reason = trim((string) ($item['reason'] ?? 'Reported as unclear by AI.'));
                if ($field !== '' || $reason !== '') {
                    $ambiguous[] = ['field' => $field ?: 'document', 'reason' => $reason];
                }
            }
        }

        foreach (['patient_name', 'document_date'] as $essential) {
            if (empty($data[$essential])) {
                $missing[] = $essential;
            }
        }

        $missing = array_values(array_unique($missing));
        $ambiguous = $this->uniqueAmbiguous($ambiguous);

        $confidence = $this->buildConfidence($raw, $data, $moduleKeys);

        $data['missing_fields'] = $missing;
        $data['ambiguous_fields'] = $ambiguous;
        $data['confidence'] = $confidence;

        return [
            'data' => $data,
            'missing_fields' => $missing,
            'ambiguous_fields' => $ambiguous,
            'confidence' => $confidence,
        ];
    }

    protected function normalize(mixed $value, array $schema, string $path, array &$missing, array &$ambiguous): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = $schema['type'] ?? null;
        $types = is_array($type) ? $type : ($type ? [$type] : []);

        if (in_array('object', $types, true) || isset($schema['properties'])) {
            if (! is_array($value)) {
                $ambiguous[] = ['field' => $path ?: 'document', 'reason' => 'Expected an object.'];
                return null;
            }

            $result = [];
            $properties = $schema['properties'] ?? [];
            foreach ($properties as $key => $propSchema) {
                $childPath = $path === '' ? $key : $path.'.'.$key;
                if (! array_key_exists($key, $value) || $value[$key] === null || $value[$key] === '') {
                    $result[$key] = in_array('array', (array) ($propSchema['type'] ?? []), true) || ($propSchema['type'] ?? null) === 'array' ? [] : null;
                    continue;
                }
                $result[$key] = $this->normalize($value[$key], $propSchema, $childPath, $missing, $ambiguous);
            }

            return $result;
        }

        if (in_array('array', $types, true)) {
            if (! is_array($value)) {
                if ($value !== '' && $value !== null) {
                    $ambiguous[] = ['field' => $path ?: 'document', 'reason' => 'Expected a list.'];
                }
                return [];
            }

            if (! array_is_list($value)) {
                $value = array_values($value);
            }

            $items = [];
            $itemSchema = $schema['items'] ?? ['type' => 'string'];
            foreach ($value as $idx => $item) {
                $itemPath = $path.'.'.$idx;
                $normalized = $this->normalize($item, $itemSchema, $itemPath, $missing, $ambiguous);
                if ($normalized === null) {
                    continue;
                }
                if (is_array($normalized) && isset($itemSchema['required']) && is_array($itemSchema['required'])) {
                    $hasRequired = true;
                    foreach ($itemSchema['required'] as $requiredKey) {
                        $val = $normalized[$requiredKey] ?? null;
                        if ($val === null || $val === '' || $val === []) {
                            $hasRequired = false;
                            $ambiguous[] = ['field' => $itemPath.'.'.$requiredKey, 'reason' => 'Required value is missing; item was not kept.'];
                            break;
                        }
                    }
                    if (! $hasRequired) {
                        continue;
                    }
                }
                $items[] = $normalized;
            }

            return $items;
        }

        if (in_array('number', $types, true) || in_array('integer', $types, true)) {
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_numeric($value)) {
                $ambiguous[] = ['field' => $path ?: 'document', 'reason' => 'Expected a number, got: '.mb_substr((string) $value, 0, 80)];
                return null;
            }
            $number = (float) $value;
            if (isset($schema['minimum']) && $number < $schema['minimum']) {
                $number = (float) $schema['minimum'];
            }
            if (isset($schema['maximum']) && $number > $schema['maximum']) {
                $number = (float) $schema['maximum'];
            }

            return in_array('integer', $types, true) && ! in_array('number', $types, true) ? (int) round($number) : $number;
        }

        if (in_array('string', $types, true)) {
            if (is_array($value) || is_object($value)) {
                $ambiguous[] = ['field' => $path ?: 'document', 'reason' => 'Expected text.'];
                return null;
            }
            $text = trim((string) $value);
            if ($text === '') {
                return null;
            }
            if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($text, $schema['enum'], true)) {
                $normalized = strtolower(str_replace([' ', '-'], '_', $text));
                if (in_array($normalized, $schema['enum'], true)) {
                    return $normalized;
                }
                $ambiguous[] = ['field' => $path ?: 'document', 'reason' => 'Value not in allowed list: '.mb_substr($text, 0, 80)];
                return in_array(null, $schema['enum'], true) ? null : null;
            }

            return $text;
        }

        return is_scalar($value) ? trim((string) $value) : null;
    }

    protected function buildConfidence(array $raw, array $data, array $moduleKeys): array
    {
        $rawConfidence = $raw['confidence'] ?? null;
        $overall = null;
        if (is_numeric($rawConfidence)) {
            $overall = (float) $rawConfidence;
        } elseif (is_array($rawConfidence)) {
            if (isset($rawConfidence['overall']) && is_numeric($rawConfidence['overall'])) {
                $overall = (float) $rawConfidence['overall'];
            } elseif (isset($rawConfidence['fields']) && is_array($rawConfidence['fields'])) {
                $values = array_filter($rawConfidence['fields'], 'is_numeric');
                if ($values) {
                    $overall = array_sum($values) / count($values);
                }
            }
        }

        $byField = [];
        $confidenceValues = [];
        foreach ($moduleKeys as $key) {
            $items = is_array($data[$key] ?? null) ? $data[$key] : [];
            $itemConfidences = [];
            foreach ($items as $item) {
                if (is_array($item) && isset($item['confidence']) && is_numeric($item['confidence'])) {
                    $conf = max(0.0, min(1.0, (float) $item['confidence']));
                    $itemConfidences[] = $conf;
                    $confidenceValues[] = $conf;
                }
            }
            $byField[$key] = $itemConfidences ? round(array_sum($itemConfidences) / count($itemConfidences), 4) : null;
        }

        if ($overall === null) {
            $overall = $confidenceValues ? array_sum($confidenceValues) / count($confidenceValues) : 0.5;
        }
        $overall = max(0.0, min(1.0, (float) $overall));

        return [
            'overall' => round($overall, 4),
            'by_field' => $byField,
        ];
    }

    protected function uniqueAmbiguous(array $items): array
    {
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            $key = ($item['field'] ?? '').'|'.($item['reason'] ?? '');
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = ['field' => (string) ($item['field'] ?? 'document'), 'reason' => (string) ($item['reason'] ?? '')];
            }
        }

        return $out;
    }
}
