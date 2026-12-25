<?php

namespace App\Policies;

use App\Models\AssessmentRound;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** A job's rounds are managed by whoever may edit the job: its organization's recruiters. */
class AssessmentRoundPolicy
{
    public function manage(User $user, AssessmentRound $round): Response
    {
        $job = $round->jobPosting;

        return $job ? app(JobPostingPolicy::class)->update($user, $job) : Response::denyAsNotFound();
    }
}
