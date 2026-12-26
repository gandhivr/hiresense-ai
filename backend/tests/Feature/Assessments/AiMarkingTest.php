<?php

namespace Tests\Feature\Assessments;

use App\Enums\AuditAction;
use App\Jobs\RunAiGeneration;
use App\Models\AiGeneration;
use App\Models\Application;
use App\Models\AssessmentAttempt;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiServiceUnavailable;
use App\Services\Ai\LlmPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/**
 * AI help with a submitted assessment: suggested marks change nothing until a person sets a
 * mark, notes come only after every mark, and the candidate sees neither. The AI is faked.
 */
class AiMarkingTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private const AI = 'http://ai.test/internal/v1/llm/';

    private const META = ['provider' => 'ollama', 'model' => 'llama3.2', 'prompt_version' => 'mark-1', 'generated_at' => '2026-12-25T10:00:00+00:00', 'dropped' => 0];

    private User $recruiter;

    private JobPosting $job;

    private Application $application;

    private int $choice;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(recruiter: $this->recruiter);
        $this->application = $this->applyTo($this->job, 'Asha Fictional');
        $this->choice = $this->choiceQuestion($this->recruiter, 'Which clause filters groups?', ['WHERE', 'HAVING'], [1], topic: 'SQL');
    }

    /** A submitted attempt: a choice question, a short answer worth 2 and code worth 3. */
    private function submitted(string $code = 'print("hello"[::-1])'): AssessmentAttempt
    {
        $round = $this->addRound($this->recruiter, $this->job, [
            $this->choice,
            $this->writtenQuestion($this->recruiter, 'Process or thread?', [
                ['text' => 'A process has its own memory', 'marks' => 1],
                ['text' => 'Threads share their process memory', 'marks' => 1],
            ], 2),
            $this->writtenQuestion($this->recruiter, 'Reverse a string.', [['text' => 'Returns the reversed string', 'marks' => 3]], 3, 'code'),
        ], ['title' => 'Technical test']);

        return $this->take($round, [['selected_options' => ['b']], ['text' => 'A process has separate memory.'], ['text' => $code]]);
    }

    /** @param list<array<string, mixed>> $answers */
    private function take(int $round, array $answers): AssessmentAttempt
    {
        $id = $this->invite($this->recruiter, $this->application, $round);
        $this->actingAs($this->application->candidate)->fromSpa()->postJson("/api/v1/assessments/{$id}/start")->assertOk();
        foreach ($answers as $position => $answer) {
            $this->putJson("/api/v1/assessments/{$id}/answers/{$position}", $answer)->assertOk();
        }
        $this->postJson("/api/v1/assessments/{$id}/submit")->assertOk();

        return AssessmentAttempt::findOrFail($id);
    }

    private function asRecruiter(): static
    {
        return $this->actingAs($this->recruiter)->fromSpa();
    }

    /** @param array<string, mixed> $endpoints */
    private function fakeAi(array $endpoints = [], bool $enabled = true): void
    {
        Http::fake([
            self::AI.'status' => Http::response(['enabled' => $enabled, 'ready' => $enabled, 'provider' => 'ollama', 'model' => 'llama3.2', 'message' => 'Ready']),
            ...collect($endpoints)->mapWithKeys(fn ($v, $k) => [self::AI.$k => $v])->all(),
        ]);
    }

    /** @param list<array{0: string, 1: float}> $points verdict and marks */
    private function marked(array $points, int $hidden = 0): array
    {
        return ['meta' => self::META, 'marks' => 99, 'hidden_parts' => $hidden, 'points' => array_map(fn ($p) => [
            'text' => 'Changed by the service', 'max' => 50, 'marks' => $p[1], 'verdict' => $p[0],
            'quote' => $p[0] === 'covered' ? 'A process has separate memory.' : null, 'note' => 'A note.',
        ], $points)];
    }

    private function runJob(int $generationId): void
    {
        (new RunAiGeneration($generationId))->handle(app(AiClient::class));
    }

    public function test_suggestions_arrive_answer_by_answer_and_change_no_marks(): void
    {
        $attempt = $this->submitted();
        $this->fakeAi(['mark-answer' => Http::sequence()
            ->push($this->marked([['covered', 1], ['not_covered', 0]]))
            ->push($this->marked([['partly', 1.5]], hidden: 1))]);

        $id = $this->asRecruiter()->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")
            ->assertAccepted()
            ->assertJsonPath('data.kind', 'answer_marks')
            ->assertJsonPath('data.assessment_id', $attempt->id)
            ->assertJsonPath('data.mark_suggestions', ['total' => 2, 'items' => []])
            ->json('data.id');
        // Pressing again while it runs returns the same one.
        $this->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->assertOk()->assertJsonPath('data.id', $id);

        $this->runJob($id);
        $this->getJson("/api/v1/ai/generations/{$id}")
            ->assertJsonPath('data.status', 'running')
            ->assertJsonCount(1, 'data.mark_suggestions.items');
        Queue::assertPushed(RunAiGeneration::class, 2); // the first, and the one for the next answer
        $this->runJob($id);

        $this->getJson("/api/v1/recruiter/assessments/{$attempt->id}")
            ->assertOk()
            ->assertJsonPath('data.ai.marks.status', 'completed')
            ->assertJsonPath('data.ai.marks.model.name', 'llama3.2')
            ->assertJsonPath('data.ai.summary', null)
            ->assertJsonPath('data.ai.marks.mark_suggestions.items.0.position', 1)
            ->assertJsonPath('data.ai.marks.mark_suggestions.items.0.marks', 1)
            // The guide's own words and marks are kept, whatever the service sends back.
            ->assertJsonPath('data.ai.marks.mark_suggestions.items.0.points.0.text', 'A process has its own memory')
            ->assertJsonPath('data.ai.marks.mark_suggestions.items.0.points.0.max', 1)
            ->assertJsonPath('data.ai.marks.mark_suggestions.items.1.marks', 1.5)
            ->assertJsonPath('data.ai.marks.mark_suggestions.items.1.hidden_parts', 1)
            // Nothing was marked.
            ->assertJsonPath('data.marks', ['awarded' => 1, 'available' => 6, 'to_mark' => 2])
            ->assertJsonPath('data.questions.1.answer.marks_awarded', null);

        // Only the question, its guide and the answer were sent: nothing about who wrote it.
        Http::assertSent(fn (Request $r) => $r->url() === self::AI.'mark-answer' && array_keys($r->data()) === ['question', 'type', 'code_language', 'key_points', 'answer']
            && $r['answer'] === 'A process has separate memory.');
        Http::assertNotSent(fn (Request $r) => str_contains($r->body(), 'Asha'));

        // The person decides; the log keeps what had been suggested.
        $this->putJson("/api/v1/recruiter/assessments/{$attempt->id}/answers/1/marks", ['marks' => 2])
            ->assertOk()
            ->assertJsonPath('data.questions.1.answer.marked_by', 'recruiter')
            ->assertJsonPath('data.marks.awarded', 3);
        $log = AuditLog::where('action', AuditAction::AssessmentMarked)->latest('id')->firstOrFail();
        $this->assertEquals(['marks' => 2, 'ai_suggested' => 1], array_intersect_key($log->properties, ['marks' => 0, 'ai_suggested' => 0]));

        // The candidate can't see any of it.
        $mine = $this->actingAs($this->application->candidate)->fromSpa()->getJson("/api/v1/assessments/{$attempt->id}")->assertOk();
        $this->assertStringNotContainsString('suggest', $mine->getContent());
        $this->getJson("/api/v1/ai/generations/{$id}")->assertNotFound();
        $this->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->assertForbidden();
    }

    public function test_answers_still_to_mark_come_first_then_all_as_a_second_opinion(): void
    {
        $attempt = $this->submitted();
        $this->fakeAi();
        $this->asRecruiter()->putJson("/api/v1/recruiter/assessments/{$attempt->id}/answers/1/marks", ['marks' => 1])->assertOk();
        $this->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->assertAccepted()->assertJsonPath('data.mark_suggestions.total', 1);
        $this->assertSame([2], AiGeneration::sole()->content['positions']);

        AiGeneration::query()->delete();
        $this->putJson("/api/v1/recruiter/assessments/{$attempt->id}/answers/2/marks", ['marks' => 3])->assertOk();
        $this->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->assertAccepted()->assertJsonPath('data.mark_suggestions.total', 2);
    }

    public function test_it_is_refused_when_there_is_nothing_to_do_or_no_access(): void
    {
        $this->fakeAi();
        $round = $this->addRound($this->recruiter, $this->job, [$this->choice]);
        $id = $this->invite($this->recruiter, $this->application, $round);
        foreach (['suggest-marks', 'summary'] as $path) {
            $this->asRecruiter()->postJson("/api/v1/recruiter/assessments/{$id}/{$path}")
                ->assertUnprocessable()->assertJsonValidationErrors(['assessment' => 'once the assessment is submitted']);
        }

        $this->actingAs($this->application->candidate)->fromSpa()->postJson("/api/v1/assessments/{$id}/start")->assertOk();
        $this->postJson("/api/v1/assessments/{$id}/submit")->assertOk();
        $this->asRecruiter()->postJson("/api/v1/recruiter/assessments/{$id}/suggest-marks")
            ->assertUnprocessable()->assertJsonValidationErrors(['assessment' => 'no written answers']);

        $this->actingAs($this->recruiterWithOrg('Other Co'))->fromSpa();
        $this->postJson("/api/v1/recruiter/assessments/{$id}/suggest-marks")->assertNotFound();
        $this->postJson("/api/v1/recruiter/assessments/{$id}/summary")->assertNotFound();
        $this->assertSame(0, AiGeneration::count());
    }

    public function test_with_ai_switched_off_marking_by_hand_still_works(): void
    {
        $attempt = $this->submitted();
        $this->fakeAi(enabled: false);
        $this->asRecruiter()->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")
            ->assertUnprocessable()->assertJsonValidationErrors(['ai' => 'switched off']);
        $this->putJson("/api/v1/recruiter/assessments/{$attempt->id}/answers/1/marks", ['marks' => 1])
            ->assertOk()->assertJsonPath('data.ai', ['marks' => null, 'summary' => null]);
    }

    public function test_an_answer_the_model_cannot_read_does_not_stop_the_others(): void
    {
        $attempt = $this->submitted();
        $tooLong = ['detail' => ['code' => 'llm_too_long', 'message' => 'This answer is too long for the AI model.']];
        $this->fakeAi(['mark-answer' => Http::sequence()->push($tooLong, 422)->push($this->marked([['covered', 80]]))
            ->push($tooLong, 422)->push($tooLong, 422)]);

        $id = $this->asRecruiter()->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->json('data.id');
        $this->runJob($id);
        $this->runJob($id);
        $this->getJson("/api/v1/ai/generations/{$id}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.mark_suggestions.items.0', ['position' => 1, 'error' => 'This answer is too long for the AI model.'])
            ->assertJsonPath('data.mark_suggestions.items.1.marks', 3); // never more than the guide allows

        // If it can't read any of them, the whole request says so.
        $id = $this->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->json('data.id');
        $this->runJob($id);
        $this->runJob($id);
        $this->getJson("/api/v1/ai/generations/{$id}")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_message', 'This answer is too long for the AI model.');
    }

    public function test_suggestions_already_made_are_kept_when_the_model_stops(): void
    {
        $attempt = $this->submitted();
        $this->fakeAi(['mark-answer' => Http::sequence()->push($this->marked([['covered', 1], ['covered', 1]]))->push('down', 503)]);
        $id = $this->asRecruiter()->postJson("/api/v1/recruiter/assessments/{$attempt->id}/suggest-marks")->json('data.id');
        $this->runJob($id);
        try {
            $this->runJob($id);
            $this->fail('An unreachable model must throw, so the queue tries again.');
        } catch (AiServiceUnavailable $e) {
            (new RunAiGeneration($id))->failed($e);
        }
        $this->getJson("/api/v1/ai/generations/{$id}")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_message', RunAiGeneration::STOPPED_MESSAGE)
            ->assertJsonCount(1, 'data.mark_suggestions.items');
    }

    public function test_the_notes_wait_for_every_mark_and_remember_the_marks_they_describe(): void
    {
        $attempt = $this->submitted();
        $this->fakeAi(['assessment-summary' => Http::response([
            'meta' => ['prompt_version' => 'notes-1', 'dropped' => 1] + self::META,
            'overview' => '5 of 6 marks (83%).',
            'went_well' => [['number' => 1, 'point' => 'Shows how groups are filtered.'], ['number' => 9, 'point' => 'No such question.']],
            'missed' => [['number' => 2, 'point' => 'Nothing on shared memory.']],
            'to_ask' => ['What happens when two threads write the same value?'],
        ])]);

        $url = "/api/v1/recruiter/assessments/{$attempt->id}";
        $this->asRecruiter()->postJson("{$url}/summary")
            ->assertUnprocessable()->assertJsonValidationErrors(['assessment' => '2 answers still need marks']);
        $this->putJson("{$url}/answers/1/marks", ['marks' => 1])->assertOk();
        $this->putJson("{$url}/answers/2/marks", ['marks' => 3])->assertOk();
        $id = $this->postJson("{$url}/summary")->assertAccepted()->json('data.id');
        $this->runJob($id);

        $this->getJson($url)
            ->assertJsonPath('data.ai.summary.assessment_summary', [
                'overview' => '5 of 6 marks (83%).',
                'went_well' => [['position' => 0, 'point' => 'Shows how groups are filtered.']],
                'missed' => [['position' => 1, 'point' => 'Nothing on shared memory.']],
                'to_ask' => ['What happens when two threads write the same value?'],
                'marks_awarded' => 5,
            ])
            ->assertJsonPath('data.ai.summary.dropped', 1);

        Http::assertSent(function (Request $r) {
            return $r->url() === self::AI.'assessment-summary'
                && $r['round_title'] === 'Technical test'
                && $r['questions'][0]['expected'] === ['HAVING'] && $r['questions'][0]['answer'] === 'HAVING'
                && $r['questions'][1]['expected'] === ['A process has its own memory', 'Threads share their process memory']
                && array_column($r['questions'], 'awarded') == [1, 1, 3]
                && array_column($r['questions'], 'not_covered') === [[], [], []] // no suggestion to agree with
                && ! str_contains($r->body(), 'Asha') && ! str_contains($r->body(), 'monitor');
        });
        $this->actingAs($this->application->candidate)->fromSpa()->getJson("/api/v1/ai/generations/{$id}")->assertNotFound();

        // With a suggestion, the missed points are named only for a mark that agrees with it.
        $points = fn (string $second) => ['points' => [['text' => 'Own memory', 'verdict' => 'covered'], ['text' => 'Shared memory', 'verdict' => $second]]];
        AiGeneration::forceCreate([
            'kind' => 'answer_marks', 'status' => 'completed', 'user_id' => $this->recruiter->id, 'assessment_attempt_id' => $attempt->id,
            'application_id' => $attempt->application_id, 'correlation_id' => fake()->uuid(),
            'content' => ['positions' => [1, 2], 'items' => [
                ['position' => 1, 'marks' => 1] + $points('not_covered'), // the team gave 1 too
                ['position' => 2, 'marks' => 1.5] + $points('partly'), // the team gave 3
            ]],
        ]);
        $sent = LlmPayload::assessment(AiGeneration::findOrFail($id))['questions'];
        $this->assertSame([[], ['Shared memory'], []], array_column($sent, 'not_covered'));
        $this->assertSame([[], [], []], array_column($sent, 'partly'));

        // Cancelled or deleted with the application, like the answers it quotes.
        $this->application->delete();
        $this->assertSame(0, AiGeneration::count());
    }
}
