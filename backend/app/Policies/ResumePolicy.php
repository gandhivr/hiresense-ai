<?php

namespace App\Policies;

use App\Models\Resume;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Resumes are visible only to their owner. Others get 404, never a hint that it exists.
 * Recruiters never read a candidate's resumes directly: an application carries its own copy
 * of the one that was sent (see ApplicationPolicy).
 */
class ResumePolicy
{
    public function view(User $user, Resume $resume): Response
    {
        return $resume->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, Resume $resume): Response
    {
        return $this->view($user, $resume);
    }

    public function delete(User $user, Resume $resume): Response
    {
        return $this->view($user, $resume);
    }
}
