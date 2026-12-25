<?php

namespace App\Enums;

/** The kinds of question in a question bank. Choice questions are marked by code; the rest by a person. */
enum QuestionType: string
{
    case SingleChoice = 'single_choice';
    case MultipleChoice = 'multiple_choice';
    case ShortText = 'short_text';
    case LongText = 'long_text';
    case Code = 'code';

    public function isChoice(): bool
    {
        return $this === self::SingleChoice || $this === self::MultipleChoice;
    }

    /** The longest answer a candidate can give. */
    public function maxAnswerLength(): int
    {
        return match ($this) {
            self::ShortText => 2000,
            self::LongText => 10000,
            self::Code => 20000,
            default => 0,
        };
    }
}
