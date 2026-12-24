<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: text written by a language model. Every row records which model and prompt version
 * wrote it, so a result can be explained later. Facts still come only from the parser and matcher.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_generations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30); // interview_questions | resume_suggestions | recruiter_summary
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // who asked for it
            // Practice sets outlive the analysis they came from (they quote no resume text).
            $table->foreignId('analysis_run_id')->nullable()->constrained()->nullOnDelete();
            // Suggestions quote resume lines, so they go with the resume.
            $table->foreignId('resume_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('queued');
            $table->string('job_title', 160)->nullable(); // kept for lists after the job changes
            $table->json('content')->nullable(); // suggestions or summary; interview questions have their own table
            $table->json('dismissed')->nullable(); // indexes of suggestions the candidate dismissed
            $table->string('provider', 20)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('prompt_version', 20)->nullable();
            $table->string('error_message', 255)->nullable();
            $table->uuid('correlation_id');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'kind']);
        });

        // Blueprint §10's interview_questions, grouped into saved practice sets (one ai_generation each).
        Schema::create('interview_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_generation_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('category', 20); // technical | behavioural | scenario
            $table->string('focus_type', 20); // skill | responsibility | general
            $table->string('focus', 300)->nullable();
            $table->text('question');
            $table->text('why')->nullable();
            $table->json('strong_answer')->nullable();
            $table->timestamp('practiced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interview_questions');
        Schema::dropIfExists('ai_generations');
    }
};
