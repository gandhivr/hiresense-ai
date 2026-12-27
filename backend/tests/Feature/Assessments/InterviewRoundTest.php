<?php

namespace Tests\Feature\Assessments;

use App\Actions\Account\ExportAccountData;
use App\Models\Application;
use App\Models\AssessmentAttempt;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\PreparedQuestion;
use App\Models\User;
use App\Notifications\AssessmentInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/**
 * The written interview: questions prepared for one applicant, asked one at a time with no way
 * back. The candidate never sees the prepared list or a question before its turn.
 */
class InterviewRoundTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private User $recruiter;

    private JobPosting $job;

    private Application $application;

    private int $round;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(recruiter: $this->recruiter);
        $this->application = $this->applyTo($this->job, 'Asha Fictional');
        $this->round = $this->addRound($this->recruiter, $this->job, [], ['type' => 'interview', 'title' => 'Written interview']);
    }

    private function asRecruiter(): static
    {
        return $this->actingAs($this->recruiter)->fromSpa();
    }

    private function asCandidate(): static
    {
        return $this->actingAs($this->application->candidate)->fromSpa();
    }

    private function listUrl(string $end = ''): string
    {
        return "/api/v1/recruiter/applications/{$this->application->id}/rounds/{$this->round}/questions{$end}";
    }

    /** @return array<string, mixed> */
    private function question(string $body, array $changes = []): array
    {
        return ['type' => 'long_text', 'topic' => 'Python', 'body' => $body, 'marks' => 2, 'key_points' => [
            ['text' => 'Explains the choice', 'marks' => 1], ['text' => 'Names a problem', 'marks' => 1],
        ], ...$changes];
    }

    private function prepare(string $body, array $changes = []): int
    {
        return $this->asRecruiter()->postJson($this->listUrl(), $this->question($body, $changes))->assertCreated()->json('data.id');
    }

    /** An interview with 3 questions, started. */
    private function started(): int
    {
        foreach (['First?', 'Second?', 'Third?'] as $body) {
            $this->prepare($body);
        }
        $id = $this->invite($this->recruiter, $this->application, $this->round);
        $this->asCandidate()->postJson("/api/v1/assessments/{$id}/start")->assertOk();

        return $id;
    }

    private function next(int $attempt, int $position): TestResponse
    {
        return $this->asCandidate()->postJson("/api/v1/assessments/{$attempt}/next", ['position' => $position]);
    }

    public function test_the_team_prepares_edits_orders_and_removes_questions(): void
    {
        $first = $this->prepare('First?');
        $second = $this->prepare('Second?');
        $third = $this->prepare('Third?');

        $this->putJson("/api/v1/recruiter/prepared-questions/{$first}", $this->question('First, but clearer?'))->assertOk()->assertJsonPath('data.body', 'First, but clearer?');
        $this->putJson($this->listUrl('/order'), ['ids' => [$third, $first, $second]])->assertNoContent();
        $this->putJson($this->listUrl('/order'), ['ids' => [$third, $first]])->assertUnprocessable();
        $this->deleteJson("/api/v1/recruiter/prepared-questions/{$second}")->assertNoContent();

        $this->getJson($this->listUrl())->assertOk()
            ->assertJsonPath('data.candidate', 'Asha Fictional')
            ->assertJsonPath('data.round.common_questions', 0)
            ->assertJsonPath('data.latest_attempt', null)
            ->assertJsonPath('data.questions.*.body', ['Third?', 'First, but clearer?']);
        $this->assertSame(['added', 'added', 'added', 'edited', 'removed'],
            AuditLog::where('action', 'assessment.interview_prepared')->orderBy('id')->get()->pluck('properties.change')->all());
    }

    public function test_prepared_questions_are_written_ones_and_there_is_a_limit(): void
    {
        $this->asRecruiter()->postJson($this->listUrl(), [
            'type' => 'single_choice', 'body' => 'Which?', 'marks' => 1, 'options' => ['a', 'b'], 'correct' => [0],
        ])->assertJsonValidationErrorFor('type');
        for ($i = 1; $i <= PreparedQuestion::MAX; $i++) {
            $this->prepare("Question {$i}?");
        }
        $this->postJson($this->listUrl(), $this->question('One too many?'))->assertJsonValidationErrorFor('body');
    }

    public function test_only_the_hiring_team_can_reach_prepared_questions(): void
    {
        $id = $this->prepare('First?');
        foreach ([$this->application->candidate, $this->recruiterWithOrg('Another Company')] as $other) {
            $expected = $other->isCandidate() ? 403 : 404;
            $this->actingAs($other)->fromSpa()->getJson($this->listUrl())->assertStatus($expected);
            $this->postJson($this->listUrl(), $this->question('Mine?'))->assertStatus($expected);
            $this->putJson("/api/v1/recruiter/prepared-questions/{$id}", $this->question('Changed?'))->assertStatus($expected);
            $this->deleteJson("/api/v1/recruiter/prepared-questions/{$id}")->assertStatus($expected);
        }
        // A round of another job, or one that isn't an interview, has no such list.
        $aptitude = $this->addRound($this->recruiter, $this->job, [], ['type' => 'aptitude']);
        $this->asRecruiter()->getJson("/api/v1/recruiter/applications/{$this->application->id}/rounds/{$aptitude}/questions")->assertNotFound();
        $elsewhere = $this->addRound($this->recruiter, $this->publishedJob(recruiter: $this->recruiter), [], ['type' => 'interview']);
        $this->getJson("/api/v1/recruiter/applications/{$this->application->id}/rounds/{$elsewhere}/questions")->assertNotFound();
    }

    public function test_an_interview_needs_a_question_from_somewhere(): void
    {
        $this->asRecruiter()->postJson("/api/v1/recruiter/applications/{$this->application->id}/assessments", ['round_id' => $this->round])
            ->assertJsonValidationErrors(['round_id' => 'Prepare questions for this applicant first, or add questions to the round.']);
    }

    public function test_the_invitation_takes_a_copy_and_counts_both_kinds_of_question(): void
    {
        $common = $this->writtenQuestion($this->recruiter, 'Why this job?', [['text' => 'Names a reason', 'marks' => 1]], 1);
        $this->round = $this->addRound($this->recruiter, $this->job, [$common], ['type' => 'interview']);
        $prepared = $this->prepare('How did you test it?');
        $this->asRecruiter()->getJson("/api/v1/recruiter/applications/{$this->application->id}/assessments")
            ->assertJsonPath('data.rounds.1.questions', 2)->assertJsonPath('data.rounds.1.prepared', 1);

        $id = $this->invite($this->recruiter, $this->application, $this->round);
        Notification::assertSentTo($this->application->candidate, AssessmentInvitationNotification::class,
            fn ($n) => str_contains(implode(' ', $n->toMail($this->application->candidate)->introLines), '2 questions'));
        // Changed after the invitation: the invitation keeps what was sent.
        $this->putJson("/api/v1/recruiter/prepared-questions/{$prepared}", $this->question('Something else?'))->assertOk();

        $seen = $this->asCandidate()->getJson("/api/v1/assessments/{$id}")->assertOk()
            ->assertJsonPath('data.question_count', 2)->assertJsonPath('data.one_at_a_time', true)->assertJsonMissingPath('data.questions');
        $this->assertStringNotContainsString('How did you test it?', $seen->getContent());
        $this->postJson("/api/v1/assessments/{$id}/start")->assertOk()->assertJsonPath('data.questions.0.body', 'Why this job?');
        $this->assertSame(['Why this job?', 'How did you test it?'], array_column(AssessmentAttempt::find($id)->questions(), 'body'));
    }

    public function test_the_candidate_gets_one_question_at_a_time_and_cannot_go_back(): void
    {
        $id = $this->started();
        $page = $this->getJson("/api/v1/assessments/{$id}")->assertJsonCount(1, 'data.questions')
            ->assertJsonPath('data.questions.0.position', 0)->assertJsonPath('data.question_count', 3);
        $this->assertStringNotContainsString('Second?', $page->getContent());
        $this->assertStringNotContainsString('Explains the choice', $page->getContent());

        $this->putJson("/api/v1/assessments/{$id}/answers/0", ['text' => 'My first answer'])->assertOk();
        $this->putJson("/api/v1/assessments/{$id}/answers/1", ['text' => 'Too early'])->assertJsonValidationErrorFor('position');

        $this->next($id, 0)->assertOk()->assertJsonPath('data.questions.0.body', 'Second?')->assertJsonPath('data.answers', []);
        $this->next($id, 0)->assertOk()->assertJsonPath('data.questions.0.position', 1); // a double click moves on once
        $this->next($id, 2)->assertJsonValidationErrorFor('position');
        $this->putJson("/api/v1/assessments/{$id}/answers/0", ['text' => 'Changed my mind'])->assertJsonValidationErrorFor('position');

        $this->next($id, 1)->assertOk();
        $this->next($id, 2)->assertJsonValidationErrorFor('position'); // the last one is submitted, not skipped
        $this->putJson("/api/v1/assessments/{$id}/answers/2", ['text' => 'My last answer'])->assertOk();
        $this->postJson("/api/v1/assessments/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');

        $this->asRecruiter()->getJson("/api/v1/recruiter/assessments/{$id}")->assertOk()
            ->assertJsonPath('data.questions.*.answer.text', ['My first answer', '', 'My last answer'])
            ->assertJsonPath('data.marks', ['awarded' => 0, 'available' => 6, 'to_mark' => 2]);
    }

    public function test_moving_on_after_the_time_is_up_submits_the_interview(): void
    {
        $id = $this->started();
        $this->travel(21)->minutes();
        $this->next($id, 0)->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.submitted_by', 'time_up');
        $this->next($id, 0)->assertJsonValidationErrorFor('answer');
    }

    public function test_a_monitored_interview_moves_on_only_from_the_window_that_has_it(): void
    {
        $this->round = $this->addRound($this->recruiter, $this->job, [], ['type' => 'interview', 'monitored' => true]);
        $id = $this->started();
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent();
        $this->next($id, 0)->assertJsonValidationErrorFor('window');
        $this->postJson("/api/v1/assessments/{$id}/next", ['position' => 0, 'window' => 'one'])->assertOk()->assertJsonPath('data.questions.0.position', 1);
    }

    public function test_other_rounds_still_let_the_candidate_move_freely(): void
    {
        $round = $this->addRound($this->recruiter, $this->job, [
            $this->choiceQuestion($this->recruiter, 'One?', ['a', 'b'], [0]), $this->choiceQuestion($this->recruiter, 'Two?', ['a', 'b'], [0]),
        ]);
        $id = $this->invite($this->recruiter, $this->application, $round);
        $this->asCandidate()->postJson("/api/v1/assessments/{$id}/start")->assertOk()
            ->assertJsonPath('data.one_at_a_time', false)->assertJsonCount(2, 'data.questions');
        $this->putJson("/api/v1/assessments/{$id}/answers/1", ['selected_options' => ['a']])->assertOk();
        $this->next($id, 0)->assertJsonValidationErrorFor('answer');
    }

    public function test_a_retest_asks_the_questions_prepared_now(): void
    {
        $id = $this->started();
        $this->postJson("/api/v1/assessments/{$id}/submit")->assertOk();
        foreach (PreparedQuestion::all() as $old) {
            $this->asRecruiter()->deleteJson("/api/v1/recruiter/prepared-questions/{$old->id}")->assertNoContent();
        }
        $this->prepare('A new one?');
        $retest = $this->invite($this->recruiter, $this->application, $this->round, ['retest_reason' => 'Their internet stopped']);
        $this->asCandidate()->postJson("/api/v1/assessments/{$retest}/start")->assertOk()
            ->assertJsonPath('data.question_count', 1)->assertJsonPath('data.questions.0.body', 'A new one?');
        $this->assertCount(3, AssessmentAttempt::find($id)->questions());
    }

    public function test_the_data_download_does_not_show_questions_to_come(): void
    {
        $id = $this->started();
        $export = function (): string {
            $file = app(ExportAccountData::class)->handle($this->application->candidate->fresh())['path'];
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($file) === true);
            $json = (string) $zip->getFromName('hiresense-data.json');
            $zip->close();
            @unlink($file);

            return $json;
        };
        $this->assertStringContainsString('First?', $export());
        $this->assertStringNotContainsString('Second?', $export());
        $this->asCandidate()->postJson("/api/v1/assessments/{$id}/submit")->assertOk();
        $this->assertStringContainsString('Third?', $export());
    }
}
