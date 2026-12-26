<?php

namespace App\Actions\Assessments;

use App\Enums\ApplicationStage;
use App\Enums\AttemptStatus;
use App\Enums\AuditAction;
use App\Models\Application;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentRound;
use App\Models\User;
use App\Notifications\AssessmentInvitationNotification;
use App\Services\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The hiring team's side of assessments: invite an applicant to a round, cancel an invitation
 * that hasn't been started, and mark answers. Each is a person's decision and is logged with
 * who made it. Nothing invites, advances or rejects anyone automatically, whatever the marks.
 * The caller has already checked that the user may review this application.
 */
final class ReviewAssessments
{
    /**
     * Invites the applicant to a round. After they have submitted it, inviting them again is a
     * retest: a new try beside the earlier one, which needs the team's reason.
     */
    public function invite(
        Application $application,
        AssessmentRound $round,
        int $days,
        int $extraMinutes,
        User $actor,
        bool $monitored = false,
        ?string $retestReason = null,
    ): AssessmentAttempt {
        if ($round->job_posting_id !== $application->job_posting_id) {
            throw ValidationException::withMessages(['round_id' => 'That round belongs to another job.']);
        }
        if ($application->stage === ApplicationStage::Withdrawn) {
            throw ValidationException::withMessages(['round_id' => 'The candidate withdrew this application.']);
        }
        if ($application->stage === ApplicationStage::Rejected) {
            throw ValidationException::withMessages(['round_id' => 'This application is marked Not selected. Move it to another stage first.']);
        }
        $poolSize = $round->questions()->count();
        if ($poolSize === 0) {
            throw ValidationException::withMessages(['round_id' => 'Add questions to this round before inviting anyone.']);
        }

        // The application is locked, so two people inviting at once can't both add a try.
        $attempt = DB::transaction(function () use ($application, $round, $days, $extraMinutes, $actor, $monitored, $retestReason) {
            Application::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $latest = $application->attempts()->where('assessment_round_id', $round->id)->reorder('try_number', 'desc')->first();

            $attempt = $latest;
            if ($latest === null) {
                $attempt = (new AssessmentAttempt)->forceFill(['try_number' => 1]);
            } elseif ($latest->status === AttemptStatus::Submitted) {
                if (trim((string) $retestReason) === '') {
                    throw ValidationException::withMessages(['retest_reason' => 'Say why this applicant gets a retest.']);
                }
                $attempt = (new AssessmentAttempt)->forceFill([
                    'try_number' => $latest->try_number + 1,
                    'retest_reason' => trim((string) $retestReason),
                ]);
            } elseif (! $latest->isExpired()) {
                throw ValidationException::withMessages(['round_id' => 'This applicant already has an invitation to this round.']);
            }

            // An expired invitation that was never started is sent again as the same try.
            $attempt->forceFill([
                'application_id' => $application->id,
                'assessment_round_id' => $round->id,
                'invited_by' => $actor->id,
                'status' => AttemptStatus::Invited,
                'round_type' => $round->type,
                'round_title' => $round->title,
                'instructions' => $round->instructions,
                'duration_minutes' => $round->duration_minutes,
                'extra_minutes' => $extraMinutes,
                'monitored' => $monitored,
                'available_until' => now()->addDays($days),
            ])->save();

            return $attempt;
        });

        $application->candidate?->notify(new AssessmentInvitationNotification($attempt, $round->drawCount($poolSize)));
        Audit::record(AuditAction::AssessmentInvited, $attempt, [
            'application_id' => $application->id,
            'round_type' => $round->type->value,
            'days' => $days,
            'extra_minutes' => $extraMinutes,
            'monitored' => $monitored,
            'try' => $attempt->try_number,
        ], $actor);

        return $attempt;
    }

    /** Only an invitation that hasn't been started can be withdrawn; it is removed. */
    public function cancel(AssessmentAttempt $attempt, User $actor): void
    {
        if ($attempt->status !== AttemptStatus::Invited) {
            throw ValidationException::withMessages(['attempt' => 'The candidate has started this assessment, so it can’t be cancelled.']);
        }

        $applicationId = $attempt->application_id;
        $roundType = $attempt->round_type->value;
        $attempt->delete();
        Audit::record(AuditAction::AssessmentCancelled, $attempt, ['application_id' => $applicationId, 'round_type' => $roundType], $actor);
    }

    /** Sets the marks for one answer, in half marks, up to the question's marks. Overrides automatic marks too. */
    public function mark(AssessmentAttempt $attempt, int $position, float $marks, User $actor): AssessmentAttempt
    {
        if ($attempt->status !== AttemptStatus::Submitted) {
            throw ValidationException::withMessages(['marks' => 'Answers can be marked once the assessment is submitted.']);
        }
        $question = $attempt->questions()[$position] ?? null;
        if ($question === null) {
            throw ValidationException::withMessages(['marks' => 'There is no such question in this assessment.']);
        }
        $max = (float) $question['marks'];
        if ($marks < 0 || $marks > $max || fmod($marks * 2, 1.0) !== 0.0) {
            throw ValidationException::withMessages(['marks' => 'Give between 0 and '.self::format($max).' marks, in steps of 0.5.']);
        }

        $answer = $attempt->answers()->where('position', $position)->first() ?? FinishAttempt::newAnswer($attempt, $position);
        $previous = $answer->marks_awarded;
        $answer->forceFill([
            'marks_awarded' => $marks,
            'marked_by' => 'recruiter',
            'marker_id' => $actor->id,
            'marked_at' => now(),
        ])->save();
        FinishAttempt::recalculate($attempt);

        Audit::record(AuditAction::AssessmentMarked, $attempt, [
            'question' => $position + 1,
            'marks' => $marks,
            'previous' => $previous,
            'ai_suggested' => collect($attempt->markSuggestions?->content['items'] ?? [])->firstWhere('position', $position)['marks'] ?? null,
        ], $actor);

        return $attempt->fresh();
    }

    public static function format(float $marks): string
    {
        return rtrim(rtrim(number_format($marks, 1, '.', ''), '0'), '.');
    }
}
