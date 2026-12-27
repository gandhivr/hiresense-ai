<?php

namespace App\Actions\Assessments;

use App\Enums\AttemptStatus;
use App\Enums\AuditAction;
use App\Enums\QuestionType;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentQuestion;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The candidate's side of an assessment: start it, save answers as they go, submit. In an
 * interview round they get one question at a time and can't go back. The timer
 * is the server's: the deadline is fixed when they start, answers after it (and its short
 * grace) are refused, and an attempt whose time has run out is submitted as it stands.
 * The caller has already checked that this candidate may take the attempt.
 */
final class TakeAssessment
{
    public function __construct(private readonly FinishAttempt $finish) {}

    /** Draws the questions and starts the timer. Starting again returns the same attempt. */
    public function start(AssessmentAttempt $attempt, User $candidate): AssessmentAttempt
    {
        $startedNow = false;

        DB::transaction(function () use ($attempt, &$startedNow) {
            $current = AssessmentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($current->status === AttemptStatus::InProgress) {
                return; // a second click, or another tab: same paper, same deadline
            }
            if ($current->status === AttemptStatus::Submitted) {
                throw ValidationException::withMessages(['attempt' => 'You have already submitted this assessment.']);
            }
            if ($current->isExpired()) {
                throw ValidationException::withMessages(['attempt' => 'This invitation has expired. Ask the hiring team if you would like a new one.']);
            }
            if (! $current->application->stage->canWithdraw()) {
                throw ValidationException::withMessages(['attempt' => 'This application is closed, so the assessment can’t be taken.']);
            }

            $round = $current->round()->with('questions')->first();
            $pool = $round?->questions ?? collect();
            $prepared = $current->prepared ?? [];
            if ($pool->isEmpty() && $prepared === []) {
                throw ValidationException::withMessages(['attempt' => 'This assessment has no questions yet. The hiring team needs to add them first.']);
            }

            // A retest gets questions they haven't had yet first, as far as the round has them.
            $seen = $this->questionsSeenBefore($current);
            [$again, $fresh] = ($round->shuffle ? $pool->shuffle() : $pool)->partition(fn (AssessmentQuestion $q) => in_array($q->id, $seen, true));
            $drawn = $fresh->concat($again)->take($round->drawCount($pool->count()));
            $drawn = ($round->shuffle ? $drawn->shuffle() : $drawn->sortBy(fn (AssessmentQuestion $q) => $q->pivot->position))->values();
            // The questions everyone gets, then the ones prepared for this applicant.
            $paper = [...$drawn->map(fn (AssessmentQuestion $q) => $q->toPaperItem($round->shuffle))->all(), ...$prepared];
            $now = now();

            $current->forceFill([
                'status' => AttemptStatus::InProgress,
                'paper' => $paper,
                'marks_available' => array_sum(array_column($paper, 'marks')),
                'started_at' => $now,
                'deadline_at' => $now->copy()->addMinutes($current->minutesAllowed()),
            ])->save();
            $startedNow = true;
        });

        $attempt->refresh();
        if ($startedNow) {
            Audit::record(AuditAction::AssessmentStarted, $attempt, [
                'round_type' => $attempt->round_type->value,
                'questions' => count($attempt->questions()),
            ], $candidate);
        }

        return $attempt;
    }

    /**
     * Saves one answer, replacing what was saved before for that question.
     *
     * @param  array{selected_options?: list<string>|null, text?: string|null}  $input
     */
    public function saveAnswer(AssessmentAttempt $attempt, int $position, array $input, User $candidate, ?string $window = null): AssessmentAnswer
    {
        if ($attempt->isPastDeadline()) {
            $this->finish->handle($attempt, 'time_up', $candidate);
            throw ValidationException::withMessages(['answer' => 'Time is up. Your answers were submitted as they were.']);
        }

        $question = $attempt->questions()[$position] ?? null;
        if ($attempt->status === AttemptStatus::InProgress && $question === null) {
            throw ValidationException::withMessages(['answer' => 'There is no such question in this assessment.']);
        }
        $values = $question === null ? [] : $this->normalise(QuestionType::from($question['type']), $question, $input);

        // The attempt row is locked, so saves are one at a time and none can slip in after a
        // submit that is running at the same moment.
        return DB::transaction(function () use ($attempt, $position, $values, $window) {
            $current = AssessmentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== AttemptStatus::InProgress) {
                throw ValidationException::withMessages(['answer' => 'This assessment isn’t open for answers.']);
            }

            MonitorAttempt::checkWindow($current, $window);
            if ($current->isOneAtATime() && $position !== $current->current_position) {
                throw ValidationException::withMessages(['position' => 'You’re on another question now, so this answer can’t be changed.']);
            }

            $answer = $current->answers()->where('position', $position)->first()
                ?? FinishAttempt::newAnswer($current, $position);
            $answer->forceFill($values)->save();

            return $answer;
        });
    }

    /**
     * Leaves question $position for the next one, for good. Asking twice (a double click, or a
     * retried request) moves on once.
     */
    public function next(AssessmentAttempt $attempt, int $position, User $candidate, ?string $window = null): AssessmentAttempt
    {
        if ($attempt->isPastDeadline()) {
            return $this->finish->handle($attempt, 'time_up', $candidate);
        }

        DB::transaction(function () use ($attempt, $position, $window) {
            $current = AssessmentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== AttemptStatus::InProgress || ! $current->isOneAtATime()) {
                throw ValidationException::withMessages(['answer' => 'This assessment isn’t open for answers.']);
            }
            MonitorAttempt::checkWindow($current, $window);
            if ($position < $current->current_position) {
                return; // already moved on
            }
            if ($position > $current->current_position || $position >= count($current->questions()) - 1) {
                throw ValidationException::withMessages(['position' => 'There is no next question from here.']);
            }
            $current->forceFill(['current_position' => $position + 1])->save();
        });

        return $attempt->refresh();
    }

    /**
     * Submits. At or after the deadline (the page submits by itself when the timer ends) it
     * counts as time running out, which it did.
     */
    public function submit(AssessmentAttempt $attempt, User $candidate): AssessmentAttempt
    {
        if ($attempt->status === AttemptStatus::Submitted) {
            return $attempt;
        }
        if ($attempt->status !== AttemptStatus::InProgress) {
            throw ValidationException::withMessages(['attempt' => 'This assessment hasn’t been started.']);
        }
        $timeUp = $attempt->deadline_at !== null && now()->greaterThanOrEqualTo($attempt->deadline_at);

        return $this->finish->handle($attempt, $timeUp ? 'time_up' : 'candidate', $candidate);
    }

    /** @return list<int> bank questions in this candidate's earlier tries at the same round */
    private function questionsSeenBefore(AssessmentAttempt $attempt): array
    {
        if ($attempt->try_number === 1) {
            return [];
        }

        return AssessmentAttempt::where('application_id', $attempt->application_id)
            ->where('assessment_round_id', $attempt->assessment_round_id)
            ->where('try_number', '<', $attempt->try_number)
            ->get()
            ->flatMap(fn (AssessmentAttempt $a) => array_column($a->questions(), 'question_id'))
            ->filter() // questions prepared for one applicant aren't from the bank
            ->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $question  a paper item
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalise(QuestionType $type, array $question, array $input): array
    {
        if ($type->isChoice()) {
            $ids = array_column($question['options'] ?? [], 'id');
            $chosen = array_values(array_unique(array_map('strval', $input['selected_options'] ?? [])));
            if (array_diff($chosen, $ids) !== []) {
                throw ValidationException::withMessages(['selected_options' => 'Choose from the options given.']);
            }
            if ($type === QuestionType::SingleChoice && count($chosen) > 1) {
                throw ValidationException::withMessages(['selected_options' => 'Choose one option.']);
            }

            return ['selected_options' => $chosen, 'text' => null];
        }

        $text = (string) ($input['text'] ?? '');
        if (mb_strlen($text) > $type->maxAnswerLength()) {
            throw ValidationException::withMessages(['text' => 'This answer is longer than '.number_format($type->maxAnswerLength()).' characters.']);
        }

        return ['selected_options' => null, 'text' => $text];
    }
}
