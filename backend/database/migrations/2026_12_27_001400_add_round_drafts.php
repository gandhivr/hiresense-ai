<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11: whole rounds drafted for a job. The draft is an ai_generations row linked to the job,
 * and stays one until a person approves it; only then do its questions enter the question bank.
 * There they keep two facts: that a model wrote them, and which documentation backed the answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_generations', function (Blueprint $table) {
            $table->foreignId('job_posting_id')->nullable()->after('organization_id')->constrained()->cascadeOnDelete();
        });

        Schema::table('assessment_questions', function (Blueprint $table) {
            $table->boolean('ai_drafted')->default(false)->after('marks');
            // {result, source, title, url, quote}: cleared when the question or its answer is changed.
            $table->json('source')->nullable()->after('ai_drafted');
        });
    }

    public function down(): void
    {
        Schema::table('assessment_questions', fn (Blueprint $table) => $table->dropColumn(['ai_drafted', 'source']));
        Schema::table('ai_generations', fn (Blueprint $table) => $table->dropConstrainedForeignId('job_posting_id'));
    }
};
