<?php

namespace App\Services\Ai;

use App\Enums\QuestionType;
use App\Http\Requests\Assessments\QuestionRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reads the questions a language model drafted, in the shape the question form takes. One the form
 * would refuse is left out: nobody should be offered a draft they can't add.
 */
final class DraftedQuestions
{
    private const ABOUT = ['resume', 'gap', 'skill', 'responsibility'];

    private const CHECKED = ['agreed', 'disagreed', 'not_checked'];

    private const SOURCE_RESULTS = ['supported', 'not_found', 'no_documentation', 'not_checked'];

    /** @return array{questions: list<array<string, mixed>>, dropped: int} */
    public static function parse(mixed $items, bool $interview, int $dropped = 0): array
    {
        $given = collect(is_array($items) ? $items : [])->filter(fn ($q) => is_array($q))->take(8);
        $questions = $given->map(fn ($q) => self::one($q, $interview))->filter()->values();

        return ['questions' => $questions->all(), 'dropped' => $dropped + $given->count() - $questions->count()];
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>|null
     */
    private static function one(array $q, bool $interview): ?array
    {
        $choice = ($q['type'] ?? null) === QuestionType::SingleChoice->value;
        if ($interview && $choice) {
            return null; // an interview is answered in writing
        }
        $points = collect(is_array($q['key_points'] ?? null) ? $q['key_points'] : [])
            ->filter(fn ($p) => is_array($p) && is_string($p['text'] ?? null))
            ->take(10)
            ->map(fn ($p) => ['text' => Str::limit(trim($p['text']), 300, ''), 'marks' => 1])
            ->values();
        $options = collect(is_array($q['options'] ?? null) ? $q['options'] : [])
            ->filter(fn ($o) => is_string($o) && trim($o) !== '')
            ->take(8)
            ->map(fn ($o) => Str::limit(trim($o), 500, ''))
            ->values();
        $input = [
            'type' => $q['type'] ?? null,
            'topic' => is_string($q['topic'] ?? null) ? Str::limit($q['topic'], 80, '') : null,
            'body' => $q['body'] ?? null,
            'marks' => $choice ? 1 : max(1, $points->count()),
            'options' => $choice ? $options->all() : null,
            'correct' => $choice && is_int($q['correct_option'] ?? null) ? [$q['correct_option']] : null,
            'key_points' => $choice ? null : $points->all(),
            'code_language' => is_string($q['code_language'] ?? null) ? Str::limit($q['code_language'], 30, '') : null,
        ];
        try {
            QuestionRequest::validateInput($input);
        } catch (ValidationException) {
            return null;
        }

        $about = is_array($q['about'] ?? null) ? $q['about'] : [];

        return $input + [
            'about' => in_array($about['kind'] ?? null, self::ABOUT, true) && is_string($about['text'] ?? null)
                ? ['kind' => $about['kind'], 'text' => Str::limit($about['text'], 600, '')]
                : null,
            'reason' => $choice && is_string($q['reason'] ?? null) ? Str::limit($q['reason'], 300, '') : null,
            // Whether the model picked the same option again without seeing the key. A hint, not proof.
            'checked' => $choice ? (in_array($q['checked'] ?? null, self::CHECKED, true) ? $q['checked'] : 'not_checked') : null,
            'source' => self::source($q['source'] ?? null),
        ];
    }

    /**
     * What official documentation says about the answer. The page is a link for a person to open,
     * so only an https address is kept.
     *
     * @return array<string, string|null>|null
     */
    private static function source(mixed $source): ?array
    {
        if (! is_array($source) || ! in_array($source['result'] ?? null, self::SOURCE_RESULTS, true)) {
            return null;
        }
        $text = fn (string $key, int $length) => is_string($source[$key] ?? null) ? Str::limit($source[$key], $length, '') : null;
        $found = $source['result'] === 'supported' && str_starts_with((string) ($source['url'] ?? ''), 'https://');

        return [
            'result' => $source['result'] === 'supported' && ! $found ? 'not_found' : $source['result'],
            'source' => $found ? $text('source', 100) : null,
            'title' => $found ? $text('title', 200) : null,
            'url' => $found ? $text('url', 500) : null,
            'quote' => $found ? $text('quote', 400) : null,
        ];
    }
}
