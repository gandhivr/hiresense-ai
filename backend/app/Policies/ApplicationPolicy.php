<?php

namespace App\Policies;

use App\Models\Application;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * An application is visible to the candidate who sent it and to recruiters of the organization
 * that owns the job. Everyone else gets 404, never a hint that it exists.
 */
class ApplicationPolicy
{
    /** The candidate, or the hiring team: the resume copy and the analysis. */
    public function view(User $user, Application $application): Response
    {
        return $this->isCandidate($user, $application) || $this->isHiringTeam($user, $application)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /** Only the candidate who applied can withdraw. */
    public function withdraw(User $user, Application $application): Response
    {
        return $this->isCandidate($user, $application) ? Response::allow() : Response::denyAsNotFound();
    }

    /** The hiring team's view: notes, stage changes, who did what. */
    public function review(User $user, Application $application): Response
    {
        return $this->isHiringTeam($user, $application) ? Response::allow() : Response::denyAsNotFound();
    }

    private function isCandidate(User $user, Application $application): bool
    {
        return $user->isCandidate() && $application->user_id === $user->id;
    }

    private function isHiringTeam(User $user, Application $application): bool
    {
        $orgId = $application->jobPosting?->organization_id;

        return $user->isRecruiter() && $user->belongsToOrganization($orgId);
    }
}
