<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10d: the written interview. The hiring team prepares questions for one applicant, and the
 * invitation takes a copy of them. AI drafts stay in ai_generations until a person adds one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prepared_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_round_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('type', 20); // written answers only: short_text | long_text | code
            $table->string('topic', 80)->nullable();
            $table->text('body');
            $table->unsignedSmallInteger('marks');
            $table->json('key_points')->nullable();
            $table->string('code_language', 30)->nullable();
            $table->json('about')->nullable(); // what an AI draft was about: {kind: resume|gap|responsibility, text}
            $table->boolean('ai_drafted')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['application_id', 'assessment_round_id', 'position'], 'prepared_questions_order_index');
        });

        Schema::table('assessment_attempts', function (Blueprint $table) {
            $table->json('prepared')->nullable()->after('available_until'); // this applicant's own questions, copied when invited
            $table->unsignedSmallInteger('current_position')->nullable()->after('paper'); // the question they are on; null: they may move freely
        });

        Schema::table('ai_generations', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable()->after('user_id')->constrained()->cascadeOnDelete(); // question-bank drafts
            $table->foreignId('assessment_round_id')->nullable()->after('application_id')->constrained()->cascadeOnDelete(); // interview drafts
        });
    }

    public function down(): void
    {
        Schema::table('ai_generations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assessment_round_id');
            $table->dropConstrainedForeignId('organization_id');
        });
        Schema::table('assessment_attempts', function (Blueprint $table) {
            $table->dropColumn(['prepared', 'current_position']);
        });
        Schema::dropIfExists('prepared_questions');
    }
};
