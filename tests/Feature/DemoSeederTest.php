<?php

use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\Family;
use App\Models\LabReport;
use App\Models\MedicalCondition;
use App\Models\MedicalDocument;
use App\Models\MedicalHistory;
use App\Models\Patient;
use App\Models\PatientAccess;
use App\Models\PatientMedication;
use App\Models\User;
use App\Models\VitalSign;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

it('seeds idempotent local preview data', function () {
    $this->seed(DemoSeeder::class);

    $owner = User::where('email', DemoSeeder::ACCOUNTS['owner'])->first();
    expect($owner)->not->toBeNull();
    expect($owner->hasRole('family_owner'))->toBeTrue();
    expect($owner->hasRole('family_member'))->toBeTrue();

    expect(User::where('email', DemoSeeder::ACCOUNTS['editor'])->first()->hasRole('family_member'))->toBeTrue();
    expect(User::where('email', DemoSeeder::ACCOUNTS['viewer'])->first()->hasRole('family_member'))->toBeTrue();
    expect(User::where('email', DemoSeeder::ACCOUNTS['admin'])->first()->hasRole('platform_admin'))->toBeTrue();

    $family = Family::where('name', DemoSeeder::FAMILY_NAME)->first();
    expect($family)->not->toBeNull();
    expect($family->owner_id)->toBe($owner->id);

    $patients = Patient::where('family_id', $family->id)->orderBy('id')->get();
    expect($patients)->toHaveCount(2);
    [$adult, $child] = $patients->all();
    expect($adult->full_name)->toBe('Aisyah binti Rahman');
    expect($child->full_name)->toBe('Amir bin Rahman');

    $editor = User::where('email', DemoSeeder::ACCOUNTS['editor'])->first();
    $viewer = User::where('email', DemoSeeder::ACCOUNTS['viewer'])->first();

    expect(PatientAccess::where('patient_id', $adult->id)->where('user_id', $editor->id)->where('role', 'editor')->whereNull('revoked_at')->exists())->toBeTrue();
    expect(PatientAccess::where('patient_id', $child->id)->where('user_id', $editor->id)->where('role', 'editor')->whereNull('revoked_at')->exists())->toBeTrue();
    expect(PatientAccess::where('patient_id', $adult->id)->where('user_id', $viewer->id)->where('role', 'viewer')->whereNull('revoked_at')->exists())->toBeTrue();
    expect(PatientAccess::where('patient_id', $child->id)->where('user_id', $viewer->id)->exists())->toBeFalse();

    expect(MedicalCondition::where('patient_id', $adult->id)->count())->toBe(3);
    expect(MedicalCondition::where('patient_id', $adult->id)->where('verification_status', 'unverified')->count())->toBe(1);
    expect(Allergy::where('patient_id', $adult->id)->count())->toBe(1);
    expect(MedicalHistory::where('patient_id', $adult->id)->count())->toBe(1);
    expect(PatientMedication::where('patient_id', $adult->id)->count())->toBe(3);
    expect(Appointment::where('patient_id', $adult->id)->count())->toBe(2);
    expect(ConsultationNote::where('patient_id', $adult->id)->count())->toBe(1);
    expect(LabReport::where('patient_id', $adult->id)->count())->toBe(2);
    expect(VitalSign::where('patient_id', $adult->id)->count())->toBe(3);
    expect(MedicalDocument::where('patient_id', $adult->id)->count())->toBe(1);

    // Lab results get units, reference ranges and flags from the seeded catalog.
    $hba1c = \App\Models\LabResult::where('patient_id', $adult->id)->where('parameter_code', 'HBA1C')->orderByDesc('id')->first();
    expect($hba1c->result_value)->toBe('7.2');
    expect($hba1c->unit)->toBe('%');
    expect((float) $hba1c->reference_high)->toBe(5.6);
    expect($hba1c->flag)->toBe('high');
    $creatinine = \App\Models\LabResult::where('patient_id', $adult->id)->where('parameter_code', 'CREAT')->first();
    expect($creatinine->flag)->toBe('normal');

    $metformin = PatientMedication::where('patient_id', $adult->id)->where('medication_name', 'Metformin')->first();
    expect((string) $metformin->current_dosage)->toBe('1000');
    expect($metformin->dosages()->count())->toBe(2);

    expect(MedicalCondition::where('patient_id', $child->id)->count())->toBe(1);
    expect(PatientMedication::where('patient_id', $child->id)->count())->toBe(1);
    expect(Appointment::where('patient_id', $child->id)->count())->toBe(1);
    expect(VitalSign::where('patient_id', $child->id)->count())->toBe(1);

    // Second run must not duplicate anything.
    $this->seed(DemoSeeder::class);

    expect(User::whereIn('email', array_values(DemoSeeder::ACCOUNTS))->count())->toBe(4);
    expect(Family::where('name', DemoSeeder::FAMILY_NAME)->count())->toBe(1);
    expect(Patient::where('family_id', $family->id)->count())->toBe(2);
    expect(MedicalCondition::where('patient_id', $adult->id)->count())->toBe(3);
    expect(PatientMedication::where('patient_id', $adult->id)->count())->toBe(3);
    expect($metformin->fresh()->dosages()->count())->toBe(2);
    expect(LabReport::where('patient_id', $adult->id)->count())->toBe(2);
    expect(VitalSign::where('patient_id', $adult->id)->count())->toBe(3);
    expect(MedicalDocument::where('patient_id', $adult->id)->count())->toBe(1);
});

it('allows the seeded accounts to sign in through the API', function () {
    $this->seed(DemoSeeder::class);

    foreach (array_values(DemoSeeder::ACCOUNTS) as $email) {
        $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => DemoSeeder::PASSWORD,
            'device_name' => 'Pest',
            'device_id' => 'demo-login-'.uniqid(),
            'platform' => 'web',
        ])->assertOk()->assertJsonPath('data.user.email', $email);
    }
});

it('returns seeded lab results with catalog links through the sync bootstrap', function () {
    $this->seed(DemoSeeder::class);

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => DemoSeeder::ACCOUNTS['owner'],
        'password' => DemoSeeder::PASSWORD,
        'device_name' => 'Pest',
        'device_id' => 'demo-sync-'.uniqid(),
        'platform' => 'android',
    ])->assertOk()->json('data');

    $bootstrap = $this->getJson('/api/v1/sync/bootstrap?device_id='.$login['device']['id'], bearer($login['token']))
        ->assertOk()
        ->json('data');

    expect($bootstrap['patients'])->toHaveCount(2);
    $adult = collect($bootstrap['patients'])->firstWhere('profile.full_name', 'Aisyah binti Rahman');
    $results = collect($adult['lab_reports']['items'])->flatMap(fn ($report) => $report['results'] ?? []);
    $hba1c = $results->firstWhere('parameter_name', 'HbA1c');

    expect($hba1c)->not->toBeNull();
    expect($hba1c['unit'])->toBe('%');
    expect($hba1c['flag'])->toBe('high');
    expect($hba1c['reference_high'])->toBe(5.6);
    expect($hba1c['lab_test_catalog_id'])->toBe('1');
});

it('refuses to run outside local and testing environments', function () {
    $original = app()->environment();
    app()['env'] = 'production';

    try {
        expect(fn () => (new DemoSeeder)->run())->toThrow(RuntimeException::class, 'local preview only');
    } finally {
        app()['env'] = $original;
    }

    expect(User::whereIn('email', array_values(DemoSeeder::ACCOUNTS))->count())->toBe(0);
    expect(Family::where('name', DemoSeeder::FAMILY_NAME)->count())->toBe(0);
});

it('refuses from db:seed before asking the production confirmation question', function () {
    $original = app()->environment();
    app()['env'] = 'production';

    try {
        $exitCode = Artisan::call('db:seed', ['--class' => DemoSeeder::class]);
        $output = Artisan::output();
    } finally {
        app()['env'] = $original;
    }

    expect($exitCode)->toBe(1);
    expect($output)->toContain('DemoSeeder is for local preview only. It will not run when APP_ENV is "production".');
    expect($output)->not->toContain('Application In Production');
    expect($output)->not->toContain('Are you sure you want to run this command?');
    expect(User::whereIn('email', array_values(DemoSeeder::ACCOUNTS))->count())->toBe(0);
});

it('prints the guard error immediately in production without --no-interaction', function () {
    $process = new Process(
        [PHP_BINARY, 'artisan', 'db:seed', '--class=DemoSeeder'],
        base_path(),
        ['APP_ENV' => 'production'],
        null,
        20,
    );
    $process->run();
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(1);
    expect($output)->toContain('DemoSeeder is for local preview only. It will not run when APP_ENV is "production".');
    expect($output)->not->toContain('Application In Production');
    expect($output)->not->toContain('Are you sure you want to run this command?');
    expect(User::whereIn('email', array_values(DemoSeeder::ACCOUNTS))->count())->toBe(0);
});
