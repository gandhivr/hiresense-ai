<?php

namespace App\Jobs;

use App\Actions\Assessments\StartRoundDraft;
use App\Enums\JobStatus;
use App\Enums\RoundType;
use App\Models\AiGeneration;
use App\Models\JobPosting;
use App\Models\User;
use App\Services\Ai\AiFeatures;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;

/**
 * After a job is published for the first time: drafts a technical round and a written interview
 * for it, ready for the recruiter to check. Publishing never waits for this. If no model is ready
 * nothing happens, and the recruiter can ask for the drafts on the job's assessment page.
 */
class DraftRoundsForNewJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $jobPostingId, public int $userId) {}

    public function handle(AiFeatures $features, StartRoundDraft $drafts): void
    {
        $job = JobPosting::find($this->jobPostingId);
        $user = User::find($this->userId);
        if (! $job || ! $user || $job->status !== JobStatus::Published || $job->rounds()->exists() || AiGeneration::openRoundDrafts($job->id)->exists()) {
            return;
        }
        if (! $features->status(fresh: true)['question_writer']['ready']) {
            return;
        }
        foreach ([RoundType::Technical, RoundType::Interview] as $type) {
            try {
                $drafts->handle($user, $job, $type);
            } catch (ValidationException) {
                // No skill to ask about, or the model stopped being ready: the page says so when they ask.
            }
        }
    }
}
