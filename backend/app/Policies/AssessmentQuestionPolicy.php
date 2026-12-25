<?php

namespace App\Policies;

use App\Models\AssessmentQuestion;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** A question bank belongs to an organization: only its recruiters see or change its questions. */
class AssessmentQuestionPolicy
{
    public function manage(User $user, AssessmentQuestion $question): Response
    {
        return $user->isRecruiter() && $user->belongsToOrganization($question->organization_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
