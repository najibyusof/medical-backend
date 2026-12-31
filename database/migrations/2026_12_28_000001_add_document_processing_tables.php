<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_jobs', 'document_id')) {
                $table->foreignId('document_id')->nullable()->after('patient_id')->constrained('medical_documents')->nullOnDelete();
            }
            if (! Schema::hasColumn('ai_jobs', 'document_version_id')) {
                $table->foreignId('document_version_id')->nullable()->after('document_id')->constrained('document_versions')->nullOnDelete();
            }
            if (! Schema::hasColumn('ai_jobs', 'parent_job_id')) {
                $table->unsignedBigInteger('parent_job_id')->nullable()->after('document_version_id')->index();
            }
            if (! Schema::hasColumn('ai_jobs', 'attempt')) {
                $table->unsignedInteger('attempt')->default(1)->after('parent_job_id');
            }
            if (! Schema::hasColumn('ai_jobs', 'document_type')) {
                $table->string('document_type', 40)->nullable()->after('attempt');
            }
            if (! Schema::hasColumn('ai_jobs', 'classification_confidence')) {
                $table->decimal('classification_confidence', 5, 4)->nullable()->after('document_type');
            }
            if (! Schema::hasColumn('ai_jobs', 'strategy')) {
                $table->string('strategy', 30)->nullable()->after('classification_confidence');
            }
            if (! Schema::hasColumn('ai_jobs', 'page_count')) {
                $table->unsignedInteger('page_count')->default(0)->after('strategy');
            }
            if (! Schema::hasColumn('ai_jobs', 'processed_pages')) {
                $table->json('processed_pages')->nullable()->after('page_count');
            }
            if (! Schema::hasColumn('ai_jobs', 'cache_key')) {
                $table->string('cache_key', 64)->nullable()->index()->after('processed_pages');
            }
            if (! Schema::hasColumn('ai_jobs', 'cached')) {
                $table->boolean('cached')->default(false)->after('cache_key');
            }
            if (! Schema::hasColumn('ai_jobs', 'estimated_cost')) {
                $table->decimal('estimated_cost', 14, 8)->nullable()->after('cached');
            }
            if (! Schema::hasColumn('ai_jobs', 'actual_cost')) {
                $table->decimal('actual_cost', 14, 8)->nullable()->after('estimated_cost');
            }
            if (! Schema::hasColumn('ai_jobs', 'currency')) {
                $table->string('currency', 10)->default('USD')->after('actual_cost');
            }
            if (! Schema::hasColumn('ai_jobs', 'error_code')) {
                $table->string('error_code', 60)->nullable()->after('error_message');
            }
            if (! Schema::hasColumn('ai_jobs', 'retryable')) {
                $table->boolean('retryable')->default(false)->after('error_code');
            }
        });

        Schema::table('ai_extractions', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_extractions', 'document_version_id')) {
                $table->foreignId('document_version_id')->nullable()->after('document_id')->constrained('document_versions')->nullOnDelete();
            }
            if (! Schema::hasColumn('ai_extractions', 'document_type')) {
                $table->string('document_type', 40)->nullable()->after('document_version_id');
            }
            if (! Schema::hasColumn('ai_extractions', 'strategy')) {
                $table->string('strategy', 30)->nullable()->after('document_type');
            }
            if (! Schema::hasColumn('ai_extractions', 'schema_version')) {
                $table->string('schema_version', 20)->nullable()->after('strategy');
            }
            if (! Schema::hasColumn('ai_extractions', 'confidence')) {
                $table->json('confidence')->nullable()->after('extracted_data');
            }
            if (! Schema::hasColumn('ai_extractions', 'missing_fields')) {
                $table->json('missing_fields')->nullable()->after('confidence');
            }
            if (! Schema::hasColumn('ai_extractions', 'ambiguous_fields')) {
                $table->json('ambiguous_fields')->nullable()->after('missing_fields');
            }
            if (! Schema::hasColumn('ai_extractions', 'page_references')) {
                $table->json('page_references')->nullable()->after('ambiguous_fields');
            }
            if (! Schema::hasColumn('ai_extractions', 'provider')) {
                $table->string('provider', 50)->nullable()->after('page_references');
            }
            if (! Schema::hasColumn('ai_extractions', 'model')) {
                $table->string('model', 100)->nullable()->after('provider');
            }
            if (! Schema::hasColumn('ai_extractions', 'cache_key')) {
                $table->string('cache_key', 64)->nullable()->index()->after('model');
            }
            if (! Schema::hasColumn('ai_extractions', 'cached')) {
                $table->boolean('cached')->default(false)->after('cache_key');
            }
        });

        if (! Schema::hasTable('ocr_results')) Schema::create('ocr_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_job_id')->nullable()->constrained('ai_jobs')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('medical_document_id')->nullable()->constrained('medical_documents')->nullOnDelete();
            $table->foreignId('document_version_id')->nullable()->constrained('document_versions')->nullOnDelete();
            $table->unsignedInteger('page_number')->default(1);
            $table->string('method', 20);
            $table->longText('text')->nullable();
            $table->unsignedInteger('char_count')->default(0);
            $table->decimal('confidence', 5, 4)->nullable();
            $table->string('provider', 50)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['document_version_id', 'page_number']);
            $table->index(['patient_id', 'medical_document_id']);
        });

        if (! Schema::hasTable('ai_usage_logs')) Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_job_id')->nullable()->constrained('ai_jobs')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('medical_document_id')->nullable()->constrained('medical_documents')->nullOnDelete();
            $table->string('provider', 50);
            $table->string('model', 100)->nullable();
            $table->string('operation', 50);
            $table->unsignedBigInteger('prompt_tokens')->default(0);
            $table->unsignedBigInteger('completion_tokens')->default(0);
            $table->unsignedBigInteger('total_tokens')->default(0);
            $table->unsignedInteger('image_count')->default(0);
            $table->unsignedInteger('page_count')->default(0);
            $table->unsignedBigInteger('input_chars')->default(0);
            $table->decimal('estimated_cost', 14, 8)->default(0);
            $table->decimal('actual_cost', 14, 8)->default(0);
            $table->string('currency', 10)->default('USD');
            $table->boolean('cached')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'created_at']);
            $table->index(['provider', 'model']);
        });

        if (! Schema::hasTable('extraction_verifications')) Schema::create('extraction_verifications', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('ai_extraction_id')->constrained('ai_extractions')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('medical_document_id')->nullable()->constrained('medical_documents')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 20);
            $table->json('verified_data')->nullable();
            $table->json('applied_records')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        if (! Schema::hasTable('processing_errors')) Schema::create('processing_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_job_id')->nullable()->constrained('ai_jobs')->nullOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('medical_document_id')->nullable()->constrained('medical_documents')->nullOnDelete();
            $table->string('stage', 30);
            $table->string('error_code', 60);
            $table->text('message');
            $table->unsignedInteger('attempt')->default(1);
            $table->boolean('retryable')->default(false);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['ai_job_id', 'stage']);
        });

        if (! Schema::hasTable('document_record_links')) Schema::create('document_record_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('medical_document_id')->constrained('medical_documents')->cascadeOnDelete();
            $table->foreignId('document_version_id')->nullable()->constrained('document_versions')->nullOnDelete();
            $table->foreignId('ai_extraction_id')->nullable()->constrained('ai_extractions')->nullOnDelete();
            $table->string('record_type', 50);
            $table->unsignedBigInteger('record_id');
            $table->string('record_ulid', 26)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['medical_document_id', 'record_type', 'record_id'], 'document_record_links_doc_type_record_unique');
            $table->index(['patient_id', 'record_type']);
        });

        foreach (['allergies', 'vital_signs', 'consultation_notes', 'appointments', 'treatment_records', 'treatment_plans'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'supporting_document_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('supporting_document_id')->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_record_links');
        Schema::dropIfExists('processing_errors');
        Schema::dropIfExists('extraction_verifications');
        Schema::dropIfExists('ai_usage_logs');
        Schema::dropIfExists('ocr_results');

        foreach (['allergies', 'vital_signs', 'consultation_notes', 'appointments', 'treatment_records', 'treatment_plans'] as $tableName) {
            if (Schema::hasColumn($tableName, 'supporting_document_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('supporting_document_id');
                });
            }
        }

        Schema::table('ai_extractions', function (Blueprint $table) {
            $columns = ['cached', 'cache_key', 'model', 'provider', 'page_references', 'ambiguous_fields', 'missing_fields', 'confidence', 'schema_version', 'strategy', 'document_type'];
            foreach ($columns as $column) {
                if (Schema::hasColumn('ai_extractions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('ai_extractions', function (Blueprint $table) {
            if (Schema::hasColumn('ai_extractions', 'document_version_id')) {
                $table->dropConstrainedForeignId('document_version_id');
            }
        });

        Schema::table('ai_jobs', function (Blueprint $table) {
            $columns = ['retryable', 'error_code', 'currency', 'actual_cost', 'estimated_cost', 'cached', 'cache_key', 'processed_pages', 'page_count', 'strategy', 'classification_confidence', 'document_type', 'attempt', 'parent_job_id'];
            foreach ($columns as $column) {
                if (Schema::hasColumn('ai_jobs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('ai_jobs', function (Blueprint $table) {
            if (Schema::hasColumn('ai_jobs', 'document_version_id')) {
                $table->dropConstrainedForeignId('document_version_id');
            }
            if (Schema::hasColumn('ai_jobs', 'document_id')) {
                $table->dropConstrainedForeignId('document_id');
            }
        });
    }
};
