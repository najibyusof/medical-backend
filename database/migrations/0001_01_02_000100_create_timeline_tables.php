<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_timeline', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('event_type', 40);
            $table->date('event_date');
            $table->string('title');
            $table->text('summary')->nullable();
            $table->string('source_type', 100);
            $table->unsignedBigInteger('source_id');
            $table->string('source_reference', 50)->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id', 'event_type']);
            $table->index(['patient_id', 'event_date']);
            $table->index(['patient_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_timeline');
    }
};
