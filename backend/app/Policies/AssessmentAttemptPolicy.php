<?php

namespace App\Policies;

use App\Models\AssessmentAttempt;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * An attempt is the candidate's to take and the hiring team's to review, like the application
 * it belongs to. Everyone else gets 404.
 */
class AssessmentAttemptPolicy
{
    public function take(User $user, AssessmentAttempt $attempt): Response
    {
        return $user->isCandidate() && $attempt->application?->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function review(User $user, AssessmentAttempt $attempt): Response
    {
        $orgId = $attempt->application?->jobPosting?->organization_id;

        return $user->isRecruiter() && $user->belongsToOrganization($orgId)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
