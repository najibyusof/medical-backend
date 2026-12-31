<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vital_signs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->timestamp('measured_at');
            $table->unsignedSmallInteger('systolic')->nullable();
            $table->unsignedSmallInteger('diastolic')->nullable();
            $table->unsignedSmallInteger('heart_rate')->nullable();
            $table->decimal('blood_glucose', 6, 2)->nullable();
            $table->string('blood_glucose_context', 30)->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->decimal('spo2', 5, 2)->nullable();
            $table->decimal('bmi', 5, 1)->nullable();
            $table->string('source', 20)->default('manual');
            $table->text('notes')->nullable();
            $table->json('abnormal_flags')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'measured_at']);
        });

        Schema::create('health_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('type', 50);
            $table->decimal('value', 10, 2);
            $table->string('unit', 30);
            $table->timestamp('measured_at');
            $table->string('source', 20)->default('manual');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['patient_id', 'type', 'measured_at']);
        });

        Schema::create('clinical_reference_ranges', function (Blueprint $table) {
            $table->id();
            $table->string('metric', 50);
            $table->string('label');
            $table->string('unit', 30)->nullable();
            $table->decimal('min_value', 8, 2)->nullable();
            $table->decimal('max_value', 8, 2)->nullable();
            $table->string('context', 50)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['metric', 'context']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinical_reference_ranges');
        Schema::dropIfExists('health_measurements');
        Schema::dropIfExists('vital_signs');
    }
};
