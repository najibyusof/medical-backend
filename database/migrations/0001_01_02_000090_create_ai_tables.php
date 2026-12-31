<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_jobs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->string('type', 30);
            $table->string('status', 20)->default('queued');
            $table->string('provider', 50)->nullable();
            $table->string('model', 100)->nullable();
            $table->json('input_payload')->nullable();
            $table->json('output_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'type']);
        });

        Schema::create('ai_extractions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('ai_job_id')->constrained('ai_jobs')->cascadeOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('medical_documents')->nullOnDelete();
            $table->json('extracted_data');
            $table->string('status', 30)->default('pending_verification');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->json('applied_records')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_summaries', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('ai_job_id')->constrained('ai_jobs')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->longText('content');
            $table->json('structured')->nullable();
            $table->json('source_references')->nullable();
            $table->string('provider', 50);
            $table->string('model', 100);
            $table->timestamp('generated_at');
            $table->string('status', 20)->default('draft');
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_comparisons', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('ai_job_id')->constrained('ai_jobs')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->json('parameters');
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->json('result');
            $table->timestamp('generated_at');
            $table->string('status', 20)->default('draft');
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_question_sets', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('ai_job_id')->constrained('ai_jobs')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->json('questions');
            $table->json('source_references')->nullable();
            $table->timestamp('generated_at');
            $table->string('status', 20)->default('draft');
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_source_references', function (Blueprint $table) {
            $table->id();
            $table->string('ai_entity_type', 30);
            $table->unsignedBigInteger('ai_entity_id');
            $table->string('source_type', 50);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_reference', 50)->nullable();
            $table->string('label');
            $table->timestamp('created_at')->nullable();

            $table->index(['ai_entity_type', 'ai_entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_source_references');
        Schema::dropIfExists('ai_question_sets');
        Schema::dropIfExists('ai_comparisons');
        Schema::dropIfExists('ai_summaries');
        Schema::dropIfExists('ai_extractions');
        Schema::dropIfExists('ai_jobs');
    }
};
