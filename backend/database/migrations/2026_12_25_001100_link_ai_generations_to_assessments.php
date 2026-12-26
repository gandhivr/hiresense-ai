<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10c: suggested marks and notes on an assessment are AI writing too, about one attempt.
 * They quote the candidate's answers, so they go when the attempt does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_generations', function (Blueprint $table) {
            $table->foreignId('assessment_attempt_id')->nullable()->after('application_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_generations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assessment_attempt_id');
        });
    }
};
