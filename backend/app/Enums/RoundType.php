<?php

namespace App\Enums;

/** The kinds of assessment round. Each is a timed set of questions; the type sets its label and defaults. */
enum RoundType: string
{
    case Aptitude = 'aptitude';
    case Technical = 'technical';
    case Interview = 'interview';

    public function label(): string
    {
        return match ($this) {
            self::Aptitude => 'Aptitude',
            self::Technical => 'Technical',
            self::Interview => 'Interview',
        };
    }
}
