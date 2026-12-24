<?php

namespace App\Enums;

/**
 * Where an application stands. Recruiters move it between the first five; only the candidate
 * can withdraw. A person always makes the change: nothing moves an application automatically.
 */
enum ApplicationStage: string
{
    case Applied = 'applied';
    case Reviewing = 'reviewing';
    case Interview = 'interview';
    case Offer = 'offer';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    /** @return list<string> Stages a recruiter may set. */
    public static function forRecruiters(): array
    {
        return [
            self::Applied->value,
            self::Reviewing->value,
            self::Interview->value,
            self::Offer->value,
            self::Rejected->value,
        ];
    }

    /** The candidate can withdraw at any point until the application is decided or already withdrawn. */
    public function canWithdraw(): bool
    {
        return ! in_array($this, [self::Rejected, self::Withdrawn], true);
    }
}
