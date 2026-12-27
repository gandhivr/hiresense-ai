<?php

namespace Tests\Feature\Assessments;

use App\Jobs\DraftRoundsForNewJob;
use App\Jobs\RunAiGeneration;
use App\Models\AiGeneration;
use App\Models\AssessmentQuestion;
use App\Models\AssessmentRound;
use App\Models\JobPosting;
use App\Models\Skill;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiServiceUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/**
 * Phase 11: whole rounds drafted from a job by a language model (faked here). A draft becomes a
 * round, and its questions enter the bank, only when a person approves it, and only once.
 */
class RoundDraftTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private const AI = 'http://ai.test/internal/v1/llm/';

    private const SUPPORTED = ['result' => 'supported', 'source' => 'Python documentation', 'title' => 'Data structures',
        'url' => 'https://docs.python.org/3/tutorial/datastructures.html', 'quote' => 'A tuple can not be changed.'];

    private User $recruiter;

    private JobPosting $job;

    private int $written = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(['Agile', 'Python', 'PostgreSQL', 'Docker'], ['Redis'], $this->recruiter);
        foreach (['Agile' => 'practice', 'Python' => 'language', 'PostgreSQL' => 'database', 'Docker' => 'devops'] as $name => $category) {
            $skill = Skill::firstOrCreate(['canonical_name' => $name], ['category' => $category]);
            $this->job->requirements()->where('raw_text', $name)->update(['skill_id' => $skill->id]);
        }
    }

    private function url(string $rest = ''): string
    {
        return "/api/v1/recruiter/jobs/{$this->job->id}/round-drafts{$rest}";
    }

    /** A model that writes whatever it is asked for, each question once. @param array<string, mixed> $writer */
    private function fakeAi(array $writer = [], ?callable $questions = null): void
    {
        $status = ['enabled' => true, 'ready' => true, 'provider' => 'gemini', 'model' => 'gemini-test', 'message' => 'Ready', ...$writer];
        $meta = ['provider' => 'gemini', 'model' => 'gemini-test', 'prompt_version' => 'bank-1/docs-1', 'dropped' => 1];
        Http::swap(new Factory); // Laravel keeps the first fake, so forget any earlier one
        Http::fake([
            // The main model is off: a Gemini key alone is enough for test questions.
            self::AI.'status' => Http::response(['enabled' => false, 'ready' => false, 'provider' => null, 'model' => null, 'message' => 'Off', 'question_writer' => $status, 'source_check' => true]),
            self::AI.'draft-*' => $questions ?? fn (Request $r) => Http::response([
                'meta' => $meta,
                'questions' => array_map(fn () => $this->written($r), range(1, $r['count'])),
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    private function written(Request $r): array
    {
        $n = ++$this->written;
        $points = [['text' => "Point one of {$n}", 'marks' => 1], ['text' => "Point two of {$n}", 'marks' => 1]];
        if (! isset($r['type'])) {
            return ['type' => 'long_text', 'topic' => 'On the job', 'body' => "Interview question {$n}?", 'marks' => 2, 'key_points' => $points,
                'about' => ['kind' => $n % 2 ? 'responsibility' : 'skill', 'text' => "Duty {$n}"]];
        }

        return ['type' => $r['type'], 'topic' => $r['topic'], 'body' => "{$r['topic']} question {$n}?", 'marks' => 1, 'code_language' => $r['code_language']]
            + ($r['type'] === 'single_choice'
                ? ['options' => ["Right {$n}", "Wrong {$n}"], 'correct_option' => 0, 'reason' => 'Because.', 'checked' => 'agreed', 'source' => self::SUPPORTED]
                : ['key_points' => $points, 'source' => ['result' => 'no_documentation', 'url' => 'javascript:alert(1)']]);
    }

    /** Asks for a round and runs its queue jobs, one per part. */
    private function draft(array $asked = ['type' => 'technical']): AiGeneration
    {
        $id = $this->actingAs($this->recruiter)->fromSpa()->postJson($this->url(), $asked)->assertAccepted()->json('data.id');

        return $this->write($id);
    }

    private function write(int $id): AiGeneration
    {
        for ($i = 0; $i < 20 && ! AiGeneration::findOrFail($id)->status->isFinished(); $i++) {
            (new RunAiGeneration($id))->handle(app(AiClient::class));
        }

        return AiGeneration::findOrFail($id);
    }

    /** @return list<Request> */
    private function sent(string $endpoint): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), $endpoint))->map(fn ($pair) => $pair[0])->values()->all();
    }

    private const SETTINGS = ['title' => 'Technical test', 'duration_minutes' => 30, 'monitored' => true, 'camera' => true];

    public function test_a_technical_round_covers_the_job_s_skills_with_mixed_questions(): void
    {
        $this->fakeAi();
        $draft = $this->draft();

        $questions = collect($draft->content['questions']);
        $this->assertSame(['single_choice' => 5, 'short_text' => 2, 'code' => 1], $questions->countBy('type')->all());
        $this->assertSame('Python', $questions->firstWhere('type', 'code')['code_language']); // the job's programming language
        // Technical skills come first, whatever order the job lists them in.
        $this->assertSame(['Python', 'PostgreSQL', 'Docker', 'Agile'], $questions->pluck('topic')->unique()->values()->all());

        foreach ($this->sent('draft-questions') as $request) {
            $this->assertTrue($request['verify']);
            $this->assertLessThanOrEqual(3, $request['count']); // small parts, for a slow local model
            $this->assertSame('basic', $request['level']); // the job asks for no experience
        }
        $this->getJson($this->url())->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.model.name', 'gemini-test')
            ->assertJsonPath('data.0.round.type', 'technical')
            ->assertJsonPath('data.0.drafts.questions.0.source.url', self::SUPPORTED['url'])
            ->assertJsonPath('data.0.drafts.questions.5.source', ['result' => 'no_documentation', 'source' => null, 'title' => null, 'url' => null, 'quote' => null]);
    }

    public function test_an_interview_is_written_from_the_job_and_nothing_about_an_applicant(): void
    {
        $this->applyTo($this->job, 'Asha Fictional');
        $this->fakeAi();
        $draft = $this->draft(['type' => 'interview', 'count' => 4]);

        [$request] = $this->sent('draft-job-interview');
        $this->assertSame(['job', 'avoid', 'used', 'count'], array_keys($request->data()));
        $this->assertStringNotContainsString('Asha', $request->body());
        $this->assertSame(['responsibility', 'skill', 'responsibility', 'skill'], array_column(array_column($draft->content['questions'], 'about'), 'kind'));

        $this->postJson("/api/v1/recruiter/round-drafts/{$draft->id}/approve", self::SETTINGS)->assertCreated()
            ->assertJsonPath('data.type', 'interview')->assertJsonPath('data.shuffle', false);
    }

    public function test_nothing_is_used_until_a_person_approves_and_then_once(): void
    {
        $this->fakeAi();
        $draft = $this->draft();
        $this->assertSame([0, 0], [AssessmentQuestion::count(), AssessmentRound::count()]);

        $this->patchJson("/api/v1/recruiter/drafts/{$draft->id}", ['index' => 0, 'dismissed' => true])->assertOk()
            ->assertJsonPath('data.drafts.questions.0.state', 'dismissed');
        $approve = "/api/v1/recruiter/round-drafts/{$draft->id}/approve";
        $this->postJson($approve, ['duration_minutes' => 2] + self::SETTINGS)->assertJsonValidationErrorFor('duration_minutes');
        $this->postJson($approve, self::SETTINGS)->assertCreated()
            ->assertJsonPath('data.title', 'Technical test')
            ->assertJsonPath('data.camera', true)
            ->assertJsonPath('data.pool.questions', 7);

        $this->assertSame(7, AssessmentQuestion::where('ai_drafted', true)->count());
        $this->assertSame(self::SUPPORTED, AssessmentQuestion::where('type', 'single_choice')->first()->source);
        $this->assertDatabaseHas('audit_logs', ['action' => 'assessment.round_saved', 'properties->ai_drafted' => 7]);

        $this->postJson($approve, self::SETTINGS)->assertJsonValidationErrors(['draft' => 'This round has already been added.']);
        $this->deleteJson("/api/v1/recruiter/round-drafts/{$draft->id}")->assertJsonValidationErrorFor('draft');
        $this->assertSame([7, 1], [AssessmentQuestion::count(), AssessmentRound::count()]);
        $this->getJson($this->url())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_team_s_own_questions_are_used_first(): void
    {
        $own = $this->choiceQuestion($this->recruiter, 'Our own Python question', ['Yes', 'No'], [0], topic: 'python');
        $asked = $this->choiceQuestion($this->recruiter, 'Already in a round of this job', ['Yes', 'No'], [1], topic: 'Python');
        $this->addRound($this->recruiter, $this->job, [$asked]);
        $this->fakeAi();
        $draft = $this->draft();

        $this->assertSame([$own], collect($draft->content['questions'])->pluck('question_id')->filter()->values()->all());
        $this->assertCount(8, $draft->content['questions']);
        $this->putJson("/api/v1/recruiter/round-drafts/{$draft->id}/questions/0", ['type' => 'long_text', 'body' => 'x', 'marks' => 1])
            ->assertJsonValidationErrors(['draft' => 'This question is from your question bank. Change it there.']);

        $this->postJson("/api/v1/recruiter/round-drafts/{$draft->id}/approve", self::SETTINGS)->assertCreated();
        $this->assertSame(9, AssessmentQuestion::count()); // 7 new ones; its own isn't copied
        $this->assertTrue(AssessmentRound::latest('id')->first()->questions->contains('id', $own));
    }

    public function test_a_changed_question_loses_its_checks(): void
    {
        $this->fakeAi();
        $draft = $this->draft();
        $url = "/api/v1/recruiter/round-drafts/{$draft->id}/questions/0";
        $mine = ['type' => 'single_choice', 'topic' => 'Python', 'body' => 'Which one can change?', 'marks' => 2, 'options' => ['A list', 'A tuple'], 'correct' => [0]];

        $this->putJson($url, ['body' => ''] + $mine)->assertJsonValidationErrorFor('body');
        $this->putJson($url, $mine)->assertOk()
            ->assertJsonPath('data.drafts.questions.0.body', 'Which one can change?')
            ->assertJsonPath('data.drafts.questions.0.edited', true)
            ->assertJsonPath('data.drafts.questions.0.source', null)
            ->assertJsonPath('data.drafts.questions.0.checked', null);
        $this->putJson("/api/v1/recruiter/round-drafts/{$draft->id}/questions/40", $mine)->assertJsonValidationErrorFor('draft');

        // The same once it is in the bank.
        $this->postJson("/api/v1/recruiter/round-drafts/{$draft->id}/approve", self::SETTINGS)->assertCreated();
        $saved = AssessmentQuestion::whereNotNull('source')->where('type', 'single_choice')->firstOrFail();
        $same = ['type' => 'single_choice', 'topic' => 'Renamed', 'body' => $saved->body, 'marks' => 1, 'options' => array_column($saved->options, 'text'), 'correct' => [0]];
        $this->putJson("/api/v1/recruiter/questions/{$saved->id}", $same)->assertOk()->assertJsonPath('data.source.result', 'supported')->assertJsonPath('data.ai_drafted', true);
        $this->putJson("/api/v1/recruiter/questions/{$saved->id}", ['correct' => [1]] + $same)->assertOk()->assertJsonPath('data.source', null);
    }

    public function test_a_new_draft_replaces_the_last_one_and_asks_something_else(): void
    {
        $this->fakeAi();
        $first = $this->draft(['type' => 'technical', 'count' => 4]);
        $second = $this->draft(['type' => 'technical', 'count' => 4, 'level' => 'advanced']);

        $this->assertNull(AiGeneration::find($first->id));
        $this->assertSame('advanced', $second->content['request']['level']);
        $this->assertContains($first->content['questions'][0]['body'], $second->content['avoid']);
        $this->getJson($this->url())->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_both_kinds_can_be_drafted_at_once_and_each_only_once(): void
    {
        $this->fakeAi();
        $technical = $this->actingAs($this->recruiter)->fromSpa()->postJson($this->url(), ['type' => 'technical'])->assertAccepted()->json('data.id');
        $this->postJson($this->url(), ['type' => 'technical'])->assertOk()->assertJsonPath('data.id', $technical);
        $interview = $this->postJson($this->url(), ['type' => 'interview'])->assertAccepted()->json('data.id');
        $this->getJson($this->url())->assertJsonPath('data.*.id', [$technical, $interview]);
        $this->postJson("/api/v1/recruiter/round-drafts/{$technical}/approve", self::SETTINGS)
            ->assertJsonValidationErrors(['draft' => 'The questions are still being written. Wait until they are all here.']);
        $this->postJson($this->url(), ['type' => 'aptitude'])->assertJsonValidationErrorFor('type');
        $this->postJson($this->url(), ['type' => 'technical', 'count' => 40])->assertJsonValidationErrorFor('count');
    }

    public function test_a_model_that_stops_halfway_leaves_what_it_wrote(): void
    {
        $calls = 0;
        $this->fakeAi(questions: function (Request $r) use (&$calls) {
            return ++$calls === 1 ? Http::response(['meta' => [], 'questions' => [$this->written($r)]]) : Http::response([], 503);
        });
        $id = $this->actingAs($this->recruiter)->fromSpa()->postJson($this->url(), ['type' => 'technical'])->assertAccepted()->json('data.id');
        (new RunAiGeneration($id))->handle(app(AiClient::class));
        try {
            (new RunAiGeneration($id))->handle(app(AiClient::class));
            $this->fail('A model that is away is tried again by the queue.');
        } catch (AiServiceUnavailable $e) {
            (new RunAiGeneration($id))->failed($e);
        }

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.error_message', 'The AI model stopped responding, so some questions are missing.')
            ->assertJsonCount(1, 'data.0.drafts.questions');
    }

    public function test_a_part_that_can_t_be_written_is_left_out(): void
    {
        $this->fakeAi(questions: fn (Request $r) => $r['type'] === 'code'
            ? Http::response(['detail' => ['code' => 'llm_malformed', 'message' => 'No usable answer.']], 422)
            : Http::response(['meta' => [], 'questions' => [$this->written($r)]]));
        $this->assertSame(['completed', 0], [($d = $this->draft())->status->value, collect($d->content['questions'])->where('type', 'code')->count()]);

        $this->fakeAi(questions: fn () => Http::response(['meta' => ['dropped' => 3], 'questions' => []]));
        $nothing = AiGeneration::where('job_posting_id', $this->job->id)->first();
        $nothing->forceFill(['status' => 'queued', 'content' => ['questions' => [], 'done' => 0] + $nothing->content])->save();
        $this->assertSame('failed', $this->write($nothing->id)->status->value);
        $this->assertStringContainsString('None of the drafted questions', $nothing->fresh()->error_message);
    }

    public function test_only_the_job_s_own_team_sees_or_decides(): void
    {
        $this->fakeAi();
        $draft = $this->draft();
        $colleague = User::factory()->recruiter()->create();
        $this->recruiter->organization()->members()->attach($colleague->id, ['member_role' => 'member']);
        $this->actingAs($colleague)->fromSpa()->getJson("/api/v1/ai/generations/{$draft->id}")->assertOk();

        foreach ([[$this->recruiterWithOrg('Another Company'), 404], [User::factory()->candidate()->create(), 403]] as [$other, $status]) {
            $this->actingAs($other)->fromSpa()->getJson($this->url())->assertStatus($status);
            $this->postJson($this->url(), ['type' => 'technical'])->assertStatus($status);
            $this->postJson("/api/v1/recruiter/round-drafts/{$draft->id}/approve", self::SETTINGS)->assertStatus($status);
            $this->putJson("/api/v1/recruiter/round-drafts/{$draft->id}/questions/0", ['type' => 'long_text', 'body' => 'x', 'marks' => 1])->assertStatus($status);
            $this->deleteJson("/api/v1/recruiter/round-drafts/{$draft->id}")->assertStatus($status);
            $this->getJson("/api/v1/ai/generations/{$draft->id}")->assertNotFound();
        }
        $this->actingAs($colleague)->fromSpa()->deleteJson("/api/v1/recruiter/round-drafts/{$draft->id}")->assertNoContent();
    }

    public function test_a_draft_thrown_away_while_it_is_written_stays_away(): void
    {
        $this->fakeAi();
        $id = $this->actingAs($this->recruiter)->fromSpa()->postJson($this->url(), ['type' => 'technical'])->json('data.id');
        (new RunAiGeneration($id))->handle(app(AiClient::class));
        $this->deleteJson("/api/v1/recruiter/round-drafts/{$id}")->assertNoContent();
        (new RunAiGeneration($id))->handle(app(AiClient::class));
        $this->assertSame(0, AiGeneration::count());
    }

    public function test_the_first_publish_starts_both_drafts_when_a_model_is_ready(): void
    {
        config(['hiresense.assessments.auto_draft' => true]);
        $this->job->forceFill(['status' => 'draft', 'published_at' => null])->save();
        $publish = fn () => $this->actingAs($this->recruiter)->fromSpa()->postJson("/api/v1/jobs/{$this->job->id}/publish")->assertOk();
        $publish();
        Queue::assertPushed(DraftRoundsForNewJob::class, 1);

        $run = fn () => app()->call([new DraftRoundsForNewJob($this->job->id, $this->recruiter->id), 'handle']);
        $this->fakeAi(['ready' => false]);
        $run();
        $this->assertSame(0, AiGeneration::count());

        Cache::flush();
        $this->fakeAi();
        $run();
        $run(); // and never twice
        $this->assertSame(['technical', 'interview'], AiGeneration::orderBy('id')->get()->pluck('content.request.type')->all());

        // Closing and opening again isn't a first publish.
        $this->postJson("/api/v1/jobs/{$this->job->id}/close")->assertOk();
        $publish();
        Queue::assertPushed(DraftRoundsForNewJob::class, 1);
    }

    public function test_a_full_job_or_one_without_skills_gets_no_draft(): void
    {
        $this->fakeAi();
        $this->job->requirements()->delete();
        $this->actingAs($this->recruiter)->fromSpa()->postJson($this->url(), ['type' => 'technical'])->assertJsonValidationErrorFor('job');
        for ($i = 0; $i < 6; $i++) {
            $this->addRound($this->recruiter, $this->job, []);
        }
        $this->postJson($this->url(), ['type' => 'interview'])->assertJsonValidationErrors(['type' => 'A job can have up to 6 rounds.']);
    }

    public function test_the_privacy_page_can_name_who_writes_test_questions(): void
    {
        $this->fakeAi();
        $this->getJson('/api/v1/site')->assertOk()->assertJsonPath('data.ai_writing', 'off')->assertJsonPath('data.question_ai_provider', 'gemini');
    }
}
