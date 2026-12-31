<?php

use App\Models\AiExtraction;
use App\Models\AiJob;
use App\Models\AiUsageLog;
use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\DocumentCategory;
use App\Models\DocumentRecordLink;
use App\Models\ExtractionVerification;
use App\Models\HospitalAdmission;
use App\Models\LabReport;
use App\Models\LabResult;
use App\Models\MedicalCondition;
use App\Models\MedicalDocument;
use App\Models\MedicalHistory;
use App\Models\OcrResult;
use App\Models\PatientMedication;
use App\Models\ProcessingError;
use App\Models\TreatmentRecord;
use App\Models\VitalSign;
use App\Services\AI\FakeOcrProvider;
use App\Services\AI\RuleBasedStructuredProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

if (! function_exists('processingTextPdf')) {
    function processingTextPdf(array $pages): string
    {
        $escape = fn (string $text) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        $objects = [];
        $pagesCount = count($pages);
        $kids = [];
        for ($i = 0; $i < $pagesCount; $i++) {
            $kids[] = (4 + $i * 2).' 0 R';
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pagesCount.' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        foreach ($pages as $i => $lines) {
            $pageId = 4 + $i * 2;
            $contentId = 5 + $i * 2;
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $stream = "BT /F1 12 Tf 72 720 Td 16 TL\n";
            foreach ((array) $lines as $line) {
                $stream .= '('.$escape((string) $line).") Tj T*\n";
            }
            $stream .= 'ET';
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $num." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 ".$count."\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size ".$count." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";

        return $pdf;
    }
}

if (! function_exists('uploadProcessingPdf')) {
    function uploadProcessingPdf(array $ctx, string $name, string $content, ?string $title = null): array
    {
        return test()->post('/api/v1/patients/'.$ctx['patient']['id'].'/documents', [
            'title' => $title ?? $name,
            'document_category_id' => DocumentCategory::first()->ulid,
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');
    }
}

function fullDischargeExtraction(): array
{
    return [
        'document_type' => 'discharge_summary',
        'patient_name' => 'Ahmad bin Ali',
        'document_date' => '2026-02-10',
        'hospital' => 'Hospital Kuala Lumpur',
        'clinic' => null,
        'doctor_name' => 'Dr Lim',
        'laboratory_name' => 'Hospital Kuala Lumpur Lab',
        'medical_notes' => null,
        'confidence' => ['overall' => 0.82],
        'missing_fields' => ['doctor_name'],
        'ambiguous_fields' => [['field' => 'medications.0.frequency', 'reason' => 'Handwriting unclear']],
        'medical_history' => [[
            'title' => 'Appendectomy 2010', 'record_type' => 'surgery', 'description' => 'Appendix removed',
            'record_date' => '2010-05-01', 'confidence' => 0.9,
        ]],
        'conditions' => [[
            'condition_name' => 'Type 2 Diabetes Mellitus', 'condition_code' => 'E11.9',
            'description' => 'Poorly controlled diabetes', 'diagnosed_date' => '2020-01-15',
            'status' => 'chronic', 'severity' => 'moderate', 'confidence' => 0.88,
        ]],
        'allergies' => [[
            'allergen' => 'Penicillin', 'category' => 'medication', 'reaction' => 'Rash',
            'severity' => 'moderate', 'recorded_date' => '2020-01-15', 'notes' => 'Reported by patient', 'confidence' => 0.8,
        ]],
        'medications' => [[
            'medication_name' => 'Metformin', 'generic_name' => 'Metformin hydrochloride', 'brand_name' => 'Glucophage',
            'strength' => '500 mg', 'form' => 'tablet', 'current_dosage' => '500', 'unit' => 'mg',
            'route' => 'Oral', 'frequency' => 'Twice daily', 'before_after_food' => 'after',
            'start_date' => '2026-02-01', 'end_date' => null, 'prescriber_name' => 'Dr Lim',
            'instructions' => 'Take with meals', 'confidence' => 0.75,
        ]],
        'lab_results' => [[
            'parameter_name' => 'HbA1c', 'parameter_code' => 'HBA1C', 'result_value' => '7.2', 'unit' => '%',
            'reference_range_text' => '4.0 - 6.0', 'reference_low' => 4.0, 'reference_high' => 6.0,
            'test_date' => '2026-02-10', 'confidence' => 0.91,
        ]],
        'vitals' => [[
            'measured_at' => '2026-02-10', 'systolic' => 138, 'diastolic' => 88, 'heart_rate' => 78,
            'blood_glucose' => 8.2, 'blood_glucose_context' => 'random', 'weight_kg' => 82.5,
            'height_cm' => 170, 'temperature_c' => 36.8, 'spo2' => 97, 'notes' => 'On discharge', 'confidence' => 0.86,
        ]],
        'admissions' => [[
            'admission_date' => '2026-02-08', 'discharge_date' => '2026-02-10', 'ward' => 'Ward 5',
            'reason' => 'Hyperglycaemia', 'diagnosis' => 'Type 2 Diabetes Mellitus',
            'treatment_summary' => 'IV fluids and insulin adjustment', 'doctor_name' => 'Dr Lim', 'confidence' => 0.84,
        ]],
        'consultations' => [[
            'consultation_date' => '2026-02-10', 'department' => 'Endocrinology', 'doctor_name' => 'Dr Lim',
            'symptoms' => 'Thirst and fatigue', 'diagnosis' => 'Type 2 Diabetes Mellitus',
            'treatment_instructions' => 'Continue medication and diet review', 'medication_changes' => 'Metformin continued',
            'investigation_instructions' => 'Repeat HbA1c in 3 months', 'follow_up_recommendations' => 'Clinic review in 4 weeks',
            'additional_notes' => 'Patient education provided', 'confidence' => 0.8,
        ]],
        'treatment_records' => [[
            'treatment_name' => 'Insulin adjustment', 'treatment_date' => '2026-02-09',
            'description' => 'Subcutaneous sliding scale', 'doctor_name' => 'Dr Lim',
            'outcome' => 'Improved glucose control', 'notes' => 'Tolerated well', 'confidence' => 0.78,
        ]],
        'appointments' => [[
            'title' => 'Diabetes follow-up', 'appointment_type' => 'follow_up', 'appointment_date' => '2026-03-10',
            'start_time' => '09:30', 'doctor_name' => 'Dr Lim', 'department' => 'Endocrinology',
            'purpose' => 'Review glucose control', 'preparation_instructions' => 'Fast for 8 hours',
            'required_documents' => ['Referral letter'], 'confidence' => 0.72,
        ]],
    ];
}

beforeEach(function () {
    Storage::fake('local');
    FakeOcrProvider::reset();
    RuleBasedStructuredProvider::resetCalls();
});

it('extracts selectable PDF text locally, skips OCR and selects only relevant pages', function () {
    config([
        'ai.default_provider' => 'template',
        'ai.tasks.classification.provider' => 'template',
        'ai.tasks.extraction_simple.provider' => 'template',
        'ai.tasks.extraction_complex.provider' => 'template',
        'ai.ocr.driver' => 'fake',
        'ai.privacy.allow_external_providers' => false,
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $pdf = processingTextPdf([
        [
            'Patient: Ahmad bin Ali',
            'Hospital: Hospital Kuala Lumpur',
            'Date: 2026-02-10',
            'Diagnosis: Type 2 Diabetes',
            'Allergy: Penicillin',
        ],
        [
            'This page contains general administrative information and no medical data at all.',
        ],
        [
            'Laboratory Report',
            'HbA1c 7.2 % 4.0 - 6.0',
            'Creatinine 95 umol/L 60 - 110',
        ],
    ]);
    $doc = uploadProcessingPdf($ctx, 'labs.pdf', $pdf, 'Lab report');

    $result = $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');

    expect($result['cached'])->toBeFalse();
    expect($result['requires_verification'])->toBeTrue();
    expect($result['job']['status'])->toBe('completed');
    expect($result['job']['document_type'])->toBe('lab_report');
    expect($result['job']['strategy'])->toBe('simple');
    expect($result['job']['page_count'])->toBe(3);
    expect($result['job']['processed_pages']['embedded_text'])->toBe([1, 2, 3]);
    expect($result['job']['processed_pages']['ocr'])->toBe([]);
    expect($result['job']['processed_pages']['selected_for_extraction'])->toBe([1, 3]);
    expect($result['job']['processed_pages']['skipped'])->toBe([2]);

    // No OCR call was made for a PDF with selectable text.
    expect(FakeOcrProvider::$calls)->toHaveCount(0);
    expect(OcrResult::count())->toBe(3);
    expect(OcrResult::where('method', 'embedded_text')->count())->toBe(3);

    $extracted = $result['extraction']['extracted_data'];
    expect($extracted['patient_name'])->toBe('Ahmad bin Ali');
    expect($extracted['document_date'])->toBe('2026-02-10');
    expect($extracted['conditions'][0]['condition_name'])->toBe('Type 2 Diabetes');
    expect($extracted['allergies'][0]['allergen'])->toBe('Penicillin');
    expect($extracted['lab_results'][0]['parameter_name'])->toBe('HbA1c');
    expect($extracted['lab_results'][0]['result_value'])->toBe('7.2');
    expect($result['extraction']['page_references'])->toHaveCount(3);

    // Classification and simple extraction ran with the fast template model and lab prompt/schema.
    $calls = RuleBasedStructuredProvider::$calls;
    expect($calls)->toHaveCount(2);
    expect($calls[0]['operation'])->toBe('classification');
    expect($calls[0]['provider'])->toBe('template');
    expect($calls[1]['operation'])->toBe('extraction');
    expect($calls[1]['model'])->toBe('rule-based-v1');
    expect($calls[1]['system_prompt'])->toContain('LABORATORY REPORT');
    expect($calls[1]['schema_keys'])->toContain('lab_results')->toContain('medical_history')->toContain('appointments');

    expect(AiUsageLog::where('operation', 'classification')->count())->toBe(1);
    expect(AiUsageLog::where('operation', 'extraction')->count())->toBe(1);
});

it('runs OCR only on scanned PDF pages and uses inexpensive models for classification and simple extraction', function () {
    config([
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_simple.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.ocr.driver' => 'fake',
        'ai.fake_ocr_response' => "Patient: Ahmad bin Ali\nDate: 2026-02-11\nPrescription: Metformin 500 mg twice daily",
        'ai.fake_classification' => ['document_type' => 'prescription', 'confidence' => 0.91, 'reason' => 'Prescription layout'],
        'ai.fake_extraction' => [
            'document_type' => 'prescription',
            'patient_name' => 'Ahmad bin Ali',
            'document_date' => '2026-02-11',
            'medications' => [[
                'medication_name' => 'Metformin', 'current_dosage' => '500', 'unit' => 'mg',
                'frequency' => 'Twice daily', 'route' => 'Oral', 'confidence' => 0.9,
            ]],
            'confidence' => 0.85,
        ],
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $pdf = processingTextPdf([
        [
            'Patient: Ahmad bin Ali',
            'Prescription date: 2026-02-11',
            'This page has selectable text and does not need OCR.',
        ],
        [],
        [
            'Clinic review notes and appointment details for the next visit are written on this page.',
        ],
    ]);
    $doc = uploadProcessingPdf($ctx, 'prescription.pdf', $pdf, 'Prescription');

    $result = $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');

    expect($result['job']['processed_pages']['embedded_text'])->toContain(1)->toContain(3);
    expect($result['job']['processed_pages']['ocr'])->toBe([2]);
    expect(FakeOcrProvider::$calls)->toHaveCount(1);
    expect(FakeOcrProvider::$calls[0]['page'])->toBe(2);
    expect($result['job']['document_type'])->toBe('prescription');
    expect($result['job']['strategy'])->toBe('simple');
    expect(OcrResult::where('method', 'ocr')->where('page_number', 2)->count())->toBe(1);
    expect($result['extraction']['extracted_data']['medications'][0]['medication_name'])->toBe('Metformin');
    expect($result['extraction']['confidence']['overall'])->toBe(0.85);

    // Both fast-tier tasks used the fast model; no advanced model was used for a simple document.
    $calls = RuleBasedStructuredProvider::$calls;
    expect($calls)->toHaveCount(2);
    expect($calls[0]['operation'])->toBe('classification');
    expect($calls[0]['model'])->toBe('fake-fast');
    expect($calls[1]['operation'])->toBe('extraction');
    expect($calls[1]['model'])->toBe('fake-fast');
    expect($calls[1]['system_prompt'])->toContain('PRESCRIPTION');
    expect($calls[1]['options']['document_type'])->toBe('prescription');
});

it('auto-creates a private source document for direct image uploads and uses OCR once', function () {
    config([
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.ocr.driver' => 'fake',
        'ai.fake_ocr_response' => "Patient: Ahmad bin Ali\nDischarge summary: admission 2026-02-01",
        'ai.fake_classification' => ['document_type' => 'discharge_summary', 'confidence' => 0.8, 'reason' => 'Image'],
        'ai.fake_extraction' => [
            'document_type' => 'discharge_summary',
            'patient_name' => 'Ahmad bin Ali',
            'document_date' => '2026-02-01',
            'admissions' => [[
                'admission_date' => '2026-02-01', 'reason' => 'Observation', 'diagnosis' => 'Chest pain', 'confidence' => 0.7,
            ]],
            'confidence' => 0.7,
        ],
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');

    $result = $this->post('/api/v1/ai/ocr', [
        'patient_id' => $ctx['patient']['id'],
        'file' => UploadedFile::fake()->createWithContent('scan.jpg', $jpeg),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');

    expect(FakeOcrProvider::$calls)->toHaveCount(1);
    expect(FakeOcrProvider::$calls[0]['page'])->toBe(1);
    expect(MedicalDocument::count())->toBe(1);
    $document = MedicalDocument::with('currentVersion', 'category')->first();
    expect($document->category->slug)->toBe('other-medical-documents');
    expect($document->currentVersion->storage_disk)->toBe('local');
    expect($document->currentVersion->storage_path)->not->toContain('public');
    expect($result['extraction']['document_id'])->toBe($document->ulid);
    expect($result['job']['processed_pages']['ocr'])->toBe([1]);
    expect($result['extraction']['extracted_data']['document_type'])->toBe('discharge_summary');
    expect($result['extraction']['status'])->toBe('pending_verification');
    expect(HospitalAdmission::count())->toBe(0);
});

it('extracts all clinical modules, highlights issues, requires explicit confirmation and links records to the source document', function () {
    config([
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_simple.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.ocr.driver' => 'fake',
        'ai.fake_classification' => ['document_type' => 'discharge_summary', 'confidence' => 0.93, 'reason' => 'Discharge summary keywords'],
        'ai.fake_extraction_by_type' => ['discharge_summary' => fullDischargeExtraction()],
        'ai.privacy.allow_external_providers' => false,
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $pdf = processingTextPdf([
        [
            'Hospital Kuala Lumpur Discharge Summary',
            'Patient: Ahmad bin Ali admitted 2026-02-08 and discharged 2026-02-10.',
            'Diagnosis: Type 2 Diabetes Mellitus. Ward 5.',
        ],
        [
            'Discharge medications and follow-up plan were explained to the patient and family in detail.',
        ],
    ]);
    $doc = uploadProcessingPdf($ctx, 'discharge.pdf', $pdf, 'Discharge summary');

    $result = $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');

    $extraction = $result['extraction'];
    expect($extraction['document_type'])->toBe('discharge_summary');
    expect($extraction['strategy'])->toBe('complex');
    expect($extraction['status'])->toBe('pending_verification');
    expect($extraction['confidence']['overall'])->toBe(0.82);
    expect($extraction['missing_fields'])->toContain('doctor_name');
    expect($extraction['ambiguous_fields'][0]['field'])->toBe('medications.0.frequency');
    expect($extraction['extracted_data']['patient_name_matches'])->toBeTrue();
    expect($extraction['extracted_data']['requires_patient_confirmation'])->toBeFalse();

    // Complex document uses the advanced tier, discharge prompt and full schema.
    $calls = RuleBasedStructuredProvider::$calls;
    expect($calls)->toHaveCount(2);
    expect($calls[0]['model'])->toBe('fake-fast');
    expect($calls[1]['model'])->toBe('fake-advanced');
    expect($calls[1]['system_prompt'])->toContain('DISCHARGE SUMMARY');
    expect($calls[1]['schema_keys'])->toContain('admissions')->toContain('vitals')->toContain('treatment_records')->toContain('appointments');

    // No medical records exist before confirmation.
    expect(MedicalCondition::count())->toBe(0);
    expect(PatientMedication::count())->toBe(0);

    // Explicit confirmation flag is enforced when supplied as false.
    $this->postJson('/api/v1/ai/extractions/'.$extraction['id'].'/verify', [
        'confirm_review' => false,
        'confirm_patient_match' => true,
    ], bearer($ctx['token']))->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_review']]);
    expect(MedicalCondition::count())->toBe(0);

    $editable = $extraction['extracted_data'];
    $payload = array_merge($editable, [
        'confirm_review' => true,
        'confirm_patient_match' => true,
        'document_date' => '2026-02-10',
        'document_type' => 'discharge_summary',
        'hospital' => 'Hospital Kuala Lumpur',
        'doctor_name' => 'Dr Lim',
        'medications' => [[
            ...$editable['medications'][0],
            // Simulate a user edit before saving.
            'frequency' => 'Twice daily after meals',
        ]],
    ]);

    $verified = $this->postJson('/api/v1/ai/extractions/'.$extraction['id'].'/verify', $payload, bearer($ctx['token']))
        ->assertOk()->json('data');

    expect($verified['status'])->toBe('verified');
    expect($verified['applied_records']['lab_report'])->not->toBeEmpty();
    expect($verified['applied_records']['conditions'])->toHaveCount(1);
    expect($verified['applied_records']['allergies'])->toHaveCount(1);
    expect($verified['applied_records']['medications'])->toHaveCount(1);
    expect($verified['applied_records']['vitals'])->toHaveCount(1);
    expect($verified['applied_records']['admissions'])->toHaveCount(1);
    expect($verified['applied_records']['consultations'])->toHaveCount(1);
    expect($verified['applied_records']['treatment_records'])->toHaveCount(1);
    expect($verified['applied_records']['appointments'])->toHaveCount(1);

    // Records exist, keep the edited value, remain unverified, and carry the source document.
    $document = MedicalDocument::where('ulid', $doc['id'])->firstOrFail();
    $med = PatientMedication::firstOrFail();
    expect($med->frequency)->toBe('Twice daily after meals');
    expect($med->prescription_source)->toBe('document');
    expect((int) $med->prescription_document_id)->toBe($document->id);
    expect((int) $med->activeDosage->supporting_document_id)->toBe($document->id);

    $history = MedicalHistory::firstOrFail();
    expect($history->title)->toBe('Appendectomy 2010');
    expect($history->source)->toBe('document');
    expect((int) $history->supporting_document_id)->toBe($document->id);
    expect($history->verification_status)->toBe('unverified');

    $condition = MedicalCondition::firstOrFail();
    expect($condition->condition_name)->toBe('Type 2 Diabetes Mellitus');
    expect((int) $condition->supporting_document_id)->toBe($document->id);
    expect($condition->verification_status)->toBe('unverified');

    $allergy = Allergy::firstOrFail();
    expect($allergy->allergen)->toBe('Penicillin');
    expect((int) $allergy->supporting_document_id)->toBe($document->id);

    $report = LabReport::with('results')->firstOrFail();
    expect((int) $report->document_id)->toBe($document->id);
    expect($report->verification_status)->toBe('unverified');
    expect($report->results[0]->flag)->toBe('high');
    expect(LabResult::count())->toBe(1);

    $vital = VitalSign::firstOrFail();
    expect((float) $vital->systolic)->toBe(138.0);
    expect($vital->source)->toBe('document');
    expect((int) $vital->supporting_document_id)->toBe($document->id);

    $admission = HospitalAdmission::firstOrFail();
    expect($admission->reason)->toBe('Hyperglycaemia');
    expect((int) $admission->supporting_document_id)->toBe($document->id);

    $consultation = ConsultationNote::firstOrFail();
    expect($consultation->department)->toBe('Endocrinology');
    expect((int) $consultation->supporting_document_id)->toBe($document->id);

    $treatment = TreatmentRecord::firstOrFail();
    expect($treatment->treatment_name)->toBe('Insulin adjustment');
    expect((int) $treatment->supporting_document_id)->toBe($document->id);

    $appointment = Appointment::firstOrFail();
    expect($appointment->title)->toBe('Diabetes follow-up');
    expect($appointment->required_documents)->toBe(['Referral letter']);
    expect((int) $appointment->supporting_document_id)->toBe($document->id);

    // Verification and traceability rows.
    $verification = ExtractionVerification::firstOrFail();
    expect($verification->decision)->toBe('verified');
    expect($verification->applied_records['lab_report'])->not->toBeEmpty();
    expect(DocumentRecordLink::count())->toBe(11);
    expect(DocumentRecordLink::where('record_type', 'patient_medication')->count())->toBe(1);
    expect(DocumentRecordLink::where('record_type', 'lab_result')->count())->toBe(1);
    expect(DocumentRecordLink::where('ai_extraction_id', AiExtraction::where('ulid', $extraction['id'])->value('id'))->count())->toBe(11);

    // Traceability endpoints.
    $records = $this->getJson('/api/v1/documents/'.$doc['id'].'/records', bearer($ctx['token']))
        ->assertOk()->json('data');
    expect($records['record_links'])->toHaveCount(11);
    expect(collect($records['record_links'])->pluck('record_type')->all())
        ->toContain('lab_report')->toContain('allergy')->toContain('appointment');
    $medLink = collect($records['record_links'])->firstWhere('record_type', 'patient_medication');
    expect($medLink['module'])->toBe('#/medications');
    expect($medLink['label'])->toContain('Metformin');
    expect($medLink['ai_extraction_id'])->toBe($extraction['id']);

    $processing = $this->getJson('/api/v1/documents/'.$doc['id'].'/processing', bearer($ctx['token']))
        ->assertOk()->json('data');
    expect($processing['jobs'])->toHaveCount(1);
    expect($processing['ocr_results'])->toHaveCount(2);
    expect($processing['extractions'])->toHaveCount(1);
    expect($processing['extractions'][0]['verifications'])->toHaveCount(1);
    expect($processing['record_links'])->toHaveCount(11);

    $showExtraction = $this->getJson('/api/v1/ai/extractions/'.$extraction['id'], bearer($ctx['token']))
        ->assertOk()->json('data');
    expect($showExtraction['verifications'])->toHaveCount(1);
    expect($showExtraction['document']['id'])->toBe($doc['id']);

    $showDocument = $this->getJson('/api/v1/documents/'.$doc['id'], bearer($ctx['token']))->assertOk()->json('data');
    expect($showDocument['processing_summary']['jobs'])->toBe(1);
    expect($showDocument['processing_summary']['linked_records'])->toBe(11);
    expect($showDocument['record_links'])->toHaveCount(11);

    // Usage dashboard shows tracked usage and costs.
    $usage = $this->getJson('/api/v1/ai/usage?patient_id='.$ctx['patient']['id'], bearer($ctx['token']))
        ->assertOk()->json('data');
    expect($usage['totals']['total_tokens'])->toBeGreaterThan(0);
    expect($usage['totals']['completed_jobs'])->toBe(1);
    expect($usage['by_provider'])->not->toBeEmpty();
    expect($usage['recent_usage'])->not->toBeEmpty();

    $options = $this->getJson('/api/v1/ai/options', bearer($ctx['token']))->assertOk()->json('data');
    expect($options['providers']['openai']['approved'])->toBeFalse();
    expect(json_encode($options))->not->toContain('api_key');

    // Audit trail records document access, processing and verification.
    expect(DB::table('audit_logs')->where('action', 'ai.ocr_completed')->count())->toBe(1);
    expect(DB::table('audit_logs')->where('action', 'ai_extraction.verified')->count())->toBe(1);
    expect(DB::table('audit_logs')->where('action', 'medical_document.records_viewed')->count())->toBe(1);
    expect(DB::table('audit_logs')->where('action', 'ai.usage_viewed')->count())->toBe(1);

    // Outsiders cannot read traceability, processing data, usage or apply extraction.
    $outsider = createFamilyWithPatient('Other Patient');
    $this->getJson('/api/v1/documents/'.$doc['id'].'/records', bearer($outsider['token']))->assertStatus(403);
    $this->getJson('/api/v1/documents/'.$doc['id'].'/processing', bearer($outsider['token']))->assertStatus(403);
    $this->getJson('/api/v1/ai/usage?patient_id='.$ctx['patient']['id'], bearer($outsider['token']))->assertStatus(403);
    $this->getJson('/api/v1/ai/extractions/'.$extraction['id'], bearer($outsider['token']))->assertStatus(403);

    // A viewer can read but cannot apply extraction.
    $viewer = addMember($ctx['family']['id'], $ctx['token']);
    grantAccess($ctx['patient']['id'], $ctx['token'], $viewer['user']['id'], 'viewer');
    $this->getJson('/api/v1/documents/'.$doc['id'].'/records', bearer($viewer['token']))->assertOk();
    $this->postJson('/api/v1/ai/extractions/'.$result['extraction']['id'].'/verify', [], bearer($viewer['token']))->assertStatus(403);
    $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($viewer['token']))->assertStatus(403);
});

it('reuses cached extraction results and detects duplicate documents within the same patient', function () {
    config([
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_simple.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.ocr.driver' => 'fake',
        'ai.fake_classification' => ['document_type' => 'lab_report', 'confidence' => 0.9, 'reason' => 'Lab'],
        'ai.fake_extraction' => [
            'document_type' => 'lab_report',
            'patient_name' => 'Ahmad bin Ali',
            'document_date' => '2026-02-10',
            'lab_results' => [[
                'parameter_name' => 'HbA1c', 'result_value' => '7.2', 'unit' => '%',
                'reference_low' => 4.0, 'reference_high' => 6.0, 'confidence' => 0.9,
            ]],
            'confidence' => 0.9,
        ],
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $pdf = processingTextPdf([[
        'Laboratory Report for Ahmad bin Ali dated 2026-02-10 with HbA1c result 7.2 percent.',
    ]]);
    $doc1 = uploadProcessingPdf($ctx, 'labs.pdf', $pdf, 'Lab report 1');

    $first = $this->postJson('/api/v1/documents/'.$doc1['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');
    expect($first['cached'])->toBeFalse();
    expect($first['duplicate_document_id'])->toBeNull();
    expect(RuleBasedStructuredProvider::$calls)->toHaveCount(2);
    $jobId1 = $first['job']['id'];
    $extractionId1 = $first['extraction']['id'];

    // Second run on the same document version is served from cache with no new AI calls.
    $second = $this->postJson('/api/v1/documents/'.$doc1['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');
    expect($second['cached'])->toBeTrue();
    expect($second['job']['cached'])->toBeTrue();
    expect($second['extraction']['id'])->toBe($extractionId1);
    expect(RuleBasedStructuredProvider::$calls)->toHaveCount(2);
    expect(AiUsageLog::where('operation', 'cache_hit')->count())->toBe(1);
    expect((float) AiJob::where('ulid', $second['job']['id'])->value('actual_cost'))->toBe(0.0);
    expect(AiJob::count())->toBe(2);

    // Direct upload of the same content creates a private document, detects the duplicate and reuses the extraction.
    $third = $this->post('/api/v1/ai/ocr', [
        'patient_id' => $ctx['patient']['id'],
        'file' => UploadedFile::fake()->createWithContent('labs-copy.pdf', $pdf),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');
    expect($third['cached'])->toBeTrue();
    expect($third['duplicate_document_id'])->toBe($doc1['id']);
    expect($third['extraction']['extracted_data']['duplicate_of_document_id'])->toBe($doc1['id']);
    expect($third['extraction']['cached'])->toBeTrue();
    expect($third['extraction']['document_id'])->not->toBe($doc1['id']);
    expect(MedicalDocument::count())->toBe(2);
    expect(RuleBasedStructuredProvider::$calls)->toHaveCount(2);
    expect(AiExtraction::count())->toBe(2);
    expect($jobId1)->not->toBe($second['job']['id']);

    // Another patient's identical document is neither a duplicate nor cached.
    $otherPatient = $this->postJson('/api/v1/patients', [
        'family_id' => $ctx['family']['id'],
        'full_name' => 'Siti binti Ali',
        'date_of_birth' => '1965-03-01',
        'gender' => 'female',
    ], bearer($ctx['token']))->assertCreated()->json('data');
    $other = $this->post('/api/v1/ai/ocr', [
        'patient_id' => $otherPatient['id'],
        'file' => UploadedFile::fake()->createWithContent('labs-other.pdf', $pdf),
    ], bearer($ctx['token']) + ['Accept' => 'application/json'])->assertCreated()->json('data');
    expect($other['cached'])->toBeFalse();
    expect($other['duplicate_document_id'])->toBeNull();
    expect(RuleBasedStructuredProvider::$calls)->toHaveCount(4);
});

it('enforces per-document limits and exposes retry for failed jobs', function () {
    config([
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_simple.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.ocr.driver' => 'fake',
        'ai.fake_ocr_response' => "Patient: Ahmad bin Ali\nDate: 2026-02-12\nClinic prescription review note.",
        'ai.fake_classification' => ['document_type' => 'other', 'confidence' => 0.5, 'reason' => 'Test'],
        'ai.fake_extraction' => [
            'document_type' => 'other', 'patient_name' => 'Ahmad bin Ali', 'document_date' => '2026-02-12',
            'confidence' => 0.5,
        ],
        'ai.limits.max_images_per_document' => 1,
        'ai.limits.max_pages_per_document' => 25,
        'ai.limits.max_tokens_per_document' => 30000,
        'ai.limits.max_cost_per_document_usd' => 10.0,
        'ai.limits.max_attempts' => 3,
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');

    // Scanned pages over the per-document image limit fail before any OCR call.
    $twoScanned = processingTextPdf([[], []]);
    $doc = uploadProcessingPdf($ctx, 'scans.pdf', $twoScanned, 'Scans');
    $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertStatus(422)
        ->assertJsonPath('errors.ai.0', __('api.messages.ai_limit_max_images', ['limit' => 1]));
    expect(FakeOcrProvider::$calls)->toHaveCount(0);
    $failed = AiJob::latest('id')->firstOrFail();
    expect($failed->status)->toBe('failed');
    expect($failed->error_code)->toBe('max_images_exceeded');
    expect($failed->retryable)->toBeFalse();
    expect(ProcessingError::where('error_code', 'max_images_exceeded')->count())->toBe(1);

    // Page count limit.
    config(['ai.limits.max_pages_per_document' => 1]);
    $twoPages = processingTextPdf([
        ['Laboratory report for Ahmad bin Ali with selectable text on page one.'],
        ['Laboratory report page two with selectable text and results.'],
    ]);
    $doc2 = uploadProcessingPdf($ctx, 'pages.pdf', $twoPages, 'Pages');
    $this->postJson('/api/v1/documents/'.$doc2['id'].'/ocr', [], bearer($ctx['token']))
        ->assertStatus(422)
        ->assertJsonPath('errors.ai.0', __('api.messages.ai_limit_max_pages', ['limit' => 1]));

    // Token limit stops classification before calling a provider.
    config(['ai.limits.max_pages_per_document' => 25, 'ai.limits.max_tokens_per_document' => 10]);
    RuleBasedStructuredProvider::resetCalls();
    $doc3 = uploadProcessingPdf($ctx, 'tokens.pdf', $twoPages, 'Tokens');
    $response = $this->postJson('/api/v1/documents/'.$doc3['id'].'/ocr', [], bearer($ctx['token']))
        ->assertStatus(422);
    expect($response->json('errors.ai.0'))->toContain('token limit');
    expect(RuleBasedStructuredProvider::$calls)->toHaveCount(0);
    $tokenFailed = AiJob::where('document_id', MedicalDocument::where('ulid', $doc3['id'])->value('id'))->firstOrFail();
    expect($tokenFailed->error_code)->toBe('token_limit_exceeded');

    // A retry of a completed job is rejected.
    config(['ai.limits.max_tokens_per_document' => 30000]);
    $doc4 = uploadProcessingPdf($ctx, 'ok.pdf', processingTextPdf([
        ['Prescription for Ahmad bin Ali: Metformin 500 mg twice daily for diabetes.'],
    ]), 'OK');
    $ok = $this->postJson('/api/v1/documents/'.$doc4['id'].'/ocr', [], bearer($ctx['token']))
        ->assertCreated()->json('data');
    $this->postJson('/api/v1/ai/jobs/'.$ok['job']['id'].'/retry', [], bearer($ctx['token']))
        ->assertStatus(422)
        ->assertJsonPath('errors.job.0', __('api.messages.ai_retry_only_failed'));
});

it('retries a failed job with a new attempt and resolves earlier processing errors on success', function () {
    config([
        'ai.default_provider' => 'fake',
        'ai.tasks.classification.provider' => 'fake',
        'ai.tasks.extraction_simple.provider' => 'fake',
        'ai.tasks.extraction_complex.provider' => 'fake',
        'ai.ocr.driver' => 'fake',
        'ai.fake_classification' => ['document_type' => 'other', 'confidence' => 0.5, 'reason' => 'Retry test'],
        'ai.fake_extraction' => [
            'document_type' => 'other', 'patient_name' => 'Ahmad bin Ali', 'document_date' => '2026-02-13',
            'confidence' => 0.5,
        ],
        'ai.limits.max_attempts' => 3,
        'ai.limits.max_pages_per_document' => 25,
        'ai.limits.max_images_per_document' => 1,
        'ai.fake_ocr_response' => "Patient: Ahmad bin Ali\nDate: 2026-02-13\nClinic review note for retry.",
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $doc = uploadProcessingPdf($ctx, 'retry.pdf', processingTextPdf([[], []]), 'Retry scan');

    $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertStatus(422)
        ->assertJsonPath('errors.ai.0', __('api.messages.ai_limit_max_images', ['limit' => 1]));

    $first = AiJob::latest('id')->firstOrFail();
    expect($first->status)->toBe('failed');
    expect($first->error_code)->toBe('max_images_exceeded');
    expect(ProcessingError::where('ai_job_id', $first->id)->count())->toBe(1);
    expect(FakeOcrProvider::$calls)->toHaveCount(0);

    // Still failing on attempt 2 creates a child job with incremented attempt.
    $this->postJson('/api/v1/ai/jobs/'.$first['ulid'].'/retry', [], bearer($ctx['token']))->assertStatus(422);
    $second = AiJob::latest('id')->firstOrFail();
    expect($second->id)->not->toBe($first->id);
    expect($second->attempt)->toBe(2);
    expect($second->status)->toBe('failed');
    expect($second->parent_job_id)->toBe($first->id);

    // Allow the images, then retry attempt 2 successfully as attempt 3.
    config(['ai.limits.max_images_per_document' => 10]);
    $retried = $this->postJson('/api/v1/ai/jobs/'.$second->ulid.'/retry', [], bearer($ctx['token']))
        ->assertCreated()->json('data');
    expect($retried['job']['attempt'])->toBe(3);
    expect($retried['job']['status'])->toBe('completed');
    expect($retried['extraction']['status'])->toBe('pending_verification');
    expect($retried['requires_verification'])->toBeTrue();
    expect(FakeOcrProvider::$calls)->toHaveCount(2);

    $resolved = ProcessingError::where('ai_job_id', $second->id)->firstOrFail();
    expect($resolved->resolved_at)->not->toBeNull();
    expect(DB::table('audit_logs')->where('action', 'ai.ocr_completed')->count())->toBe(1);
});

it('blocks external AI providers by default and requires explicit approval', function () {
    config([
        'ai.default_provider' => 'openai',
        'ai.providers.openai.api_key' => 'test-key-not-used',
        'ai.providers.openai.base_url' => 'http://127.0.0.1:9/never-called',
        'ai.tasks.classification.provider' => 'openai',
        'ai.tasks.extraction_simple.provider' => 'openai',
        'ai.tasks.extraction_complex.provider' => 'openai',
        'ai.privacy.allow_external_providers' => false,
        'ai.privacy.approved_external_providers' => [],
        'ai.ocr.driver' => 'fake',
    ]);
    $ctx = createFamilyWithPatient('Ahmad bin Ali');
    $pdf = processingTextPdf([
        ['Laboratory report for Ahmad bin Ali dated 2026-02-14 with HbA1c 7.1 percent result.'],
    ]);
    $doc = uploadProcessingPdf($ctx, 'labs.pdf', $pdf, 'Lab report');

    $response = $this->postJson('/api/v1/documents/'.$doc['id'].'/ocr', [], bearer($ctx['token']))
        ->assertStatus(422);
    expect($response->json('errors.ai.0'))->toContain('blocked');
    $job = AiJob::latest('id')->firstOrFail();
    expect($job->status)->toBe('failed');
    expect(AiUsageLog::count())->toBe(0);

    $options = $this->getJson('/api/v1/ai/options', bearer($ctx['token']))->assertOk()->json('data');
    expect($options['external_ai_allowed'])->toBeFalse();
    expect($options['providers']['openai']['approved'])->toBeFalse();
    expect($options['providers']['template']['approved'])->toBeTrue();

    // Approving only a different provider still blocks OpenAI; approving OpenAI marks it allowed.
    config([
        'ai.privacy.allow_external_providers' => true,
        'ai.privacy.approved_external_providers' => ['anthropic'],
    ]);
    $options2 = $this->getJson('/api/v1/ai/options', bearer($ctx['token']))->assertOk()->json('data');
    expect($options2['external_ai_allowed'])->toBeTrue();
    expect($options2['providers']['openai']['approved'])->toBeFalse();
    expect($options2['providers']['anthropic']['approved'])->toBeTrue();

    config(['ai.privacy.approved_external_providers' => ['openai']]);
    $options3 = $this->getJson('/api/v1/ai/options', bearer($ctx['token']))->assertOk()->json('data');
    expect($options3['providers']['openai']['approved'])->toBeTrue();
});
