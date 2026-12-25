<?php

namespace App\Enums;

/**
 * Where an assessment attempt stands. "Expired" isn't stored: it is an invitation whose start
 * deadline has passed (AssessmentAttempt::displayStatus).
 */
enum AttemptStatus: string
{
    case Invited = 'invited';
    case InProgress = 'in_progress';
    case Submitted = 'submitted';
}
