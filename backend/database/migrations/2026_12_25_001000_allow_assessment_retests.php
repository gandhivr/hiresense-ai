<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10b: retests. The hiring team can let an applicant take a round again, for a reason they
 * write down. Each try is its own attempt with its own paper, answers, marks and monitoring, so
 * the earlier ones stay exactly as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_attempts', function (Blueprint $table) {
            $table->unsignedTinyInteger('try_number')->default(1)->after('assessment_round_id');
            $table->string('retest_reason', 200)->nullable()->after('try_number'); // the team's words; the candidate doesn't see them
            // Added before the old one goes: the application_id foreign key needs an index throughout.
            $table->unique(['application_id', 'assessment_round_id', 'try_number'], 'assessment_attempts_try_unique');
        });
        Schema::table('assessment_attempts', fn (Blueprint $table) => $table->dropUnique(['application_id', 'assessment_round_id']));
    }

    public function down(): void
    {
        // One attempt per round again: only the first try fits.
        DB::table('assessment_attempts')->where('try_number', '>', 1)->delete();
        Schema::table('assessment_attempts', fn (Blueprint $table) => $table->unique(['application_id', 'assessment_round_id']));
        Schema::table('assessment_attempts', function (Blueprint $table) {
            $table->dropUnique('assessment_attempts_try_unique');
            $table->dropColumn(['try_number', 'retest_reason']);
        });
    }
};
