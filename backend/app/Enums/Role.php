<?php

namespace App\Enums;

enum Role: string
{
    case Candidate = 'candidate';
    case Recruiter = 'recruiter';
    case Admin = 'admin';

    /** Roles a person may pick when signing up. Admins are created only by seeders. */
    public static function selfRegistrable(): array
    {
        return [self::Candidate->value, self::Recruiter->value];
    }
}
