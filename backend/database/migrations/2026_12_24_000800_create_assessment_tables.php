<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10: online assessments. A job can have rounds (aptitude, technical, interview), each
 * drawing its questions from the organization's question bank. The hiring team invites an
 * applicant to a round; the candidate takes it once, against a timer kept on the server.
 *
 * An attempt freezes what the candidate was given: the round's title and time when they were
 * invited, and the questions (with the answer key) when they started. Editing or deleting
 * questions and rounds later never changes an attempt. Answers point at a question's place in
 * that frozen paper, not at the bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The organization's question bank, shared by its recruiters.
        Schema::create('assessment_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20); // single_choice | multiple_choice | short_text | long_text | code
            $table->string('topic', 80)->nullable();
            $table->text('body');
            $table->json('options')->nullable(); // choice questions: [{id, text}]
            $table->json('correct_options')->nullable(); // choice questions: option ids
            $table->json('key_points')->nullable(); // written and code questions: [{text, marks}], a marking guide
            $table->string('code_language', 30)->nullable();
            $table->unsignedSmallInteger('marks')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'type']);
        });

        Schema::create('assessment_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('type', 20); // aptitude | technical | interview
            $table->string('title', 120);
            $table->text('instructions')->nullable();
            $table->unsignedSmallInteger('duration_minutes');
            $table->unsignedSmallInteger('question_count')->nullable(); // draw this many from the pool; null = all of them
            $table->boolean('shuffle')->default(true); // question order and answer options, per candidate
            $table->unsignedTinyInteger('pass_mark')->nullable(); // percent; a guide for the team, never applied automatically
            $table->timestamps();
            $table->index(['job_posting_id', 'position']);
        });

        // The questions a round draws from.
        Schema::create('assessment_round_questions', function (Blueprint $table) {
            $table->foreignId('assessment_round_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->primary(['assessment_round_id', 'assessment_question_id']);
        });

        // One per applicant per round: the invitation, then the attempt.
        Schema::create('assessment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            // Rounds that have attempts can't be deleted (checked in code); this only follows a deleted job.
            $table->foreignId('assessment_round_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('invited'); // invited | in_progress | submitted
            $table->string('round_type', 20);
            $table->string('round_title', 120);
            $table->text('instructions')->nullable();
            $table->unsignedSmallInteger('duration_minutes');
            $table->unsignedSmallInteger('extra_minutes')->default(0); // extra time for this candidate
            $table->timestamp('available_until')->nullable(); // the last moment to start
            $table->json('paper')->nullable(); // the questions as served, with the answer key; set on start
            $table->timestamp('started_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('submitted_by', 20)->nullable(); // candidate | time_up
            $table->decimal('marks_awarded', 7, 2)->nullable();
            $table->unsignedSmallInteger('marks_available')->nullable();
            $table->timestamps();
            $table->unique(['application_id', 'assessment_round_id']);
            $table->index(['status', 'deadline_at']);
        });

        Schema::create('assessment_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_attempt_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position'); // the question's place in the attempt's paper
            $table->json('selected_options')->nullable();
            $table->text('text')->nullable();
            $table->decimal('marks_awarded', 6, 2)->nullable(); // null: still to be marked
            $table->string('marked_by', 20)->nullable(); // auto | recruiter
            $table->foreignId('marker_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('marked_at')->nullable();
            $table->timestamps();
            $table->unique(['assessment_attempt_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_answers');
        Schema::dropIfExists('assessment_attempts');
        Schema::dropIfExists('assessment_round_questions');
        Schema::dropIfExists('assessment_rounds');
        Schema::dropIfExists('assessment_questions');
    }
};
