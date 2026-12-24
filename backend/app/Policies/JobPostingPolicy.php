<?php

namespace App\Policies;

use App\Enums\JobStatus;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may see or change a job. Anything a user may not see answers 404 (denyAsNotFound),
 * so the API never confirms that someone else's draft or private target exists.
 */
class JobPostingPolicy
{
    public function view(User $user, JobPosting $job): Response
    {
        if ($job->status === JobStatus::Published) {
            return Response::allow();
        }

        if ($job->isPersonalTarget()) {
            return $job->created_by === $user->id ? Response::allow() : Response::denyAsNotFound();
        }

        // Drafts and closed postings: only the owning organization's recruiters.
        return $this->isOrgRecruiter($user, $job) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->isRecruiter() && $user->organization() !== null;
    }

    public function update(User $user, JobPosting $job): Response
    {
        return ! $job->isPersonalTarget() && $this->isOrgRecruiter($user, $job)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, JobPosting $job): Response
    {
        $canManage = $this->update($user, $job);
        if ($canManage->denied()) {
            return $canManage;
        }

        return $job->status === JobStatus::Draft
            ? Response::allow()
            : Response::deny('Only draft jobs can be deleted. Close the job instead.');
    }

    /** The applicants of a job: only its organization's recruiters. */
    public function reviewApplications(User $user, JobPosting $job): Response
    {
        return $this->update($user, $job);
    }

    /** Candidates manage only their own private job targets. */
    public function manageTarget(User $user, JobPosting $job): Response
    {
        return $job->isPersonalTarget() && $job->created_by === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    private function isOrgRecruiter(User $user, JobPosting $job): bool
    {
        return $user->isRecruiter() && $user->belongsToOrganization($job->organization_id);
    }
}
