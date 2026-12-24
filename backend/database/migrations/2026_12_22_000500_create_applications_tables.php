<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: applications, recruiters' notes on them, and the history of their stages.
 *
 * An application keeps its own copy of the resume file and its own analysis, both frozen at
 * the moment of applying. The candidate can then replace or delete their resumes freely, and
 * the recruiter still reads exactly what was sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // the candidate
            // The resume it was sent from. Only a reference: the file below is the copy that was sent.
            $table->foreignId('resume_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 20)->default('applied'); // applied | reviewing | interview | offer | rejected | withdrawn
            $table->string('resume_filename', 200);
            $table->string('resume_storage_key'); // private disk, never exposed to clients
            $table->unsignedInteger('resume_file_size')->default(0);
            // Explicit defaults: without one, MariaDB would add "ON UPDATE CURRENT_TIMESTAMP" to the first.
            $table->timestamp('applied_at')->useCurrent();
            $table->timestamp('stage_changed_at')->useCurrent();
            $table->timestamps();
            $table->unique(['job_posting_id', 'user_id']); // one application per candidate per job
            $table->index(['job_posting_id', 'stage']);
        });

        // Internal to the hiring team: candidates never see these.
        Schema::create('application_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });

        // Every stage change, who made it and when: the candidate's timeline and the team's record.
        Schema::create('application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_stage', 20)->nullable();
            $table->string('to_stage', 20);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('analysis_runs', function (Blueprint $table) {
            // An application's analysis belongs to the application, not to the resume it came from.
            $table->foreignId('application_id')->nullable()->after('job_posting_id')->constrained()->cascadeOnDelete();
            // The exact request sent to the AI service, kept for application analyses so a retry
            // compares the same resume and job as they were when the candidate applied.
            $table->json('input')->nullable()->after('relevance_pairs');
        });

        // Application analyses have no live resume (their input is frozen above), so resume_id is optional.
        // A candidate's own analyses still set it, and still disappear with the resume (cascade).
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('resume_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('application_id');
            $table->dropColumn('input');
        });
        Schema::dropIfExists('application_events');
        Schema::dropIfExists('application_notes');
        Schema::dropIfExists('applications');
    }
};
