<?php

namespace App\Policies;

use App\Models\AiGeneration;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Practice sets and resume suggestions belong to the candidate who asked for them. A recruiter
 * summary belongs to the application, so the hiring team sees it and the candidate doesn't.
 * Anyone else gets 404, so nothing confirms the text exists.
 */
class AiGenerationPolicy
{
    public function view(User $user, AiGeneration $generation): Response
    {
        if ($generation->kind->forCandidate()) {
            return $generation->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
        }
        $application = $generation->application;

        return $application && Gate::forUser($user)->allows('review', $application)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /** Ticking off questions, dismissing suggestions, deleting: only the candidate's own. */
    public function update(User $user, AiGeneration $generation): Response
    {
        return $generation->kind->forCandidate() && $generation->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, AiGeneration $generation): Response
    {
        return $this->update($user, $generation);
    }
}
