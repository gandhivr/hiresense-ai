<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10b: monitoring during an assessment. A round can ask for it, and an invitation can turn
 * it off for one candidate. The setting is copied to the attempt when the invitation is sent, so
 * nobody is monitored who wasn't told. Rounds from before this stay unmonitored.
 *
 * Events are facts the candidate's browser reported (left the page, tried to paste). They hold no
 * pasted text, no picture and no key presses, and nothing acts on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_rounds', function (Blueprint $table) {
            $table->boolean('monitored')->default(false)->after('pass_mark');
        });

        Schema::table('assessment_attempts', function (Blueprint $table) {
            $table->boolean('monitored')->default(false)->after('extra_minutes');
            $table->string('active_window', 64)->nullable()->after('monitored'); // the one page that may save answers
        });

        Schema::create('assessment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_attempt_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->unsignedSmallInteger('position')->nullable(); // the question on screen
            $table->unsignedInteger('seconds')->nullable(); // how long they were away
            $table->unsignedInteger('characters')->nullable(); // how much text, never the text itself
            $table->timestamp('occurred_at')->nullable();

            $table->index(['assessment_attempt_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_events');
        Schema::table('assessment_attempts', fn (Blueprint $table) => $table->dropColumn(['monitored', 'active_window']));
        Schema::table('assessment_rounds', fn (Blueprint $table) => $table->dropColumn('monitored'));
    }
};
