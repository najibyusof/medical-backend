<?php

namespace App\Services\AI;

/**
 * Predefined JSON schemas used for classification and extraction. All external
 * providers receive the same schema and must return structured JSON only.
 */
class DocumentSchemas
{
    public const SCHEMA_VERSION = '2026-12-v1';

    public const DOCUMENT_TYPES = ['prescription', 'lab_report', 'discharge_summary', 'consultation_note', 'other'];

    public function classification(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'document_type' => ['type' => 'string', 'enum' => self::DOCUMENT_TYPES],
                'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                'reason' => ['type' => 'string'],
            ],
            'required' => ['document_type', 'confidence'],
        ];
    }

    public function extraction(?string $documentType = null): array
    {
        $nullableString = ['type' => ['string', 'null']];
        $date = ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD'];
        $confidence = ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 1];

        $record = fn (array $properties, array $required = []) => [
            'type' => 'object',
            'properties' => $properties + ['confidence' => $confidence],
            'required' => $required,
        ];

        $properties = [
            'document_type' => ['type' => 'string', 'enum' => self::DOCUMENT_TYPES],
            'patient_name' => $nullableString,
            'document_date' => $date,
            'hospital' => $nullableString,
            'clinic' => $nullableString,
            'doctor_name' => $nullableString,
            'laboratory_name' => $nullableString,
            'confidence' => ['type' => ['number', 'object', 'null']],
            'missing_fields' => ['type' => 'array', 'items' => ['type' => 'string']],
            'ambiguous_fields' => [
                'type' => 'array',
                'items' => [
                    'type' => ['string', 'object'],
                ],
            ],
            'medical_notes' => $nullableString,
            'medical_history' => [
                'type' => 'array',
                'items' => $record([
                    'title' => ['type' => 'string'],
                    'description' => $nullableString,
                    'record_type' => ['type' => ['string', 'null']],
                    'record_date' => $date,
                ], ['title']),
            ],
            'conditions' => [
                'type' => 'array',
                'items' => $record([
                    'condition_name' => ['type' => 'string'],
                    'condition_code' => $nullableString,
                    'description' => $nullableString,
                    'diagnosed_date' => $date,
                    'status' => ['type' => ['string', 'null'], 'enum' => ['active', 'chronic', 'resolved', null]],
                    'severity' => ['type' => ['string', 'null'], 'enum' => ['mild', 'moderate', 'severe', null]],
                ], ['condition_name']),
            ],
            'allergies' => [
                'type' => 'array',
                'items' => $record([
                    'allergen' => ['type' => 'string'],
                    'category' => ['type' => ['string', 'null'], 'enum' => ['medication', 'food', 'environmental', 'other', null]],
                    'reaction' => $nullableString,
                    'severity' => ['type' => ['string', 'null'], 'enum' => ['mild', 'moderate', 'severe', null]],
                    'recorded_date' => $date,
                    'notes' => $nullableString,
                ], ['allergen']),
            ],
            'medications' => [
                'type' => 'array',
                'items' => $record([
                    'medication_name' => ['type' => 'string'],
                    'generic_name' => $nullableString,
                    'brand_name' => $nullableString,
                    'strength' => $nullableString,
                    'form' => $nullableString,
                    'current_dosage' => $nullableString,
                    'unit' => $nullableString,
                    'route' => $nullableString,
                    'frequency' => $nullableString,
                    'before_after_food' => ['type' => ['string', 'null'], 'enum' => ['before', 'after', 'with', 'none', null]],
                    'start_date' => $date,
                    'end_date' => $date,
                    'prescriber_name' => $nullableString,
                    'instructions' => $nullableString,
                ], ['medication_name']),
            ],
            'lab_results' => [
                'type' => 'array',
                'items' => $record([
                    'parameter_name' => ['type' => 'string'],
                    'parameter_code' => $nullableString,
                    'result_value' => ['type' => 'string'],
                    'unit' => $nullableString,
                    'reference_range_text' => $nullableString,
                    'reference_low' => ['type' => ['number', 'null']],
                    'reference_high' => ['type' => ['number', 'null']],
                    'test_date' => $date,
                ], ['parameter_name', 'result_value']),
            ],
            'vitals' => [
                'type' => 'array',
                'items' => $record([
                    'measured_at' => $nullableString,
                    'systolic' => ['type' => ['number', 'integer', 'null']],
                    'diastolic' => ['type' => ['number', 'integer', 'null']],
                    'heart_rate' => ['type' => ['number', 'integer', 'null']],
                    'blood_glucose' => ['type' => ['number', 'null']],
                    'blood_glucose_context' => $nullableString,
                    'weight_kg' => ['type' => ['number', 'null']],
                    'height_cm' => ['type' => ['number', 'null']],
                    'temperature_c' => ['type' => ['number', 'null']],
                    'spo2' => ['type' => ['number', 'null']],
                    'notes' => $nullableString,
                ]),
            ],
            'admissions' => [
                'type' => 'array',
                'items' => $record([
                    'admission_date' => $date,
                    'discharge_date' => $date,
                    'ward' => $nullableString,
                    'reason' => $nullableString,
                    'diagnosis' => $nullableString,
                    'treatment_summary' => $nullableString,
                    'doctor_name' => $nullableString,
                ]),
            ],
            'consultations' => [
                'type' => 'array',
                'items' => $record([
                    'consultation_date' => $date,
                    'department' => $nullableString,
                    'doctor_name' => $nullableString,
                    'symptoms' => $nullableString,
                    'diagnosis' => $nullableString,
                    'treatment_instructions' => $nullableString,
                    'medication_changes' => $nullableString,
                    'investigation_instructions' => $nullableString,
                    'follow_up_recommendations' => $nullableString,
                    'additional_notes' => $nullableString,
                ]),
            ],
            'treatment_records' => [
                'type' => 'array',
                'items' => $record([
                    'treatment_name' => ['type' => 'string'],
                    'treatment_date' => $date,
                    'description' => $nullableString,
                    'doctor_name' => $nullableString,
                    'outcome' => $nullableString,
                    'notes' => $nullableString,
                ], ['treatment_name']),
            ],
            'appointments' => [
                'type' => 'array',
                'items' => $record([
                    'title' => $nullableString,
                    'appointment_type' => ['type' => ['string', 'null'], 'enum' => ['hospital', 'clinic', 'specialist', 'blood_test', 'physiotherapy', 'procedure', 'follow_up', 'other', null]],
                    'appointment_date' => $date,
                    'start_time' => $nullableString,
                    'doctor_name' => $nullableString,
                    'department' => $nullableString,
                    'purpose' => $nullableString,
                    'preparation_instructions' => $nullableString,
                    'required_documents' => ['type' => 'array', 'items' => ['type' => 'string']],
                ]),
            ],
        ];

        return [
            'type' => 'object',
            'additionalProperties' => true,
            'properties' => $properties,
            'required' => ['document_type'],
        ];
    }
}
