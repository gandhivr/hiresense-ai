<?php

namespace App\Enums;

/** Where a resume skill came from: the AI service, or the candidate while reviewing. */
enum SkillSource: string
{
    case Extracted = 'extracted';
    case Candidate = 'candidate';
}
