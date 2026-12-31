<?php

/*
| Mapping of patient-scoped clinical models to their timeline representation.
| Each entry: event_type, date field, title field, optional summary field,
| optional reference field used to build the source_reference string.
*/
return [

    'map' => [
        \App\Models\MedicalCondition::class => [
            'event_type' => 'condition',
            'date' => 'diagnosed_date',
            'fallback_date' => 'created_at',
            'title' => 'condition_name',
            'summary' => 'description',
        ],
        \App\Models\MedicalHistory::class => [
            'event_type' => 'medical_history',
            'date' => 'record_date',
            'title' => 'title',
            'summary' => 'description',
        ],
        \App\Models\Allergy::class => [
            'event_type' => 'allergy',
            'date' => 'recorded_date',
            'fallback_date' => 'created_at',
            'title' => 'allergen',
            'summary' => 'reaction',
        ],
        \App\Models\MedicalProcedure::class => [
            'event_type' => 'procedure',
            'date' => 'procedure_date',
            'title' => 'procedure_name',
            'summary' => 'description',
        ],
        \App\Models\HospitalAdmission::class => [
            'event_type' => 'hospital_admission',
            'date' => 'admission_date',
            'title' => 'reason',
            'summary' => 'diagnosis',
        ],
        \App\Models\ConsultationNote::class => [
            'event_type' => 'consultation',
            'date' => 'consultation_date',
            'title' => 'consultation',
            'summary' => 'diagnosis',
        ],
        \App\Models\PatientMedication::class => [
            'event_type' => 'medication',
            'date' => 'start_date',
            'title' => 'medication_name',
            'summary' => 'current_dosage',
        ],
        \App\Models\MedicationHistory::class => [
            'event_type' => 'medication_change',
            'date' => 'effective_date',
            'title' => 'change_type',
            'summary' => 'reason',
            'patient_via' => 'medication.patient_id',
        ],
        \App\Models\Appointment::class => [
            'event_type' => 'appointment',
            'date' => 'appointment_date',
            'title' => 'title',
            'summary' => 'purpose',
        ],
        \App\Models\LabReport::class => [
            'event_type' => 'lab_report',
            'date' => 'report_date',
            'title' => 'laboratory_name',
            'summary' => 'notes',
        ],
        \App\Models\VitalSign::class => [
            'event_type' => 'vital_signs',
            'date' => 'measured_at',
            'title' => 'vital_signs',
            'summary' => 'notes',
        ],
        \App\Models\MedicalDocument::class => [
            'event_type' => 'document',
            'date' => 'document_date',
            'fallback_date' => 'created_at',
            'title' => 'title',
            'summary' => 'description',
        ],
        \App\Models\TreatmentRecord::class => [
            'event_type' => 'treatment',
            'date' => 'treatment_date',
            'title' => 'treatment_name',
            'summary' => 'description',
        ],
        \App\Models\AdverseReaction::class => [
            'event_type' => 'adverse_reaction',
            'date' => 'onset_date',
            'fallback_date' => 'created_at',
            'title' => 'medication_name',
            'summary' => 'reaction',
        ],
    ],

];
