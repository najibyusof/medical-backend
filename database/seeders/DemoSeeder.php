<?php

namespace Database\Seeders;

use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\DocumentCategory;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\LabReport;
use App\Models\LabTestCatalog;
use App\Models\MedicalCondition;
use App\Models\MedicalDocument;
use App\Models\MedicalHistory;
use App\Models\Patient;
use App\Models\PatientAccess;
use App\Models\PatientMedication;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\ClinicalRecordService;
use App\Services\DocumentService;
use App\Services\FamilyService;
use App\Services\LabService;
use App\Services\MedicationService;
use App\Services\PatientAccessService;
use App\Services\PatientService;
use App\Services\VitalSignService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Local preview data for trying the web and mobile apps.
 *
 * This seeder is NOT part of DatabaseSeeder and refuses to run outside the
 * local/testing environments. All names, contacts and clinical values are
 * fictitious. Never use it with real patient information.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'DemoPass123!';

    public const FAMILY_NAME = 'Demo Family';

    public const ACCOUNTS = [
        'owner' => 'owner@demo.test',
        'editor' => 'editor@demo.test',
        'viewer' => 'viewer@demo.test',
        'admin' => 'admin@demo.test',
    ];

    public function run(): void
    {
        $this->guardEnvironment();

        $this->call([
            RolePermissionSeeder::class,
            DocumentCategorySeeder::class,
            LabCatalogSeeder::class,
            ClinicalReferenceRangeSeeder::class,
            SystemSettingSeeder::class,
        ]);

        $users = $this->seedUsers();

        $families = app(FamilyService::class);
        $access = app(PatientAccessService::class);

        $family = Family::where('owner_id', $users['owner']->id)
            ->where('name', self::FAMILY_NAME)
            ->first();

        if (! $family) {
            $family = $families->create($users['owner'], [
                'name' => self::FAMILY_NAME,
                'description' => 'Local preview family. All data is fictitious.',
                'timezone' => 'Asia/Kuala_Lumpur',
            ]);
        }

        $this->ensureMember($family, $users['editor'], $users['owner'], $families, $access);
        $this->ensureMember($family, $users['viewer'], $users['owner'], $families, $access);

        $patientService = app(PatientService::class);

        $adult = Patient::where('family_id', $family->id)->where('full_name', 'Aisyah binti Rahman')->first();
        if (! $adult) {
            $adult = $patientService->create($users['owner'], [
                'family_id' => $family->ulid,
                'full_name' => 'Aisyah binti Rahman',
                'date_of_birth' => '1972-04-18',
                'gender' => 'female',
                'blood_group' => 'A+',
                'height_cm' => 158,
                'weight_kg' => 67.5,
                'known_allergies' => 'Penicillin (rash)',
                'medical_notes' => 'Fictitious demo record for local preview.',
            ]);
        }

        $child = Patient::where('family_id', $family->id)->where('full_name', 'Amir bin Rahman')->first();
        if (! $child) {
            $child = $patientService->create($users['owner'], [
                'family_id' => $family->ulid,
                'full_name' => 'Amir bin Rahman',
                'date_of_birth' => '2015-07-09',
                'gender' => 'male',
                'blood_group' => 'B+',
                'height_cm' => 140,
                'weight_kg' => 34,
                'known_allergies' => 'House dust mites (wheeze)',
                'medical_notes' => 'Fictitious demo record for local preview.',
            ]);
        }

        // The owner has implicit admin access. Explicit grants are for editor and viewer.
        $this->ensureAccess($adult, $users['owner'], $users['editor'], 'editor', $access);
        $this->ensureAccess($child, $users['owner'], $users['editor'], 'editor', $access);
        $this->ensureAccess($adult, $users['owner'], $users['viewer'], 'viewer', $access);

        $this->seedAdultRecords($adult, $users['owner']);
        $this->seedChildRecords($child, $users['owner']);

        $this->printSummary();
    }

    /**
     * Return the refusal message for the given environment, or null when the
     * environment is allowed (local or testing).
     */
    public static function environmentError(string $environment): ?string
    {
        if (in_array($environment, ['local', 'testing'], true)) {
            return null;
        }

        return 'DemoSeeder is for local preview only. It will not run when APP_ENV is "'.$environment.'".';
    }

    protected function guardEnvironment(): void
    {
        $error = self::environmentError((string) app()->environment());

        if ($error !== null) {
            throw new RuntimeException($error);
        }
    }

    /**
     * @return array{owner: User, editor: User, viewer: User, admin: User}
     */
    protected function seedUsers(): array
    {
        $definitions = [
            'owner' => ['name' => 'Demo Owner', 'email' => self::ACCOUNTS['owner']],
            'editor' => ['name' => 'Demo Editor', 'email' => self::ACCOUNTS['editor']],
            'viewer' => ['name' => 'Demo Viewer', 'email' => self::ACCOUNTS['viewer']],
            'admin' => ['name' => 'Demo Platform Admin', 'email' => self::ACCOUNTS['admin']],
        ];

        $users = [];

        foreach ($definitions as $key => $data) {
            $user = User::firstOrNew(['email' => $data['email']]);
            $user->fill([
                'name' => $data['name'],
                'locale' => 'en',
                'status' => 'active',
                'suspended_at' => null,
                'suspension_reason' => null,
            ]);
            $user->password = self::PASSWORD;
            $user->email_verified_at = $user->email_verified_at ?? now();
            $user->save();
            $users[$key] = $user;
        }

        $users['admin']->syncRoles(['platform_admin']);

        return $users;
    }

    protected function ensureMember(
        Family $family,
        User $user,
        User $owner,
        FamilyService $families,
        PatientAccessService $access,
    ): void {
        if ($access->membership($user, $family->id)) {
            $families->syncFamilyRole($user);

            return;
        }

        // Clear stale pending invitations so the seeder can always be re-run.
        FamilyInvitation::where('family_id', $family->id)
            ->where('email', $user->email)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $invite = $families->invite($family, $owner, $user->email, 'member');
        $families->acceptInvitation($user, $invite['token']);
    }

    protected function ensureAccess(Patient $patient, User $actor, User $target, string $role, PatientAccessService $access): void
    {
        $exists = PatientAccess::where('patient_id', $patient->id)
            ->where('user_id', $target->id)
            ->whereNull('revoked_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();

        if ($exists) {
            return;
        }

        $access->grant($patient, $actor, $target->ulid, $role, null, 'Demo preview access');
    }

    protected function seedAdultRecords(Patient $patient, User $actor): void
    {
        $records = app(ClinicalRecordService::class);
        $medications = app(MedicationService::class);
        $labs = app(LabService::class);
        $vitals = app(VitalSignService::class);

        if (! MedicalCondition::where('patient_id', $patient->id)->where('condition_name', 'Type 2 diabetes mellitus')->exists()) {
            $condition = $records->create(MedicalCondition::class, $patient, [
                'condition_name' => 'Type 2 diabetes mellitus',
                'condition_code' => 'E11',
                'description' => 'Diagnosed after routine screening. Managed with metformin, diet and exercise.',
                'diagnosed_date' => '2019-06-12',
                'status' => 'chronic',
                'severity' => 'moderate',
                'source' => 'clinician',
            ], $actor);
            $records->verify($condition, $actor);
        }

        if (! MedicalCondition::where('patient_id', $patient->id)->where('condition_name', 'Hypertension')->exists()) {
            $condition = $records->create(MedicalCondition::class, $patient, [
                'condition_name' => 'Hypertension',
                'condition_code' => 'I10',
                'description' => 'Controlled with amlodipine and home blood pressure monitoring.',
                'diagnosed_date' => '2017-03-02',
                'status' => 'active',
                'severity' => 'mild',
                'source' => 'clinician',
            ], $actor);
            $records->verify($condition, $actor);
        }

        if (! MedicalCondition::where('patient_id', $patient->id)->where('condition_name', 'Hyperlipidaemia')->exists()) {
            // Left unverified so the verify and reject actions can be tried.
            $records->create(MedicalCondition::class, $patient, [
                'condition_name' => 'Hyperlipidaemia',
                'condition_code' => 'E78.5',
                'description' => 'Self-reported from an annual screening result. Awaiting clinician confirmation.',
                'diagnosed_date' => now()->subMonths(4)->toDateString(),
                'status' => 'active',
                'severity' => 'mild',
                'source' => 'family',
            ], $actor);
        }

        if (! Allergy::where('patient_id', $patient->id)->where('allergen', 'Penicillin')->exists()) {
            $allergy = $records->create(Allergy::class, $patient, [
                'allergen' => 'Penicillin',
                'category' => 'medication',
                'reaction' => 'Generalised rash',
                'severity' => 'moderate',
                'recorded_date' => '2010-05-01',
                'source' => 'clinician',
                'notes' => 'Avoid amoxicillin and other penicillins.',
            ], $actor);
            $records->verify($allergy, $actor);
        }

        if (! MedicalHistory::where('patient_id', $patient->id)->where('title', 'Appendectomy')->exists()) {
            $records->create(MedicalHistory::class, $patient, [
                'record_type' => 'surgery',
                'title' => 'Appendectomy',
                'description' => 'Open appendectomy. Recovered without complications.',
                'record_date' => '1996-08-20',
                'source' => 'family',
            ], $actor);
        }

        if (! PatientMedication::where('patient_id', $patient->id)->where('medication_name', 'Metformin')->exists()) {
            $metformin = $medications->create($patient, $actor, [
                'medication_name' => 'Metformin',
                'generic_name' => 'Metformin hydrochloride',
                'strength' => '500 mg',
                'form' => 'Tablet',
                'current_dosage' => '500',
                'unit' => 'mg',
                'route' => 'Oral',
                'frequency' => 'Twice daily',
                'before_after_food' => 'after',
                'start_date' => '2019-07-01',
                'status' => 'active',
                'prescriber_name' => 'Dr. Lim Wei Ming',
                'prescription_source' => 'clinic',
                'notes' => 'Take with meals to reduce stomach upset.',
            ]);

            $medications->change($metformin, $actor, [
                'dosage' => '1000',
                'unit' => 'mg',
                'route' => 'Oral',
                'frequency' => 'Twice daily',
                'effective_date' => now()->subMonths(8)->toDateString(),
                'reason' => 'Dose increased after HbA1c review',
                'prescriber_name' => 'Dr. Lim Wei Ming',
            ]);

            $medications->addSchedule($metformin, $actor, [
                'time_of_day' => '08:00',
                'dose_amount' => '1 tablet',
                'instructions' => 'After breakfast',
            ]);
            $medications->addSchedule($metformin, $actor, [
                'time_of_day' => '20:00',
                'dose_amount' => '1 tablet',
                'instructions' => 'After dinner',
            ]);
        }

        if (! PatientMedication::where('patient_id', $patient->id)->where('medication_name', 'Amlodipine')->exists()) {
            $medications->create($patient, $actor, [
                'medication_name' => 'Amlodipine',
                'generic_name' => 'Amlodipine besilate',
                'strength' => '5 mg',
                'form' => 'Tablet',
                'current_dosage' => '5',
                'unit' => 'mg',
                'route' => 'Oral',
                'frequency' => 'Once daily',
                'before_after_food' => 'none',
                'start_date' => '2017-04-01',
                'status' => 'active',
                'prescriber_name' => 'Dr. Lim Wei Ming',
                'prescription_source' => 'clinic',
                'notes' => 'Monitor blood pressure at home twice a week.',
            ]);
        }

        if (! PatientMedication::where('patient_id', $patient->id)->where('medication_name', 'Atorvastatin')->exists()) {
            $medications->create($patient, $actor, [
                'medication_name' => 'Atorvastatin',
                'generic_name' => 'Atorvastatin calcium',
                'strength' => '20 mg',
                'form' => 'Tablet',
                'current_dosage' => '20',
                'unit' => 'mg',
                'route' => 'Oral',
                'frequency' => 'Once daily at night',
                'before_after_food' => 'none',
                'start_date' => '2023-01-15',
                'status' => 'active',
                'prescriber_name' => 'Dr. Lim Wei Ming',
                'prescription_source' => 'clinic',
            ]);
        }

        if (! Appointment::where('patient_id', $patient->id)->where('title', 'Diabetes follow-up')->exists()) {
            $records->create(Appointment::class, $patient, [
                'title' => 'Diabetes follow-up',
                'appointment_type' => 'specialist',
                'appointment_date' => now()->addDays(10)->toDateString(),
                'start_time' => '09:30',
                'end_time' => '10:00',
                'department' => 'Endocrinology',
                'doctor_name' => 'Dr. Lim Wei Ming',
                'purpose' => 'Review HbA1c result and current medication.',
                'preparation_instructions' => 'Bring your glucose meter log and previous laboratory report.',
                'required_documents' => ['Previous laboratory report', 'Medication list'],
                'status' => 'scheduled',
            ], $actor);
        }

        if (! Appointment::where('patient_id', $patient->id)->where('title', 'Annual health screening')->exists()) {
            $records->create(Appointment::class, $patient, [
                'title' => 'Annual health screening',
                'appointment_type' => 'clinic',
                'appointment_date' => now()->subMonths(3)->toDateString(),
                'start_time' => '08:30',
                'end_time' => '09:15',
                'department' => 'General Medicine',
                'doctor_name' => 'Dr. Lim Wei Ming',
                'purpose' => 'Annual health screening.',
                'status' => 'completed',
                'consultation_notes' => 'Blood pressure above target. Medication adherence reviewed.',
                'follow_up_instructions' => 'Repeat lipid profile in 6 months.',
            ], $actor);
        }

        if (! ConsultationNote::where('patient_id', $patient->id)->exists()) {
            // Consultation notes have no verification column, so verify() is not used here.
            $records->create(ConsultationNote::class, $patient, [
                'consultation_date' => now()->subMonths(3)->toDateString(),
                'department' => 'Endocrinology',
                'doctor_name' => 'Dr. Lim Wei Ming',
                'symptoms' => 'No polyuria or polydipsia. Occasional tiredness in the afternoon.',
                'diagnosis' => 'Type 2 diabetes mellitus with improving glycaemic control.',
                'treatment_instructions' => 'Continue metformin 1000 mg twice daily. Reduce refined carbohydrate intake.',
                'medication_changes' => 'None at this visit.',
                'investigation_instructions' => 'Repeat HbA1c and lipid profile in 3 months.',
                'follow_up_recommendations' => 'Clinic review in 3 months.',
            ], $actor);
        }

        if (! LabReport::where('patient_id', $patient->id)->where('lab_number', 'DEMO-LAB-001')->exists()) {
            $labs->createReport($patient, $actor, [
                'laboratory_name' => 'Klinik Demo Laboratory',
                'report_date' => now()->subMonths(6)->toDateString(),
                'lab_number' => 'DEMO-LAB-001',
                'ordering_doctor' => 'Dr. Lim Wei Ming',
                'notes' => 'Fictitious demo report. Fasting sample.',
                'results' => $this->labResults([
                    'HBA1C' => '8.1',
                    'GLU_FASTING' => '9.2',
                    'CREAT' => '88',
                    'CHOL' => '5.9',
                ]),
            ]);
        }

        if (! LabReport::where('patient_id', $patient->id)->where('lab_number', 'DEMO-LAB-002')->exists()) {
            $labs->createReport($patient, $actor, [
                'laboratory_name' => 'Klinik Demo Laboratory',
                'report_date' => now()->subMonths(3)->toDateString(),
                'lab_number' => 'DEMO-LAB-002',
                'ordering_doctor' => 'Dr. Lim Wei Ming',
                'notes' => 'Fictitious demo report. Improved control compared with the previous result.',
                'results' => $this->labResults([
                    'HBA1C' => '7.2',
                    'GLU_FASTING' => '7.4',
                    'CREAT' => '91',
                    'CHOL' => '5.4',
                ]),
            ]);
        }

        if (! VitalSign::where('patient_id', $patient->id)->exists()) {
            $vitals->record($patient, $actor, [
                'measured_at' => now()->subMonths(6)->setTime(8, 30)->toDateTimeString(),
                'systolic' => 148,
                'diastolic' => 92,
                'heart_rate' => 82,
                'blood_glucose' => 8.9,
                'blood_glucose_context' => 'fasting',
                'weight_kg' => 70.2,
                'height_cm' => 158,
                'source' => 'clinic',
                'notes' => 'Demo reading: clinic review.',
            ]);

            $vitals->record($patient, $actor, [
                'measured_at' => now()->subMonths(3)->setTime(8, 40)->toDateTimeString(),
                'systolic' => 138,
                'diastolic' => 86,
                'heart_rate' => 78,
                'blood_glucose' => 7.4,
                'blood_glucose_context' => 'fasting',
                'weight_kg' => 68.8,
                'height_cm' => 158,
                'source' => 'clinic',
                'notes' => 'Demo reading: annual screening.',
            ]);

            $vitals->record($patient, $actor, [
                'measured_at' => now()->subDays(5)->setTime(7, 50)->toDateTimeString(),
                'systolic' => 128,
                'diastolic' => 82,
                'heart_rate' => 74,
                'blood_glucose' => 6.8,
                'blood_glucose_context' => 'fasting',
                'weight_kg' => 67.5,
                'height_cm' => 158,
                'source' => 'manual',
                'notes' => 'Demo reading: home glucose meter before breakfast.',
            ]);
        }

        $category = DocumentCategory::where('slug', 'blood-test-reports')->first();

        if ($category && ! MedicalDocument::where('patient_id', $patient->id)->where('title', 'Blood test report - HbA1c and lipid profile')->exists()) {
            $this->seedLabDocument($patient, $actor, $category);
        }
    }

    protected function seedChildRecords(Patient $patient, User $actor): void
    {
        $records = app(ClinicalRecordService::class);
        $medications = app(MedicationService::class);
        $vitals = app(VitalSignService::class);

        if (! MedicalCondition::where('patient_id', $patient->id)->where('condition_name', 'Mild persistent asthma')->exists()) {
            $condition = $records->create(MedicalCondition::class, $patient, [
                'condition_name' => 'Mild persistent asthma',
                'condition_code' => 'J45.30',
                'description' => 'Triggered by dust and exercise. Reliever inhaler used as needed.',
                'diagnosed_date' => '2021-09-14',
                'status' => 'active',
                'severity' => 'mild',
                'source' => 'clinician',
            ], $actor);
            $records->verify($condition, $actor);
        }

        if (! Allergy::where('patient_id', $patient->id)->where('allergen', 'House dust mites')->exists()) {
            $allergy = $records->create(Allergy::class, $patient, [
                'allergen' => 'House dust mites',
                'category' => 'environmental',
                'reaction' => 'Wheeze and sneezing',
                'severity' => 'mild',
                'recorded_date' => '2021-09-14',
                'source' => 'clinician',
                'notes' => 'Avoid dusty areas and wash bedding weekly in hot water.',
            ], $actor);
            $records->verify($allergy, $actor);
        }

        if (! PatientMedication::where('patient_id', $patient->id)->where('medication_name', 'Salbutamol inhaler')->exists()) {
            $medications->create($patient, $actor, [
                'medication_name' => 'Salbutamol inhaler',
                'generic_name' => 'Salbutamol',
                'strength' => '100 mcg/dose',
                'form' => 'Inhaler',
                'current_dosage' => '2',
                'unit' => 'puffs',
                'route' => 'Inhaled',
                'frequency' => 'As needed',
                'before_after_food' => 'none',
                'start_date' => '2021-09-14',
                'status' => 'active',
                'prescriber_name' => 'Dr. Nurul Huda',
                'prescription_source' => 'clinic',
                'notes' => 'Use 2 puffs when wheezing or before exercise. Seek care if needed more than 4 times a day.',
            ]);
        }

        if (! Appointment::where('patient_id', $patient->id)->where('title', 'Asthma review')->exists()) {
            $records->create(Appointment::class, $patient, [
                'title' => 'Asthma review',
                'appointment_type' => 'clinic',
                'appointment_date' => now()->addDays(21)->toDateString(),
                'start_time' => '14:00',
                'end_time' => '14:30',
                'department' => 'Paediatrics',
                'doctor_name' => 'Dr. Nurul Huda',
                'purpose' => 'Asthma control review.',
                'preparation_instructions' => 'Bring the reliever inhaler and symptom diary.',
                'status' => 'scheduled',
            ], $actor);
        }

        if (! VitalSign::where('patient_id', $patient->id)->exists()) {
            $vitals->record($patient, $actor, [
                'measured_at' => now()->subDays(12)->setTime(16, 0)->toDateTimeString(),
                'heart_rate' => 92,
                'temperature_c' => 36.8,
                'spo2' => 98,
                'weight_kg' => 34,
                'height_cm' => 140,
                'source' => 'clinic',
                'notes' => 'Demo reading: well child review.',
            ]);
        }
    }

    /**
     * Build lab result rows by catalog code. Units and ranges use the seeded catalog.
     *
     * @param  array<string, string>  $values
     * @return array<int, array<string, mixed>>
     */
    protected function labResults(array $values): array
    {
        $rows = [];

        foreach ($values as $code => $value) {
            $catalog = LabTestCatalog::where('code', $code)->first();
            $row = [
                'parameter_name' => $catalog?->name ?? $code,
                'parameter_code' => $code,
                'result_value' => $value,
            ];

            if ($catalog) {
                // The lab catalog table has no ULID column; LabService accepts its numeric id.
                $row['lab_test_catalog_id'] = $catalog->id;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    protected function seedLabDocument(Patient $patient, User $actor, DocumentCategory $category): void
    {
        $html = view('reports.demo-lab-report', [
            'patientName' => $patient->full_name,
            'reportDate' => now()->subMonths(3)->format('d M Y'),
            'rows' => [
                ['HbA1c', '7.2 %', '4.0 - 5.6'],
                ['Fasting glucose', '7.4 mmol/L', '3.9 - 6.1'],
                ['Creatinine', '91 umol/L', '62 - 106'],
                ['Total cholesterol', '5.4 mmol/L', '< 5.2'],
            ],
        ])->render();

        $pdf = Pdf::loadHTML($html)->setPaper('a4')->output();
        $tmp = tempnam(sys_get_temp_dir(), 'mfh-demo');

        if ($tmp === false) {
            throw new RuntimeException('Could not create a temporary file for the demo document.');
        }

        file_put_contents($tmp, $pdf);

        try {
            $file = new UploadedFile($tmp, 'demo-blood-test-report.pdf', 'application/pdf', null, true);

            app(DocumentService::class)->create($patient, $actor, [
                'title' => 'Blood test report - HbA1c and lipid profile',
                'document_category_id' => $category->ulid,
                'document_date' => now()->subMonths(3)->toDateString(),
                'description' => 'Fictitious demo PDF for local preview.',
                'tags' => ['demo', 'lab'],
                'version_notes' => 'Demo seeder upload',
            ], $file);
        } finally {
            @unlink($tmp);
        }
    }

    protected function printSummary(): void
    {
        if (! $this->command) {
            return;
        }

        $this->command->info('DemoSeeder complete. Local preview accounts - password: '.self::PASSWORD);
        $this->command->table(['Role', 'Email', 'Access'], [
            ['Family owner', self::ACCOUNTS['owner'], 'Demo Family: full access to both demo patients'],
            ['Editor', self::ACCOUNTS['editor'], 'Demo Family: editor on both demo patients'],
            ['Viewer', self::ACCOUNTS['viewer'], 'Demo Family: viewer on Aisyah binti Rahman only'],
            ['Platform admin', self::ACCOUNTS['admin'], 'Platform administrator (no family records)'],
        ]);
        $this->command->warn('Local preview only. All data is fictitious. Do not use real patient information.');
    }
}
