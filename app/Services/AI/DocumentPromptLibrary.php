<?php

namespace App\Services\AI;

/**
 * Separate prompts per document type. Prompts only ask for extraction of facts
 * present in the supplied text and forbid diagnosis, prescribing or guessing.
 */
class DocumentPromptLibrary
{
    public function classification(): string
    {
        return implode("\n", [
            'You classify medical documents for a family medical-records system.',
            'Choose exactly one document_type from: prescription, lab_report, discharge_summary, consultation_note, other.',
            'Definitions:',
            '- prescription: medicine prescriptions, dosage instructions, medication lists from a prescriber.',
            '- lab_report: laboratory or blood test reports with test names, values, units or reference ranges.',
            '- discharge_summary: hospital admission and discharge summaries.',
            '- consultation_note: outpatient/clinic consultation notes, diagnosis, treatment plan and follow-up.',
            '- other: referrals, imaging reports, letters, or documents that do not match the types above.',
            'Use only the provided text and metadata. If unsure, choose other with low confidence.',
            'Do not infer a diagnosis. Return JSON only: {"document_type":"...","confidence":0.0,"reason":"..."}.',
        ]);
    }

    public function extraction(string $documentType): string
    {
        $type = in_array($documentType, DocumentSchemas::DOCUMENT_TYPES, true) ? $documentType : 'other';

        $focus = match ($type) {
            'prescription' => implode("\n", [
                'This is a PRESCRIPTION. Focus on medications with exact medicine name, strength, dosage, unit, route,',
                'frequency, before/after food, duration or end date, prescriber and instructions. Extract allergies,',
                'conditions and follow-up appointments only when explicitly written. Do not create lab results unless listed.',
            ]),
            'lab_report' => implode("\n", [
                'This is a LABORATORY REPORT. Focus on lab_results: parameter_name, parameter_code, result_value, unit,',
                'reference ranges (text, low, high) and test_date. Extract laboratory_name, ordering doctor and patient details.',
                'Extract medications only if the report explicitly lists them. Do not calculate missing reference ranges.',
            ]),
            'discharge_summary' => implode("\n", [
                'This is a DISCHARGE SUMMARY. Focus on admissions: admission_date, discharge_date, ward, reason, diagnosis,',
                'treatment_summary and doctor_name. Also extract conditions, medications with dosage instructions, allergies,',
                'follow-up appointments and consultation/treatment instructions when present. Keep admission and discharge dates exact.',
            ]),
            'consultation_note' => implode("\n", [
                'This is a CONSULTATION NOTE. Focus on consultations: consultation_date, doctor_name, department, symptoms,',
                'diagnosis, treatment_instructions, medication_changes, investigation_instructions and follow_up_recommendations.',
                'Extract treatment_records for treatments performed, medications only when documented, and appointments for follow-up.',
            ]),
            default => implode("\n", [
                'This is an OTHER medical document. Extract only the modules supported by clear evidence in the text:',
                'medical_history, conditions, allergies, medications, lab_results, vitals, admissions, consultations,',
                'treatment_records and appointments. Leave unrelated arrays empty.',
            ]),
        };

        return implode("\n", [
            'You extract medical data from OCR/text of one document for a family-maintained medical record.',
            'STRICT RULES:',
            '- Use only facts in the provided text. Never invent values, dates, units or patient identity.',
            '- Do not diagnose, prescribe, recommend dosages, or alter medication doses.',
            '- Copy medicine names, doses and units exactly as written. Put dosage instructions in frequency/instructions.',
            '- Use null for missing values. Dates must be YYYY-MM-DD when clearly present; otherwise null.',
            '- Put items that are unclear or contradictory in ambiguous_fields with field and reason.',
            '- List important fields that are absent in missing_fields (for example patient_name, document_date).',
            '- Every extracted item must include confidence from 0 to 1. Use lower confidence for unclear scans.',
            '- medical_history is for past history, surgeries and other history; conditions is for diagnoses/conditions.',
            '- Keep consultation notes in consultations and actual treatments in treatment_records.',
            '- Return only a JSON object matching the provided schema. No markdown or commentary.',
            $focus,
        ]);
    }
}
