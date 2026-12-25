<?php

namespace App\Actions\Assessments;

use App\Enums\AttemptStatus;
use App\Enums\AuditAction;
use App\Enums\QuestionType;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentAttempt;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Submits an attempt, once: by the candidate, or when its time runs out. Code marks what it can
 * mark exactly (choice answers, and questions left blank); written and code answers wait for a
 * person on the hiring team. Nothing about the application changes: people decide what's next.
 */
final class FinishAttempt
{
    /** @param 'candidate'|'time_up' $by */
    public function handle(AssessmentAttempt $attempt, string $by, ?User $actor = null): AssessmentAttempt
    {
        $finished = DB::transaction(function () use ($attempt, $by) {
            $current = AssessmentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== AttemptStatus::InProgress) {
                return null; // already submitted
            }

            $answers = $current->answers()->get()->keyBy('position');
            foreach ($current->questions() as $position => $question) {
                $answer = $answers->get($position) ?? self::newAnswer($current, $position);
                $answer->forceFill(self::autoMark($question, $answer))->save();
            }

            $current->forceFill([
                'status' => AttemptStatus::Submitted,
                // When time ran out, the attempt ended at its deadline, whenever this runs.
                'submitted_at' => $by === 'time_up' && $current->deadline_at?->isPast() ? $current->deadline_at : now(),
                'submitted_by' => $by,
            ])->save();
            self::recalculate($current);

            return $current;
        });

        if ($finished) {
            $answered = $finished->answers()->get()->filter(fn (AssessmentAnswer $a) => self::isAnswered($a))->count();
            Audit::record(AuditAction::AssessmentSubmitted, $finished, [
                'by' => $by,
                'answered' => $answered,
                'questions' => count($finished->questions()),
            ], $actor);
        }

        return $attempt->fresh();
    }

    /** Totals the marks given so far. Answers still to be marked count as nothing until they are. */
    public static function recalculate(AssessmentAttempt $attempt): void
    {
        $total = (float) $attempt->answers()->whereNotNull('marks_awarded')->sum('marks_awarded');
        $attempt->forceFill(['marks_awarded' => round($total, 2)])->save();
    }

    public static function isAnswered(AssessmentAnswer $answer): bool
    {
        return ($answer->selected_options ?? []) !== [] || trim((string) $answer->text) !== '';
    }

    public static function newAnswer(AssessmentAttempt $attempt, int $position): AssessmentAnswer
    {
        $answer = new AssessmentAnswer;
        $answer->forceFill(['assessment_attempt_id' => $attempt->id, 'position' => $position]);

        return $answer;
    }

    /**
     * Marks for what code can judge: a choice answer is right only if it picks exactly the
     * correct options (no part marks), and a blank answer gets nothing. Anything else is left
     * for a person.
     *
     * @param  array<string, mixed>  $question  a paper item
     * @return array<string, mixed>
     */
    private static function autoMark(array $question, AssessmentAnswer $answer): array
    {
        $auto = fn (float $marks) => ['marks_awarded' => $marks, 'marked_by' => 'auto', 'marker_id' => null, 'marked_at' => now()];

        if (QuestionType::from($question['type'])->isChoice()) {
            $chosen = $answer->selected_options ?? [];
            $correct = $question['correct_options'] ?? [];
            sort($chosen);
            sort($correct);

            return $auto($chosen !== [] && $chosen === $correct ? (float) $question['marks'] : 0.0);
        }

        return self::isAnswered($answer) ? [] : $auto(0.0);
    }
}
