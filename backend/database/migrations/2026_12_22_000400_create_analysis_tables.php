<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: what the AI service reads from a resume, the candidate's corrections to it,
 * and match analyses with their evidence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumes', function (Blueprint $table) {
            // Versions of the parser and skill list that read this file, so results can be compared later.
            $table->string('parser_version', 20)->nullable()->after('parse_error');
            $table->string('taxonomy_version', 20)->nullable()->after('parser_version');
            $table->string('education_level', 20)->nullable()->after('taxonomy_version'); // diploma | bachelor | master | phd
            $table->json('certifications')->nullable()->after('education_level');
            $table->json('parse_warnings')->nullable()->after('certifications');
        });

        Schema::table('resume_sections', function (Blueprint $table) {
            $table->string('heading', 120)->nullable()->after('section_type');
        });

        // Skills found in a resume, plus the ones the candidate added while reviewing them.
        Schema::create('candidate_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resume_id')->constrained()->cascadeOnDelete();
            $table->foreignId('skill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 100);
            $table->string('category', 30)->nullable();
            $table->string('source', 12); // extracted | candidate
            $table->string('strength', 10)->nullable(); // strong | weak; null for skills the candidate added
            $table->unsignedSmallInteger('mentions')->default(0);
            $table->json('evidence')->nullable(); // [{text, section, page}], quotes from the resume
            $table->timestamp('hidden_at')->nullable(); // the candidate marked it "not right"; left out of matching
            $table->timestamps();
            $table->unique(['resume_id', 'name']);
        });

        Schema::create('analysis_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Deleting the resume or the job target deletes the analyses that quote it.
            $table->foreignId('resume_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('queued'); // queued | running | completed | failed
            $table->unsignedTinyInteger('score')->nullable(); // an estimate, never a pass/fail
            $table->json('breakdown')->nullable();
            $table->json('notes')->nullable();
            $table->json('relevance_pairs')->nullable();
            $table->string('score_version', 20)->nullable();
            $table->string('taxonomy_version', 20)->nullable();
            $table->string('parser_version', 20)->nullable();
            // Snapshots, so history still reads correctly after a file or job is renamed.
            $table->string('resume_filename', 200);
            $table->string('job_title', 160);
            $table->string('error_message')->nullable();
            $table->uuid('correlation_id');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('analysis_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analysis_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('skill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('skill_name', 100);
            $table->string('requirement_type', 12); // required | preferred
            $table->string('status', 12); // matched | weak | missing | unclear
            $table->boolean('recognized')->default(true);
            $table->string('via', 100)->nullable(); // implied by another skill, e.g. PostgreSQL → SQL
            $table->json('alternatives')->nullable(); // the other skills of an either/or requirement
            $table->json('evidence')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_findings');
        Schema::dropIfExists('analysis_runs');
        Schema::dropIfExists('candidate_skills');
        Schema::table('resume_sections', fn (Blueprint $table) => $table->dropColumn('heading'));
        Schema::table('resumes', fn (Blueprint $table) => $table->dropColumn([
            'parser_version', 'taxonomy_version', 'education_level', 'certifications', 'parse_warnings',
        ]));
    }
};
