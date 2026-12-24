<?php

namespace App\Policies;

use App\Models\AnalysisRun;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * An analysis quotes the candidate's resume, so only they can see it here. Others get 404.
 * (The analysis sent with an application is shown to the hiring team through the application.)
 */
class AnalysisRunPolicy
{
    public function view(User $user, AnalysisRun $run): Response
    {
        return $run->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $user, AnalysisRun $run): Response
    {
        $canView = $this->view($user, $run);
        if ($canView->denied()) {
            return $canView;
        }

        return $run->application_id === null
            ? Response::allow()
            : Response::deny('This estimate was sent with an application, so it stays with the application.');
    }
}
