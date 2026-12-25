<?php

namespace App\Console\Commands;

use App\Actions\Assessments\FinishAttempt;
use App\Enums\AttemptStatus;
use App\Models\AssessmentAttempt;
use App\Services\Audit\Audit;
use Illuminate\Console\Command;

/**
 * Submits assessments whose time has run out, as they stand, so the hiring team sees them even
 * if the candidate closed the page. Runs every minute from the scheduler; opening an attempt
 * does the same, so nothing depends on it running.
 */
class CloseAssessments extends Command
{
    protected $signature = 'hiresense:close-assessments';

    protected $description = 'Submit assessments whose time has run out';

    public function handle(FinishAttempt $finish): int
    {
        Audit::fromCommand($this->getName());
        $cutoff = now()->subSeconds(AssessmentAttempt::GRACE_SECONDS);
        $closed = 0;

        AssessmentAttempt::where('status', AttemptStatus::InProgress)
            ->where('deadline_at', '<', $cutoff)
            // By id, not by page: each one leaves the query as it is submitted.
            ->eachById(function (AssessmentAttempt $attempt) use ($finish, &$closed) {
                $finish->handle($attempt, 'time_up');
                $closed++;
            });

        $this->info($closed === 0 ? 'No assessments to close.' : "Submitted {$closed} assessment(s) whose time had run out.");

        return self::SUCCESS;
    }
}
