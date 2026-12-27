<?php

namespace Tests\Feature\Assessments;

use App\Actions\Assessments\MonitorAttempt;
use App\Models\Application;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentEvent;
use App\Models\User;
use App\Notifications\AssessmentInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/** Monitoring records facts for people to read. It never changes marks or the application. */
class MonitoringTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private User $recruiter;

    private Application $application;

    private int $roundId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $job = $this->publishedJob(recruiter: $this->recruiter);
        $this->roundId = $this->addRound($this->recruiter, $job, [
            $this->choiceQuestion($this->recruiter, 'What is 2 + 2?', ['3', '4'], [1]),
        ], ['monitored' => true]);
        $this->application = $this->applyTo($job);
    }

    private function startAttempt(array $invite = []): int
    {
        $id = $this->invite($this->recruiter, $this->application, $this->roundId, $invite);
        $this->actingAs($this->application->candidate)->fromSpa()->getJson("/api/v1/assessments/{$id}")
            ->assertOk()->assertJsonPath('data.monitored', $invite['monitored'] ?? true);
        $this->postJson("/api/v1/assessments/{$id}/start")->assertOk();

        return $id;
    }

    public function test_the_team_sees_what_the_page_noticed_and_nothing_acts_on_it(): void
    {
        $id = $this->startAttempt();
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent();
        $this->travel(5)->minutes();
        $this->postJson("/api/v1/assessments/{$id}/events", ['window' => 'one', 'events' => [
            ['type' => 'left_page', 'ago_ms' => 60_000, 'seconds' => 42, 'position' => 0],
            ['type' => 'paste_blocked', 'ago_ms' => 0, 'characters' => 310, 'position' => 7, 'text' => 'secret clipboard'],
            ['type' => 'screenshot_key', 'ago_ms' => 80_000_000],
        ]])->assertNoContent();
        $this->putJson("/api/v1/assessments/{$id}/answers/0", ['selected_options' => ['b'], 'window' => 'one'])->assertOk();
        $submitted = $this->postJson("/api/v1/assessments/{$id}/submit")->assertOk();
        $this->assertStringNotContainsString('left_page', $submitted->getContent());

        $attempt = AssessmentAttempt::findOrFail($id);
        $review = $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/assessments/{$id}")
            ->assertOk()
            ->assertJsonPath('data.monitoring.connected', true)
            ->assertJsonCount(3, 'data.monitoring.events')
            // An event can't be dated before the start.
            ->assertJsonPath('data.monitoring.events.0.type', 'screenshot_key')
            ->assertJsonPath('data.monitoring.events.0.occurred_at', $attempt->started_at->toIso8601String())
            ->assertJsonPath('data.monitoring.events.1.label', 'Left the test page')
            ->assertJsonPath('data.monitoring.events.1.seconds', 42)
            ->assertJsonPath('data.monitoring.events.2.characters', 310)
            ->assertJsonPath('data.monitoring.events.2.position', null)
            ->assertJsonPath('data.marks.awarded', 1);
        $this->assertStringNotContainsString('secret clipboard', $review->getContent());
        $this->assertSame('applied', $this->application->fresh()->stage->value);
    }

    public function test_only_the_window_opened_last_can_answer(): void
    {
        $id = $this->startAttempt();
        $answer = fn (?string $window) => $this->putJson("/api/v1/assessments/{$id}/answers/0", ['selected_options' => ['b'], 'window' => $window]);

        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent();
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent(); // a reload
        $this->assertSame(0, AssessmentEvent::count());
        $answer('one')->assertOk();
        $answer(null)->assertUnprocessable()->assertJsonValidationErrors('window');

        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'two'])->assertNoContent();
        $this->assertSame('other_window', AssessmentEvent::sole()->type->value);
        $answer('one')->assertUnprocessable()->assertJsonValidationErrors(['window' => 'another window']);
        $answer('two')->assertOk();
        $this->postJson("/api/v1/assessments/{$id}/events", ['window' => 'one', 'events' => [['type' => 'left_page', 'ago_ms' => 0]]])
            ->assertUnprocessable()->assertJsonValidationErrors('window');
    }

    public function test_monitoring_can_be_left_out_for_one_candidate(): void
    {
        $id = $this->startAttempt(['monitored' => false]);
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertUnprocessable();
        $this->postJson("/api/v1/assessments/{$id}/events", ['window' => 'one', 'events' => [['type' => 'left_page', 'ago_ms' => 0]]])->assertUnprocessable();
        $this->putJson("/api/v1/assessments/{$id}/answers/0", ['selected_options' => ['b']])->assertOk();
        $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/assessments/{$id}")
            ->assertJsonPath('data.monitored', false)->assertJsonMissingPath('data.monitoring');
    }

    public function test_a_round_without_monitoring_cannot_gain_it_by_invitation(): void
    {
        AssessmentAttempt::query()->delete();
        $this->application->jobPosting->rounds()->update(['monitored' => false]);
        $id = $this->invite($this->recruiter, $this->application, $this->roundId, ['monitored' => true]);
        $this->assertFalse(AssessmentAttempt::findOrFail($id)->monitored);
    }

    public function test_camera_facts_are_kept_only_when_the_candidate_was_told_about_the_camera(): void
    {
        $facts = fn (int $id) => $this->postJson("/api/v1/assessments/{$id}/events", ['window' => 'one', 'events' => [
            ['type' => 'camera_on', 'ago_ms' => 3000],
            ['type' => 'phone_seen', 'ago_ms' => 2000, 'position' => 0],
            ['type' => 'camera_off', 'ago_ms' => 1000, 'seconds' => 9],
            ['type' => 'print_blocked', 'ago_ms' => 0],
        ]])->assertNoContent();

        // This round is monitored without the camera.
        $id = $this->startAttempt();
        $this->getJson("/api/v1/assessments/{$id}")->assertJsonPath('data.camera', false);
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent();
        $facts($id);
        $this->assertSame(['print_blocked'], AssessmentEvent::pluck('type')->map->value->all());

        AssessmentAttempt::query()->delete();
        $this->application->jobPosting->rounds()->update(['camera' => true]);
        $id = $this->startAttempt();
        $this->getJson("/api/v1/assessments/{$id}")->assertJsonPath('data.camera', true);
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent();
        $facts($id);

        $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/assessments/{$id}")
            ->assertOk()
            ->assertJsonPath('data.camera', true)
            ->assertJsonPath('data.monitoring.events.1.label', 'A phone seemed to be in view')
            ->assertJsonPath('data.monitoring.events.2.seconds', 9)
            ->assertJsonCount(4, 'data.monitoring.events');
    }

    public function test_the_camera_is_part_of_monitoring_and_can_be_left_out_for_one_candidate(): void
    {
        $attempt = function (array $invite): AssessmentAttempt {
            AssessmentAttempt::query()->delete();

            return AssessmentAttempt::findOrFail($this->invite($this->recruiter, $this->application, $this->roundId, $invite));
        };

        $this->assertFalse($attempt(['camera' => true])->camera, 'An invitation can’t add the camera to a round without it.');

        $this->application->jobPosting->rounds()->update(['camera' => true]);
        $this->assertTrue($attempt([])->camera);
        $without = $attempt(['camera' => false]);
        $this->assertTrue($without->monitored);
        $this->assertFalse($without->camera);
        $this->assertFalse($attempt(['monitored' => false])->camera);

        // A round can't ask for the camera without monitoring.
        $job = $this->application->jobPosting;
        $unmonitored = $this->addRound($this->recruiter, $job, [], ['type' => 'interview', 'monitored' => false, 'camera' => true]);
        $this->assertFalse($job->rounds()->findOrFail($unmonitored)->camera);
    }

    public function test_the_invitation_email_says_when_a_camera_is_needed(): void
    {
        $mail = function (bool $camera): string {
            $attempt = AssessmentAttempt::findOrFail($this->invite($this->recruiter, $this->application, $this->roundId, ['camera' => $camera]));
            $text = implode(' ', (new AssessmentInvitationNotification($attempt, 1))->toMail($this->application->candidate)->outroLines);
            $attempt->delete();

            return $text;
        };

        $this->application->jobPosting->rounds()->update(['camera' => true]);
        $this->assertStringContainsString('You need a computer with a camera', $mail(true));
        $this->assertStringNotContainsString('camera', $mail(false));
    }

    public function test_reports_are_checked_and_capped_and_only_from_the_candidate(): void
    {
        $id = $this->startAttempt();
        $this->postJson("/api/v1/assessments/{$id}/open", ['window' => 'one'])->assertNoContent();
        $send = fn (array $events) => $this->postJson("/api/v1/assessments/{$id}/events", ['window' => 'one', 'events' => $events]);
        $send([['type' => 'cheated', 'ago_ms' => 0]])->assertUnprocessable();
        $send([['type' => 'other_window', 'ago_ms' => 0]])->assertUnprocessable();

        AssessmentEvent::insert(array_fill(0, MonitorAttempt::MAX_EVENTS - 1, [
            'assessment_attempt_id' => $id, 'type' => 'copy_blocked', 'occurred_at' => now(),
        ]));
        $send(array_fill(0, 5, ['type' => 'copy_blocked', 'ago_ms' => 0]))->assertNoContent();
        $this->assertSame(MonitorAttempt::MAX_EVENTS, AssessmentEvent::count());

        $this->postJson("/api/v1/assessments/{$id}/submit")->assertOk();
        $send([['type' => 'left_page', 'ago_ms' => 0]])->assertUnprocessable();

        $this->actingAs(User::factory()->candidate()->create())->fromSpa();
        $send([['type' => 'left_page', 'ago_ms' => 0]])->assertNotFound();
    }
}
