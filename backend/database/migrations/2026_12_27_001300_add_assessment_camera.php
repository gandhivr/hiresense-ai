<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10e: the camera during a monitored assessment. A round can ask for it, and an invitation
 * can turn it off for one candidate. Like monitoring, it is copied to the attempt when the
 * invitation is sent, so nobody's camera is asked for who wasn't told. Earlier rounds stay
 * without it.
 *
 * The picture is looked at in the candidate's own browser and never sent. Only facts such as
 * "a phone seemed to be in view" are kept, in assessment_events.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_rounds', function (Blueprint $table) {
            $table->boolean('camera')->default(false)->after('monitored');
        });

        Schema::table('assessment_attempts', function (Blueprint $table) {
            $table->boolean('camera')->default(false)->after('monitored');
        });
    }

    public function down(): void
    {
        Schema::table('assessment_attempts', fn (Blueprint $table) => $table->dropColumn('camera'));
        Schema::table('assessment_rounds', fn (Blueprint $table) => $table->dropColumn('camera'));
    }
};
