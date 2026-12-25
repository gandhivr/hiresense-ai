<?php

namespace Tests\Feature\Assessments;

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
use ZipArchive;

/**
 * An assessment from invitation to marks: the candidate takes it against the server's clock and
 * never sees the answer key; code marks the choice answers; a person marks the rest.
 */
class AttemptTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private User $recruiter;

    private JobPosting $job;

    private Application $application;

    private int $roundId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(recruiter: $this->recruiter);

        // In order (shuffle is off): single choice 1 mark, multiple choice 2, short text 2, code 3.
        $this->roundId = $this->addRound($this->recruiter, $this->job, [
            $this->choiceQuestion($this->recruiter, 'What is 15% of 200?', ['20', '30', '35'], [1]),
            $this->choiceQuestion($this->recruiter, 'Which are prime?', ['21', '23', '27', '29'], [1, 3], marks: 2),
            $this->writtenQuestion($this->recruiter, 'Process or thread?', [
                ['text' => 'A process has its own memory', 'marks' => 1],
                ['text' => 'Threads share their process memory', 'marks' => 1],
            ], 2),
            $this->writtenQuestion($this->recruiter, 'Reverse a string.', [['text' => 'Returns the reversed string', 'marks' => 3]], 3, 'code'),
        ], ['duration_minutes' => 30]);
        $this->application = $this->applyTo($this->job);
    }

    private function candidate(): User
    {
        return $this->application->candidate;
    }

    public function test_the_whole_assessment_from_invitation_to_marks(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId, ['days' => 2, 'extra_minutes' => 15]);
        Notification::assertSentTo($this->candidate(), AssessmentInvitationNotification::class);

        // The candidate sees the invitation on the application and in their list, before any questions.
        $this->actingAs($this->candidate())->fromSpa()->getJson("/api/v1/applications/{$this->application->id}")
            ->assertOk()
            ->assertJsonPath('data.assessments.0.id', $attemptId)
            ->assertJsonPath('data.assessments.0.status', 'invited')
            ->assertJsonPath('data.assessments.0.minutes', 45);
        $this->getJson('/api/v1/assessments')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'invited')
            ->assertJsonPath('data.0.question_count', 4)
            ->assertJsonPath('data.0.round.instructions', 'Work alone. Calculators are allowed.')
            ->assertJsonPath('data.0.job.organization', 'Demo Hiring Co')
            ->assertJsonMissingPath('data.0.questions');

        // Starting draws the paper and fixes the deadline; the key never comes with it.
        $start = $this->postJson("/api/v1/assessments/{$attemptId}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonCount(4, 'data.questions')
            ->assertJsonPath('data.questions.0.options', [['id' => 'a', 'text' => '20'], ['id' => 'b', 'text' => '30'], ['id' => 'c', 'text' => '35']])
            ->assertJsonPath('data.questions.3.code_language', 'Python');
        foreach (['correct_options', 'key_points', 'A process has its own memory', 'marks_awarded'] as $secret) {
            $this->assertStringNotContainsString($secret, $start->getContent());
        }
        $attempt = AssessmentAttempt::findOrFail($attemptId);
        $this->assertEqualsWithDelta(now()->addMinutes(45)->getTimestamp(), $attempt->deadline_at->getTimestamp(), 2);

        // Starting again (another tab) returns the same paper and deadline.
        $this->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk()->assertJsonPath('data.deadline_at', $start->json('data.deadline_at'));

        // Answers save one at a time and can be changed.
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['a']])->assertOk();
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['b']])->assertOk();
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/1", ['selected_options' => ['b']])->assertOk(); // half right: no marks
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/2", ['text' => 'A process has its own memory; threads share it.'])->assertOk();
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['a', 'b']])
            ->assertUnprocessable()->assertJsonValidationErrors(['selected_options' => 'Choose one']);
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['z']])
            ->assertUnprocessable()->assertJsonValidationErrors('selected_options');
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/9", ['text' => 'x'])->assertUnprocessable();

        $this->getJson("/api/v1/assessments/{$attemptId}")
            ->assertJsonPath('data.answers.0.selected_options', ['b'])
            ->assertJsonPath('data.answers.2.text', 'A process has its own memory; threads share it.');

        // Submitting: code marks the choice answers and the blank code answer; nothing about marks reaches the candidate.
        $submitted = $this->postJson("/api/v1/assessments/{$attemptId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.submitted_by', 'candidate')
            ->assertJsonMissingPath('data.questions');
        $this->assertStringNotContainsString('marks', $submitted->getContent());
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/3", ['text' => 'late'])->assertUnprocessable();
        $this->postJson("/api/v1/assessments/{$attemptId}/start")->assertUnprocessable();

        // The hiring team reads every answer next to the key, and marks the written one.
        $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/assessments/{$attemptId}")
            ->assertOk()
            ->assertJsonPath('data.marks', ['awarded' => 1, 'available' => 8, 'to_mark' => 1])
            ->assertJsonPath('data.candidate.name', 'Asha Fictional')
            ->assertJsonPath('data.questions.0.correct_options', ['b'])
            ->assertJsonPath('data.questions.0.answer.marks_awarded', 1)
            ->assertJsonPath('data.questions.0.answer.marked_by', 'auto')
            ->assertJsonPath('data.questions.1.answer.marks_awarded', 0)
            ->assertJsonPath('data.questions.2.answer.marks_awarded', null)
            ->assertJsonPath('data.questions.2.key_points.0.text', 'A process has its own memory')
            ->assertJsonPath('data.questions.3.answer.text', '')
            ->assertJsonPath('data.questions.3.answer.marks_awarded', 0);

        $this->putJson("/api/v1/recruiter/assessments/{$attemptId}/answers/2/marks", ['marks' => 2.5])
            ->assertUnprocessable()->assertJsonValidationErrors(['marks' => 'between 0 and 2']);
        $this->putJson("/api/v1/recruiter/assessments/{$attemptId}/answers/2/marks", ['marks' => 0.3])
            ->assertUnprocessable()->assertJsonValidationErrors(['marks' => 'steps of 0.5']);
        $this->putJson("/api/v1/recruiter/assessments/{$attemptId}/answers/2/marks", ['marks' => 1.5])
            ->assertOk()
            ->assertJsonPath('data.marks', ['awarded' => 2.5, 'available' => 8, 'to_mark' => 0])
            ->assertJsonPath('data.questions.2.answer.marked_by', 'recruiter')
            ->assertJsonPath('data.questions.2.answer.marker', $this->recruiter->name);
        // A person can override an automatic mark too.
        $this->putJson("/api/v1/recruiter/assessments/{$attemptId}/answers/1/marks", ['marks' => 1])
            ->assertOk()->assertJsonPath('data.marks.awarded', 3.5);

        // Marks change nothing about the application: people decide what happens next.
        $this->assertSame('applied', $this->application->fresh()->stage->value);
        foreach ([AuditAction::AssessmentInvited, AuditAction::AssessmentStarted, AuditAction::AssessmentSubmitted] as $action) {
            $this->assertSame(1, AuditLog::where('action', $action->value)->count(), $action->value);
        }
        $this->assertSame(2, AuditLog::where('action', AuditAction::AssessmentMarked->value)->count());
    }

    public function test_others_cannot_see_or_take_an_attempt(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId);

        $this->actingAs(User::factory()->candidate()->create())->fromSpa();
        $this->getJson("/api/v1/assessments/{$attemptId}")->assertNotFound();
        $this->postJson("/api/v1/assessments/{$attemptId}/start")->assertNotFound();
        $this->getJson('/api/v1/assessments')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->recruiterWithOrg('Other Org'))->fromSpa();
        $this->getJson("/api/v1/recruiter/assessments/{$attemptId}")->assertNotFound();
        $this->getJson("/api/v1/recruiter/applications/{$this->application->id}/assessments")->assertNotFound();
        $this->postJson("/api/v1/recruiter/applications/{$this->application->id}/assessments", ['round_id' => $this->roundId])->assertNotFound();

        // The recruiter can't take it, and the candidate can't mark it.
        $this->actingAs($this->recruiter)->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")->assertForbidden();
        $this->actingAs($this->candidate())->fromSpa()->getJson("/api/v1/recruiter/assessments/{$attemptId}")->assertForbidden();
        $this->assertSame('invited', AssessmentAttempt::findOrFail($attemptId)->status->value);
    }

    public function test_when_time_runs_out_the_answers_are_submitted_as_they_stand(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk();
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['b']])->assertOk();
        $deadline = AssessmentAttempt::findOrFail($attemptId)->deadline_at;

        // Within the grace after the deadline, an answer on its way still counts.
        $this->travelTo($deadline->copy()->addSeconds(10));
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/1", ['selected_options' => ['b', 'd']])->assertOk();

        $this->travelTo($deadline->copy()->addMinutes(2));
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/2", ['text' => 'too late'])
            ->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'Time is up']);

        $attempt = AssessmentAttempt::findOrFail($attemptId);
        $this->assertSame('submitted', $attempt->status->value);
        $this->assertSame('time_up', $attempt->submitted_by);
        $this->assertTrue($attempt->submitted_at->equalTo($deadline), 'It ended at its deadline.');
        $this->assertSame(3.0, $attempt->marks_awarded);
        $this->assertSame('', (string) $attempt->answers()->where('position', 2)->value('text'));
    }

    public function test_the_page_submitting_when_its_timer_ends_counts_as_time_running_out(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk();
        $deadline = AssessmentAttempt::findOrFail($attemptId)->deadline_at;

        // Inside the grace: the last answer still saves, then the page submits.
        $this->travelTo($deadline->copy()->addSeconds(3));
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['b']])->assertOk();
        $this->postJson("/api/v1/assessments/{$attemptId}/submit")->assertOk()->assertJsonPath('data.submitted_by', 'time_up');

        $attempt = AssessmentAttempt::findOrFail($attemptId);
        $this->assertTrue($attempt->submitted_at->equalTo($deadline));
        $this->assertSame(1.0, $attempt->marks_awarded);
    }

    public function test_the_scheduler_submits_attempts_whose_time_has_run_out(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk();

        $this->artisan('hiresense:close-assessments')->expectsOutputToContain('No assessments to close')->assertSuccessful();
        $this->travel(31)->minutes();
        $this->artisan('hiresense:close-assessments')->expectsOutputToContain('Submitted 1 assessment')->assertSuccessful();

        $this->assertSame('time_up', AssessmentAttempt::findOrFail($attemptId)->submitted_by);
        $this->assertSame(4, AssessmentAttempt::findOrFail($attemptId)->answers()->count());
    }

    public function test_an_invitation_expires_and_can_be_sent_again(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId, ['days' => 1]);
        $this->postJson("/api/v1/recruiter/applications/{$this->application->id}/assessments", ['round_id' => $this->roundId])
            ->assertUnprocessable()->assertJsonValidationErrors(['round_id' => 'already has an invitation']);

        $this->travel(25)->hours();
        $this->actingAs($this->candidate())->fromSpa()->getJson('/api/v1/assessments')->assertJsonPath('data.0.status', 'expired');
        $this->postJson("/api/v1/assessments/{$attemptId}/start")
            ->assertUnprocessable()->assertJsonValidationErrors(['attempt' => 'expired']);

        // A new invitation replaces the expired one.
        $this->assertSame($attemptId, $this->invite($this->recruiter, $this->application, $this->roundId));
        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk();
        Notification::assertSentToTimes($this->candidate(), AssessmentInvitationNotification::class, 2);
    }

    public function test_an_invitation_can_be_cancelled_only_before_it_is_started(): void
    {
        $first = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->deleteJson("/api/v1/recruiter/assessments/{$first}")->assertNoContent();
        $this->assertNull(AssessmentAttempt::find($first));

        $second = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$second}/start")->assertOk();
        $this->actingAs($this->recruiter)->fromSpa()->deleteJson("/api/v1/recruiter/assessments/{$second}")
            ->assertUnprocessable()->assertJsonValidationErrors(['attempt' => 'started']);
        $this->putJson("/api/v1/recruiter/assessments/{$second}/answers/0/marks", ['marks' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['marks' => 'once the assessment is submitted']);
    }

    public function test_closed_applications_and_other_jobs_rounds_cannot_be_used(): void
    {
        $otherJob = $this->publishedJob(recruiter: $this->recruiter);
        $q = $this->choiceQuestion($this->recruiter, 'What is 2 + 2?', ['3', '4'], [1]);
        $otherRound = $this->addRound($this->recruiter, $otherJob, [$q]);
        $this->postJson("/api/v1/recruiter/applications/{$this->application->id}/assessments", ['round_id' => $otherRound])
            ->assertUnprocessable()->assertJsonValidationErrors('round_id');

        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->patchJson("/api/v1/applications/{$this->application->id}/status", ['stage' => 'rejected'])->assertOk();

        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")
            ->assertUnprocessable()->assertJsonValidationErrors(['attempt' => 'closed']);

        $technical = $this->addRound($this->recruiter, $this->job, [$q], ['type' => 'technical', 'title' => 'Technical']);
        $this->postJson("/api/v1/recruiter/applications/{$this->application->id}/assessments", ['round_id' => $technical])
            ->assertUnprocessable()->assertJsonValidationErrors(['round_id' => 'Not selected']);
    }

    public function test_the_candidates_download_has_their_answers_but_not_the_key_or_marks(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId);
        $this->actingAs($this->candidate())->fromSpa()->postJson("/api/v1/assessments/{$attemptId}/start")->assertOk();
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/0", ['selected_options' => ['b']])->assertOk();
        $this->putJson("/api/v1/assessments/{$attemptId}/answers/2", ['text' => 'Threads share memory.'])->assertOk();
        $this->postJson("/api/v1/assessments/{$attemptId}/submit")->assertOk();
        $this->actingAs($this->recruiter)->fromSpa()->putJson("/api/v1/recruiter/assessments/{$attemptId}/answers/2/marks", ['marks' => 1])->assertOk();

        $this->actingAs($this->candidate())->fromSpa()->getJson('/api/v1/account')
            ->assertJsonPath('data.holdings.assessments', 1);
        $response = $this->get('/api/v1/account/export')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $json = $zip->getFromName('hiresense-data.json');
        $readme = $zip->getFromName('README.txt');
        $zip->close();
        @unlink($path);

        $assessment = json_decode($json, true)['applications'][0]['assessments'][0];
        $this->assertSame('Aptitude test', $assessment['round']);
        $this->assertSame('submitted', $assessment['status']);
        $this->assertSame(['30'], $assessment['questions'][0]['your_choice']);
        $this->assertSame('Threads share memory.', $assessment['questions'][2]['your_answer']);
        foreach (['correct_options', 'key_points', 'A process has its own memory', 'marks_awarded'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringContainsString('answer keys and marks for your assessments', $readme);
    }

    public function test_the_team_sees_the_rounds_and_where_the_applicant_stands(): void
    {
        $attemptId = $this->invite($this->recruiter, $this->application, $this->roundId, ['extra_minutes' => 10]);

        $this->getJson("/api/v1/recruiter/applications/{$this->application->id}/assessments")
            ->assertOk()
            ->assertJsonPath('data.rounds.0.id', $this->roundId)
            ->assertJsonPath('data.rounds.0.questions', 4)
            ->assertJsonPath('data.attempts.0.id', $attemptId)
            ->assertJsonPath('data.attempts.0.status', 'invited')
            ->assertJsonPath('data.attempts.0.round.minutes', 40)
            ->assertJsonPath('data.attempts.0.invited_by', $this->recruiter->name)
            ->assertJsonPath('data.attempts.0.marks', null);
    }
}
