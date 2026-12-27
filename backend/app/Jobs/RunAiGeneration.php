<?php

namespace App\Jobs;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionType;
use App\Http\Requests\Assessments\QuestionRequest;
use App\Models\AiGeneration;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiRequestRejected;
use App\Services\Ai\LlmPayload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Asks the AI service's language model to write one piece of text, and stores it with its model and prompt version. */
class RunAiGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** A local model may need a minute to load before it answers. Keep below the queue's retry_after. */
    public int $timeout = 240;

    public const UNAVAILABLE_MESSAGE = 'The AI model isn’t available right now, so nothing was written. Try again in a few minutes.';

    public const STOPPED_MESSAGE = 'The AI model stopped responding, so some answers have no suggestion. Try again in a few minutes.';

    public const GONE_MESSAGE = 'What this was based on has been deleted or changed, so nothing was written.';

    private const CATEGORIES = ['technical', 'behavioural', 'scenario'];

    private const FOCUS_TYPES = ['skill', 'responsibility', 'general'];

    private const GAP_STATUSES = ['missing', 'weak', 'unclear'];

    private const VERDICTS = ['covered', 'partly', 'not_covered', 'unclear'];

    private const ABOUT = ['resume', 'gap', 'responsibility'];

    private const CHECKED = ['agreed', 'disagreed', 'not_checked'];

    public function __construct(public int $generationId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [20, 60];
    }

    public function handle(AiClient $ai): void
    {
        $generation = AiGeneration::find($this->generationId);
        if (! $generation || $generation->status->isFinished()) {
            return;
        }

        if ($generation->kind === AiGenerationKind::AnswerMarks) {
            $this->suggestNextMark($generation, $ai);

            return;
        }

        $payload = LlmPayload::for($generation);
        if ($payload === null) {
            $this->markFailed($generation, self::GONE_MESSAGE);

            return;
        }

        $generation->forceFill(['status' => AnalysisStatus::Running, 'started_at' => $generation->started_at ?? now()])->save();

        try {
            $result = $ai->llm($generation->kind, $payload, $generation->correlation_id);
        } catch (AiRequestRejected $e) {
            // Switched off, declined, or no usable answer after the service's own retry: final.
            $this->markFailed($generation, $e->getMessage());

            return;
        }

        $this->store($generation, $result);
    }

    public function failed(?Throwable $e): void
    {
        $generation = AiGeneration::find($this->generationId);
        if ($generation && ! $generation->status->isFinished()) {
            $this->markFailed($generation, ($generation->content['items'] ?? []) === [] ? self::UNAVAILABLE_MESSAGE : self::STOPPED_MESSAGE);
        }
    }

    /**
     * Suggested marks go one answer per job, each queueing the next: a slow local model never
     * runs into the timeout, a retry repeats one answer only, and the page shows each suggestion
     * as it arrives. An answer the model can't handle gets a message and the rest go on.
     */
    private function suggestNextMark(AiGeneration $generation, AiClient $ai): void
    {
        $attempt = $generation->assessmentAttempt;
        if (! $attempt || $attempt->status !== AttemptStatus::Submitted) {
            $this->markFailed($generation, self::GONE_MESSAGE);

            return;
        }

        $positions = $generation->content['positions'] ?? [];
        $items = $generation->content['items'] ?? [];
        $left = array_values(array_diff($positions, array_column($items, 'position')));
        $meta = [];

        if ($left !== []) {
            $generation->forceFill(['status' => AnalysisStatus::Running, 'started_at' => $generation->started_at ?? now()])->save();
            $payload = LlmPayload::answer($attempt, $left[0]);
            try {
                $result = $payload === null ? null : $ai->llm($generation->kind, $payload, $generation->correlation_id);
                $items[] = ['position' => $left[0]] + ($result === null ? ['error' => self::GONE_MESSAGE] : self::suggestion($result, $payload));
                $meta = is_array($result['meta'] ?? null) ? self::writer($result['meta']) : [];
            } catch (AiRequestRejected $e) {
                if ($e->errorCode === 'llm_disabled') {
                    $this->markFailed($generation, $e->getMessage());

                    return;
                }
                $items[] = ['position' => $left[0], 'error' => Str::limit($e->getMessage(), 250)];
            }
            $generation->forceFill(['content' => ['positions' => $positions, 'items' => $items]] + $meta)->save();
        }

        if (count($left) > 1) {
            self::dispatch($generation->id);
        } elseif (collect($items)->every(fn ($i) => isset($i['error']))) {
            $this->markFailed($generation, $items[0]['error'] ?? self::GONE_MESSAGE);
        } else {
            $generation->forceFill(['status' => AnalysisStatus::Completed, 'error_message' => null, 'completed_at' => now()])->save();
        }
    }

    private function markFailed(AiGeneration $generation, string $message): void
    {
        $generation->forceFill([
            'status' => AnalysisStatus::Failed,
            'error_message' => Str::limit($message, 250),
            'completed_at' => now(),
        ])->save();
    }

    /** @param array<string, mixed> $result */
    private function store(AiGeneration $generation, array $result): void
    {
        $meta = is_array($result['meta'] ?? null) ? $result['meta'] : [];

        DB::transaction(function () use ($generation, $result, $meta) {
            $content = null;
            match ($generation->kind) {
                AiGenerationKind::InterviewQuestions => $this->storeQuestions($generation, $result['questions'] ?? []),
                AiGenerationKind::ResumeSuggestions => $content = [
                    'suggestions' => self::suggestions($result['suggestions'] ?? []),
                    'dropped' => (int) ($meta['dropped'] ?? 0),
                ],
                AiGenerationKind::RecruiterSummary => $content = self::summary($result) + ['dropped' => (int) ($meta['dropped'] ?? 0)],
                AiGenerationKind::AssessmentSummary => $content = self::assessmentNotes($result, count($generation->assessmentAttempt?->questions() ?? [])) + [
                    'dropped' => (int) ($meta['dropped'] ?? 0),
                    // The marks it describes, so the page can say when they have changed since.
                    'marks_awarded' => $generation->assessmentAttempt?->marks_awarded,
                ],
                AiGenerationKind::InterviewDraft, AiGenerationKind::QuestionDrafts => $content = ($generation->content ?? [])
                    + self::drafts($result['questions'] ?? [], $generation->kind === AiGenerationKind::InterviewDraft, (int) ($meta['dropped'] ?? 0)),
                AiGenerationKind::AnswerMarks => null, // stored answer by answer in suggestNextMark()
            };

            $generation->forceFill([
                'status' => AnalysisStatus::Completed,
                'content' => $content,
                'error_message' => null,
                'completed_at' => now(),
            ] + self::writer($meta))->save();
        });
    }

    /**
     * Which model and prompt wrote it.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, string|null>
     */
    private static function writer(array $meta): array
    {
        return [
            'provider' => Str::limit((string) ($meta['provider'] ?? ''), 20, '') ?: null,
            'model' => Str::limit((string) ($meta['model'] ?? ''), 80, '') ?: null,
            'prompt_version' => Str::limit((string) ($meta['prompt_version'] ?? ''), 20, '') ?: null,
        ];
    }

    private function storeQuestions(AiGeneration $generation, mixed $questions): void
    {
        $generation->questions()->delete(); // a retried attempt starts clean
        $rows = collect(is_array($questions) ? $questions : [])
            ->filter(fn ($q) => is_array($q) && in_array($q['category'] ?? null, self::CATEGORIES, true) && is_string($q['question'] ?? null))
            ->take(12)
            ->values();
        foreach ($rows as $i => $q) {
            $generation->questions()->forceCreate([
                'position' => $i,
                'category' => $q['category'],
                'focus_type' => in_array($q['focus_type'] ?? null, self::FOCUS_TYPES, true) ? $q['focus_type'] : 'general',
                'focus' => is_string($q['focus'] ?? null) ? Str::limit($q['focus'], 300, '') : null,
                'question' => Str::limit($q['question'], 600, ''),
                'why' => is_string($q['why'] ?? null) ? Str::limit($q['why'], 400, '') : null,
                'strong_answer' => self::strings($q['strong_answer'] ?? [], 5, 300),
            ]);
        }
    }

    /** @return list<array<string, string>> */
    private static function suggestions(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($s) => is_array($s) && is_string($s['original'] ?? null) && is_string($s['rewrite'] ?? null))
            ->take(8)
            ->map(fn ($s) => [
                'original' => Str::limit($s['original'], 600, ''),
                'section' => Str::limit((string) ($s['section'] ?? ''), 30, ''),
                'rewrite' => Str::limit($s['rewrite'], 600, ''),
                'why' => Str::limit((string) ($s['why'] ?? ''), 400, ''),
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private static function summary(array $result): array
    {
        return [
            'summary' => Str::limit((string) ($result['summary'] ?? ''), 1200, ''),
            'strengths' => collect(is_array($result['strengths'] ?? null) ? $result['strengths'] : [])
                ->filter(fn ($s) => is_array($s) && is_string($s['skill'] ?? null))
                ->take(6)
                ->map(fn ($s) => [
                    'skill' => Str::limit($s['skill'], 100, ''),
                    'point' => Str::limit((string) ($s['point'] ?? ''), 400, ''),
                    'evidence' => ParseResume::evidence([$s['evidence'] ?? null])[0] ?? null,
                ])
                ->values()
                ->all(),
            'gaps' => collect(is_array($result['gaps'] ?? null) ? $result['gaps'] : [])
                ->filter(fn ($g) => is_array($g) && is_string($g['skill'] ?? null))
                ->take(6)
                ->map(fn ($g) => [
                    'skill' => Str::limit($g['skill'], 100, ''),
                    'status' => in_array($g['status'] ?? null, self::GAP_STATUSES, true) ? $g['status'] : 'unclear',
                    'point' => Str::limit((string) ($g['point'] ?? ''), 400, ''),
                ])
                ->values()
                ->all(),
            'to_check' => self::strings($result['to_check'] ?? [], 4, 300),
        ];
    }

    /**
     * A suggested mark, checked against the marking guide that was sent: same key points, in
     * order, none worth more than the guide says, and the total added up here from those.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function suggestion(array $result, array $payload): array
    {
        $given = is_array($result['points'] ?? null) ? array_values($result['points']) : [];
        $points = [];
        foreach ($payload['key_points'] as $i => $point) {
            $p = is_array($given[$i] ?? null) ? $given[$i] : [];
            $verdict = in_array($p['verdict'] ?? null, self::VERDICTS, true) ? $p['verdict'] : 'unclear';
            $marks = in_array($verdict, ['covered', 'partly'], true) ? (float) ($p['marks'] ?? 0) : 0.0;
            $points[] = [
                'text' => $point['text'],
                'max' => (float) $point['marks'],
                'marks' => max(0.0, min((float) $point['marks'], $marks)),
                'verdict' => $verdict,
                'quote' => is_string($p['quote'] ?? null) ? Str::limit($p['quote'], 400, '') : null,
                'note' => Str::limit((string) ($p['note'] ?? ''), 300, ''),
            ];
        }

        return [
            'points' => $points,
            'marks' => floor(array_sum(array_column($points, 'marks')) * 2) / 2,
            'hidden_parts' => (int) ($result['hidden_parts'] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    private static function assessmentNotes(array $result, int $questions): array
    {
        $notes = fn (mixed $items, int $max, int $length) => collect(is_array($items) ? $items : [])
            ->filter(fn ($n) => is_array($n) && is_int($n['number'] ?? null) && $n['number'] >= 1 && $n['number'] <= $questions && is_string($n['point'] ?? null))
            ->take($max)
            ->map(fn ($n) => ['position' => $n['number'] - 1, 'point' => Str::limit($n['point'], $length)])
            ->values()
            ->all();

        return [
            'overview' => Str::limit((string) ($result['overview'] ?? ''), 2000, ''),
            'went_well' => $notes($result['went_well'] ?? [], 3, 300),
            'missed' => $notes($result['missed'] ?? [], $questions, 1500), // written by code, for every question
            'to_ask' => self::strings($result['to_ask'] ?? [], 3, 240),
        ];
    }

    /**
     * Drafted questions, in the shape the question form takes. One the form would refuse is left out:
     * nobody should be offered a draft they can't add.
     *
     * @return array{questions: list<array<string, mixed>>, dropped: int}
     */
    private static function drafts(mixed $items, bool $interview, int $dropped): array
    {
        $given = collect(is_array($items) ? $items : [])->filter(fn ($q) => is_array($q))->take(8);
        $questions = $given->map(fn ($q) => self::draft($q, $interview))->filter()->values();

        return ['questions' => $questions->all(), 'dropped' => $dropped + $given->count() - $questions->count()];
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>|null
     */
    private static function draft(array $q, bool $interview): ?array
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
        $input = [
            'type' => $q['type'] ?? null,
            'topic' => is_string($q['topic'] ?? null) ? Str::limit($q['topic'], 80, '') : null,
            'body' => $q['body'] ?? null,
            'marks' => $choice ? 1 : max(1, $points->count()),
            'options' => $choice ? self::strings($q['options'] ?? [], 8, 500) : null,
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
        ];
    }

    /** @return list<string> */
    private static function strings(mixed $items, int $max, int $length): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($s) => is_string($s) && trim($s) !== '')
            ->take($max)
            ->map(fn ($s) => Str::limit(trim($s), $length, ''))
            ->values()
            ->all();
    }
}
