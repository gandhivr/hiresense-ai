<?php

namespace Tests\Feature\Assessments;

use App\Enums\ApplicationStage;
use App\Enums\AuditAction;
use App\Models\Application;
use App\Models\AssessmentAttempt;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\User;
use App\Notifications\AssessmentInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/** A retest is the hiring team's decision, has a reason, and never touches the earlier try. */
class RetestTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private const REASON = 'Their internet stopped halfway';

    private User $recruiter;

    private JobPosting $job;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(recruiter: $this->recruiter);
        $this->application = $this->applyTo($this->job);
    }

    /** @param array<string, mixed> $settings */
    private function roundWith(int $questions, array $settings = []): int
    {
        $ids = [];
        for ($i = 1; $i <= $questions; $i++) {
            $ids[] = $this->choiceQuestion($this->recruiter, "Question {$i}: what is {$i} + 0?", ['99', (string) $i], [1]);
        }

        return $this->addRound($this->recruiter, $this->job, $ids, $settings);
    }

    private function asCandidate(): static
    {
        return $this->actingAs($this->application->candidate)->fromSpa();
    }

    /** Starts and submits; returns the questions that were given. */
    private function take(int $attemptId, bool $answerFirst = false): array
    {
        $bodies = $this->asCandidate()->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk()->json('data.questions.*.body');
        if ($answerFirst) {
            $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['b']])->assertOk();
        }
        $this->postJson("/api/v1/assessments/{$attemptId}/submit")->assertOk();

        return $bodies;
    }

    private function inviteAgain(int $roundId, array $extra = [])
    {
        return $this->actingAs($this->recruiter)->fromSpa()
            ->postJson("/api/v1/recruiter/applications/{$this->application->id}/assessments", ['round_id' => $roundId, ...$extra]);
    }

    public function test_a_retest_needs_a_reason_and_keeps_the_first_try(): void
    {
        $round = $this->roundWith(1);
        $first = $this->invite($this->recruiter, $this->application, $round);

        // Not while the first is still open, whatever the reason.
        $this->inviteAgain($round, ['retest_reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('round_id');
        $this->take($first, answerFirst: true);

        $this->inviteAgain($round)->assertUnprocessable()->assertJsonValidationErrors('retest_reason');
        $this->inviteAgain($round, ['retest_reason' => '   '])->assertUnprocessable()->assertJsonValidationErrors('retest_reason');
        $second = $this->inviteAgain($round, ['retest_reason' => self::REASON])->assertCreated()
            ->assertJsonPath('data.try_number', 2)
            ->assertJsonPath('data.retest_reason', self::REASON)
            ->json('data.id');
        $this->assertNotSame($first, $second);
        $this->take($second);

        // Both tries are there, each with its own marks.
        $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/applications/{$this->application->id}/assessments")
            ->assertJsonPath('data.attempts.*.try_number', [1, 2])
            ->assertJsonPath('data.attempts.0.marks.awarded', 1)
            ->assertJsonPath('data.attempts.1.marks.awarded', 0);
        $this->getJson("/api/v1/recruiter/assessments/{$first}")
            ->assertJsonPath('data.try_number', 1)
            ->assertJsonPath('data.questions.0.answer.selected_options', ['b'])
            ->assertJsonPath('data.tries.*.id', [$first, $second]);
        $this->assertSame('applied', $this->application->fresh()->stage->value);

        // A third works the same way.
        $this->inviteAgain($round, ['retest_reason' => 'Power cut'])->assertCreated()->assertJsonPath('data.try_number', 3);
    }

    public function test_the_candidate_is_told_it_is_a_retest_but_not_the_teams_reason(): void
    {
        $round = $this->roundWith(1);
        $this->take($this->invite($this->recruiter, $this->application, $round));
        $second = $this->inviteAgain($round, ['retest_reason' => self::REASON])->assertCreated()->json('data.id');

        $seen = $this->asCandidate()->getJson('/api/v1/assessments')->assertOk()->assertJsonPath('data.*.try_number', [2, 1]);
        $detail = $this->getJson("/api/v1/assessments/{$second}")->assertOk()->assertJsonPath('data.try_number', 2);
        $this->assertStringNotContainsString(self::REASON, $seen->getContent().$detail->getContent());

        $mails = Notification::sent($this->application->candidate, AssessmentInvitationNotification::class)
            ->map(fn ($n) => implode(' ', $n->toMail($this->application->candidate)->introLines));
        $this->assertStringContainsString('take an assessment again', $mails->last());
        $this->assertStringNotContainsString('again', $mails->first());
        $this->assertStringNotContainsString(self::REASON, $mails->last());

        // The activity log says which try it was, never the words.
        $log = AuditLog::where('action', AuditAction::AssessmentInvited)->latest('id')->first();
        $this->assertSame(2, $log->properties['try']);
        $this->assertStringNotContainsString(self::REASON, json_encode($log->properties));
    }

    public function test_a_retest_gives_new_questions_while_the_round_has_them(): void
    {
        $round = $this->roundWith(3, ['question_count' => 2]);
        $first = $this->take($this->invite($this->recruiter, $this->application, $round));
        $this->assertSame(['Question 1: what is 1 + 0?', 'Question 2: what is 2 + 0?'], $first);

        // One is new; the other has to repeat. They stay in the round's order.
        $again = $this->take($this->inviteAgain($round, ['retest_reason' => self::REASON])->assertCreated()->json('data.id'));
        $this->assertSame(['Question 1: what is 1 + 0?', 'Question 3: what is 3 + 0?'], $again);
    }

    public function test_an_expired_or_cancelled_retest_leaves_the_first_try_alone(): void
    {
        $round = $this->roundWith(1);
        $first = $this->invite($this->recruiter, $this->application, $round);
        $this->take($first);

        $second = $this->inviteAgain($round, ['retest_reason' => self::REASON, 'days' => 1])->assertCreated()->json('data.id');
        $this->travel(25)->hours();
        // Sending an expired retest again is the same try, for the same reason.
        $this->inviteAgain($round)->assertCreated()
            ->assertJsonPath('data.id', $second)
            ->assertJsonPath('data.try_number', 2)
            ->assertJsonPath('data.retest_reason', self::REASON);

        $this->deleteJson("/api/v1/recruiter/assessments/{$second}")->assertNoContent();
        $this->assertSame([$first], AssessmentAttempt::pluck('id')->all());
        $this->inviteAgain($round, ['retest_reason' => self::REASON])->assertCreated()->assertJsonPath('data.try_number', 2);
    }

    public function test_only_the_jobs_team_can_allow_one_and_not_on_a_closed_application(): void
    {
        $round = $this->roundWith(1);
        $this->take($this->invite($this->recruiter, $this->application, $round));
        $body = ['round_id' => $round, 'retest_reason' => self::REASON];
        $url = "/api/v1/recruiter/applications/{$this->application->id}/assessments";

        $this->asCandidate()->postJson($url, $body)->assertForbidden();
        $this->actingAs($this->recruiterWithOrg('Another Co'))->fromSpa()->postJson($url, $body)->assertNotFound();

        $this->application->forceFill(['stage' => ApplicationStage::Rejected])->save();
        $this->inviteAgain($round, $body)->assertUnprocessable()->assertJsonValidationErrors('round_id');
        $this->assertSame(1, AssessmentAttempt::count());
    }
}
