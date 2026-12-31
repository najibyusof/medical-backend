<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('description')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('lab_test_catalog', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_category_id')->constrained('lab_categories')->cascadeOnDelete();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('default_unit', 30)->nullable();
            $table->decimal('default_reference_low', 12, 4)->nullable();
            $table->decimal('default_reference_high', 12, 4)->nullable();
            $table->string('default_reference_text')->nullable();
            $table->string('result_type', 20)->default('numeric');
            $table->boolean('active')->default(true);
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('lab_reports', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('laboratory_name');
            $table->date('report_date');
            $table->string('lab_number', 100)->nullable();
            $table->foreignId('hospital_id')->nullable()->constrained('hospitals')->nullOnDelete();
            $table->foreignId('clinic_id')->nullable()->constrained('clinics')->nullOnDelete();
            $table->string('ordering_doctor')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('document_id')->nullable()->constrained('medical_documents')->nullOnDelete();
            $table->string('verification_status', 20)->default('unverified');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'report_date']);
        });

        Schema::create('lab_results', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('lab_report_id')->constrained('lab_reports')->cascadeOnDelete();
            $table->foreignId('lab_test_catalog_id')->nullable()->constrained('lab_test_catalog')->nullOnDelete();
            $table->string('parameter_name');
            $table->string('parameter_code', 50)->nullable();
            $table->date('test_date');
            $table->string('result_value', 100);
            $table->decimal('result_numeric', 14, 4)->nullable();
            $table->string('unit', 30)->nullable();
            $table->string('reference_range_text')->nullable();
            $table->decimal('reference_low', 12, 4)->nullable();
            $table->decimal('reference_high', 12, 4)->nullable();
            $table->string('flag', 20)->default('unknown');
            $table->string('verification_status', 20)->default('unverified');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'parameter_code', 'test_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_results');
        Schema::dropIfExists('lab_reports');
        Schema::dropIfExists('lab_test_catalog');
        Schema::dropIfExists('lab_categories');
    }
};
