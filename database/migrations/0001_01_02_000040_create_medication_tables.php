<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medication_catalog', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('family_id')->nullable()->constrained('families')->nullOnDelete();
            $table->string('generic_name');
            $table->string('brand_name')->nullable();
            $table->string('strength', 100)->nullable();
            $table->string('form', 50)->nullable();
            $table->string('default_unit', 30)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['generic_name']);
        });

        Schema::create('patient_medications', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('catalog_id')->nullable()->constrained('medication_catalog')->nullOnDelete();
            $table->string('medication_name');
            $table->string('generic_name')->nullable();
            $table->string('brand_name')->nullable();
            $table->string('strength', 100)->nullable();
            $table->string('form', 50)->nullable();
            $table->string('current_dosage', 100)->nullable();
            $table->string('unit', 30)->nullable();
            $table->string('route', 50)->nullable();
            $table->string('frequency', 100)->nullable();
            $table->string('before_after_food', 20)->default('none');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('prescriber_name')->nullable();
            $table->foreignId('prescribing_doctor_id')->nullable()->constrained('doctors')->nullOnDelete();
            $table->string('prescription_source', 50)->nullable();
            $table->unsignedBigInteger('prescription_document_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'status']);
        });

        Schema::create('medication_dosages', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_medication_id')->constrained('patient_medications')->cascadeOnDelete();
            $table->string('dosage', 100);
            $table->string('unit', 30);
            $table->string('route', 50)->nullable();
            $table->string('frequency', 100)->nullable();
            $table->text('instructions')->nullable();
            $table->date('effective_date');
            $table->date('end_date')->nullable();
            $table->boolean('is_current')->default(true);
            $table->string('reason')->nullable();
            $table->string('prescriber_name')->nullable();
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['patient_medication_id', 'is_current']);
        });

        Schema::create('medication_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_medication_id')->constrained('patient_medications')->cascadeOnDelete();
            $table->foreignId('dosage_id')->nullable()->constrained('medication_dosages')->nullOnDelete();
            $table->time('time_of_day');
            $table->string('dose_amount', 50)->nullable();
            $table->string('instructions')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('medication_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_medication_id')->constrained('patient_medications')->cascadeOnDelete();
            $table->string('change_type', 30);
            $table->json('previous_values')->nullable();
            $table->json('new_values')->nullable();
            $table->date('effective_date');
            $table->string('reason')->nullable();
            $table->string('prescriber_name')->nullable();
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['patient_medication_id', 'effective_date']);
        });

        Schema::create('medication_administrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_medication_id')->constrained('patient_medications')->cascadeOnDelete();
            $table->timestamp('administered_at');
            $table->string('dose_given', 50)->nullable();
            $table->string('status', 20)->default('given');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('adverse_reactions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('patient_medication_id')->nullable()->constrained('patient_medications')->nullOnDelete();
            $table->string('medication_name');
            $table->string('reaction');
            $table->string('severity', 20)->default('moderate');
            $table->date('onset_date')->nullable();
            $table->date('resolved_date')->nullable();
            $table->string('action_taken')->nullable();
            $table->text('notes')->nullable();
            $table->string('source', 20)->default('family');
            $table->string('verification_status', 20)->default('unverified');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adverse_reactions');
        Schema::dropIfExists('medication_administrations');
        Schema::dropIfExists('medication_history');
        Schema::dropIfExists('medication_schedules');
        Schema::dropIfExists('medication_dosages');
        Schema::dropIfExists('patient_medications');
        Schema::dropIfExists('medication_catalog');
    }
};
