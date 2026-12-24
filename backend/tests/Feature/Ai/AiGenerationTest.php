<?php

namespace Tests\Feature\Ai;

use App\Enums\AnalysisStatus;
use App\Jobs\RunAiGeneration;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiServiceUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;

/** Phase 6: AI writing. The AI service is faked; all people and resumes are fictional. */
class AiGenerationTest extends TestCase
{
    use MatchFixtures, RefreshDatabase;

    private const AI = 'http://ai.test/internal/v1/';

    private function ready(bool $enabled = true, bool $ready = true): array
    {
        return ['enabled' => $enabled, 'provider' => $enabled ? 'ollama' : null, 'model' => $enabled ? 'llama3.2' : null,
            'ready' => $ready, 'message' => $ready ? 'Ready' : 'The local AI model isn’t running. Start Ollama.'];
    }

    private function meta(string $version, int $dropped = 0): array
    {
        return ['provider' => 'ollama', 'model' => 'llama3.2', 'prompt_version' => $version, 'generated_at' => '2026-12-23T10:00:00+00:00', 'dropped' => $dropped];
    }

    private function questions(): array
    {
        return ['meta' => $this->meta('iq-1'), 'questions' => [
            ['category' => 'technical', 'focus_type' => 'skill', 'focus' => 'Redis', 'question' => 'When would you put a cache in front of a database?',
                'why' => 'Redis is preferred for this job.', 'strong_answer' => ['Read-heavy data', 'Invalidation']],
            ['category' => 'behavioural', 'focus_type' => 'general', 'focus' => null, 'question' => 'Tell me about a time you fixed a slow API.',
                'why' => 'Speed matters.', 'strong_answer' => ['Situation', 'Action', 'Result']],
            ['category' => 'unknown', 'question' => 'Dropped: not a known category'],
        ]];
    }

    /** A candidate's own finished analysis of the published job: Python and Django shown, Redis missing. */
    private function finishedAnalysis(?User $candidate = null): AnalysisRun
    {
        $candidate ??= User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $resume->sections()->create(['section_type' => 'projects', 'heading' => 'Projects',
            'extracted_text' => "Made an order tracking app for a fictional shop\nshort", 'page_reference' => 1, 'position' => 2]);
        Http::fake([self::AI.'match' => Http::response($this->matched())]);
        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $this->publishedJob()->id])
            ->json('data.id');

        return AnalysisRun::findOrFail($id);
    }

    public function test_status_comes_from_the_ai_service_and_is_cached(): void
    {
        $candidate = User::factory()->candidate()->create();
        Http::fake([self::AI.'llm/status' => Http::response($this->ready())]);

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/ai/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.model', 'llama3.2')
            ->assertJsonPath('data.runs_locally', true);
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/ai/status')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_status_when_the_ai_service_is_down(): void
    {
        Http::fake([self::AI.'llm/status' => Http::response('down', 503)]);
        $this->actingAs(User::factory()->recruiter()->create())->fromSpa()->getJson('/api/v1/ai/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.ready', false);
    }

    public function test_a_candidate_gets_a_saved_practice_set_for_their_analysis(): void
    {
        $run = $this->finishedAnalysis();
        $candidate = $run->user;
        Http::fake([
            self::AI.'llm/status' => Http::response($this->ready()),
            self::AI.'llm/interview-questions' => Http::response($this->questions()),
        ]);

        $id = $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertAccepted()
            ->assertJsonPath('data.kind', 'interview_questions')
            ->assertJsonPath('data.status', 'completed') // the test queue runs jobs straight away
            ->assertJsonPath('data.job_title', 'Backend Engineer (Python)')
            ->json('data.id');

        // What was sent: the job, the skills shown, and the gaps. FastAPI isn't a gap: the job
        // accepts Django instead, which the resume shows.
        Http::assertSent(function (Request $r) {
            return $r->url() === self::AI.'llm/interview-questions'
                && $r['job']['title'] === 'Backend Engineer (Python)'
                && $r['job']['required_skills'] === ['Python', 'Django', 'FastAPI']
                && $r['evidenced_skills'] === ['Python', 'Django']
                && $r['gaps'] === [['skill' => 'Redis', 'status' => 'missing']];
        });

        $show = $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/ai/generations/{$id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.questions') // the unknown category was not stored
            ->assertJsonPath('data.questions.0.focus', 'Redis')
            ->assertJsonPath('data.questions.0.strong_answer', ['Read-heavy data', 'Invalidation'])
            ->assertJsonPath('data.model.name', 'llama3.2')
            ->assertJsonPath('data.model.prompt_version', 'iq-1')
            ->assertJsonPath('data.model.runs_locally', true);

        $question = $show->json('data.questions.1.id');
        $this->actingAs($candidate)->fromSpa()->patchJson("/api/v1/ai/generations/{$id}/questions/{$question}", ['practiced' => true])
            ->assertOk()->assertJsonPath('data.practiced', true);
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/interview-sets')
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.questions_count', 2)
            ->assertJsonPath('data.0.practiced_count', 1);
        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses/{$run->id}/ai")
            ->assertJsonPath('data.interview_sets.0.id', $id)
            ->assertJsonPath('data.suggestions', null);

        // The set outlives its analysis (it quotes nothing from the resume), until deleted.
        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/analyses/{$run->id}")->assertNoContent();
        $this->assertNull(AiGeneration::find($id)->analysis_run_id);
        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/ai/generations/{$id}")->assertNoContent();
        $this->assertDatabaseCount('interview_questions', 0);
    }

    public function test_pressing_again_while_it_is_written_returns_the_same_request(): void
    {
        $run = $this->finishedAnalysis();
        Http::fake([self::AI.'llm/status' => Http::response($this->ready())]);
        Queue::fake();

        $first = $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertAccepted()->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertOk()->assertJsonPath('data.id', $first);
        Queue::assertPushed(RunAiGeneration::class, 1);
    }

    public function test_ai_writing_is_refused_cleanly_when_switched_off_or_not_ready(): void
    {
        $run = $this->finishedAnalysis();
        Queue::fake();

        // A later Http::fake for the same URL doesn't replace an earlier one, so one stub reads $status.
        $status = $this->ready(enabled: false);
        Http::fake([self::AI.'llm/status' => function () use (&$status) {
            return Http::response($status);
        }]);
        $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertUnprocessable()->assertJsonPath('errors.ai.0', 'AI writing features are switched off.');

        $status = $this->ready(ready: false);
        $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/suggestions")
            ->assertUnprocessable()->assertJsonPath('errors.ai.0', 'The local AI model isn’t running. Start Ollama.');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('ai_generations', 0);
    }

    public function test_only_the_owner_and_only_a_finished_analysis(): void
    {
        $run = $this->finishedAnalysis();
        Http::fake([self::AI.'llm/status' => Http::response($this->ready())]);
        Queue::fake();

        $this->actingAs(User::factory()->candidate()->create())->fromSpa()
            ->postJson("/api/v1/analyses/{$run->id}/interview-questions")->assertNotFound();
        $this->actingAs(User::factory()->recruiter()->create())->fromSpa()
            ->postJson("/api/v1/analyses/{$run->id}/interview-questions")->assertForbidden();

        $run->forceFill(['status' => AnalysisStatus::Running])->save();
        $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertUnprocessable()->assertJsonValidationErrors('analysis');
    }

    public function test_suggestions_send_resume_lines_but_never_the_header(): void
    {
        $run = $this->finishedAnalysis();
        $candidate = $run->user;
        $suggestions = ['meta' => $this->meta('rs-1', 1), 'suggestions' => [
            ['original' => 'Built REST APIs in Python and Django.', 'section' => 'experience',
                'rewrite' => 'Built Python and Django REST APIs used by [number of users]', 'why' => 'Leads with the tools.'],
            ['original' => 'Made an order tracking app for a fictional shop', 'section' => 'projects',
                'rewrite' => 'Built an order-tracking app for a fictional shop', 'why' => 'Stronger verb.'],
        ]];
        Http::fake([
            self::AI.'llm/status' => Http::response($this->ready()),
            self::AI.'llm/resume-suggestions' => Http::response($suggestions),
        ]);

        $id = $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/suggestions")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonCount(2, 'data.suggestions')
            ->assertJsonPath('data.dropped', 1)
            ->json('data.id');

        Http::assertSent(function (Request $r) {
            if ($r->url() !== self::AI.'llm/resume-suggestions') {
                return false;
            }
            $body = json_encode($r->data());

            return $r['lines'] === [
                ['text' => 'Built REST APIs in Python and Django.', 'section' => 'experience'],
                ['text' => 'Made an order tracking app for a fictional shop', 'section' => 'projects'],
            ] && ! Str::contains($body, ['Demo Person', 'demo@example.test']);
        });

        $this->actingAs($candidate)->fromSpa()->patchJson("/api/v1/ai/generations/{$id}", ['dismissed' => [1]])
            ->assertOk()
            ->assertJsonPath('data.suggestions.0.dismissed', false)
            ->assertJsonPath('data.suggestions.1.dismissed', true);
        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses/{$run->id}/ai")
            ->assertJsonPath('data.suggestions.id', $id);

        // They quote the resume, so they go when the analysis (or the resume) does.
        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/analyses/{$run->id}")->assertNoContent();
        $this->assertNull(AiGeneration::find($id));
    }

    public function test_a_refused_or_unusable_answer_fails_cleanly(): void
    {
        $run = $this->finishedAnalysis();
        Http::fake([
            self::AI.'llm/status' => Http::response($this->ready()),
            self::AI.'llm/interview-questions' => Http::response(['detail' => [
                'code' => 'llm_malformed', 'message' => 'The AI model didn’t return a usable answer. Please try again.']], 422),
        ]);

        $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_message', 'The AI model didn’t return a usable answer. Please try again.');
    }

    public function test_an_unreachable_model_is_retried_then_fails_cleanly(): void
    {
        $run = $this->finishedAnalysis();
        Http::fake([self::AI.'llm/status' => Http::response($this->ready())]);
        Queue::fake();
        $id = $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")->json('data.id');

        Http::fake([self::AI.'llm/interview-questions' => Http::response(['detail' => ['code' => 'llm_unavailable', 'message' => 'down']], 503)]);
        $job = new RunAiGeneration($id);
        try {
            $job->handle(app(AiClient::class));
            $this->fail('An outage must be thrown so the queue retries it.');
        } catch (AiServiceUnavailable) {
        }
        $job->failed(new AiServiceUnavailable('down'));

        $this->actingAs($run->user)->fromSpa()->getJson("/api/v1/ai/generations/{$id}")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_message', RunAiGeneration::UNAVAILABLE_MESSAGE);
    }

    public function test_the_recruiter_summary_is_for_the_hiring_team_only(): void
    {
        Storage::fake('local');
        $recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $job = $this->publishedJob(recruiter: $recruiter);
        $candidate = User::factory()->candidate()->create(['name' => 'Kiran Demo']);
        $key = "resumes/{$candidate->id}/cv.pdf";
        Storage::disk('local')->put($key, "%PDF-1.4\n%%EOF\n");
        $resume = $this->parsedResume($candidate, $key);
        $summary = ['meta' => $this->meta('sum-1'), 'summary' => 'The resume shows Python and Django in work. Redis is not found.',
            'strengths' => [['skill' => 'Python', 'point' => 'Used for REST APIs.',
                'evidence' => ['text' => 'Built REST APIs in Python and Django.', 'section' => 'experience', 'page' => 1]]],
            'gaps' => [['skill' => 'Redis', 'status' => 'missing', 'point' => 'Not mentioned.']],
            'to_check' => ['Ask about caching.']];
        Http::fake([
            self::AI.'match' => Http::response($this->matched()),
            self::AI.'llm/status' => Http::response($this->ready()),
            self::AI.'llm/recruiter-summary' => Http::response($summary),
        ]);
        $application = Application::findOrFail($this->actingAs($candidate)->fromSpa()
            ->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id])->json('data.id'));

        // The candidate can't ask for one; another organisation's recruiter can't either.
        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/recruiter/applications/{$application->id}/summary")->assertForbidden();
        $this->actingAs($this->recruiterWithOrg('Other Co'))->fromSpa()
            ->postJson("/api/v1/recruiter/applications/{$application->id}/summary")->assertNotFound();

        $id = $this->actingAs($recruiter)->fromSpa()->postJson("/api/v1/recruiter/applications/{$application->id}/summary")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.summary.strengths.0.evidence.text', 'Built REST APIs in Python and Django.')
            ->json('data.id');
        Http::assertSent(fn (Request $r) => $r->url() === self::AI.'llm/recruiter-summary'
            && collect($r['findings'])->pluck('skill')->all() === ['Python', 'Django', 'Redis'] // FastAPI is met through Django
            && $r['education']['highest_level'] === 'bachelor');

        $this->actingAs($recruiter)->fromSpa()->getJson("/api/v1/recruiter/applications/{$application->id}")
            ->assertJsonPath('data.ai_summary.id', $id)
            ->assertJsonPath('data.ai_summary.summary.gaps.0.skill', 'Redis');
        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/ai/generations/{$id}")->assertNotFound();
        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/applications/{$application->id}")
            ->assertJsonMissingPath('data.ai_summary');
        // A team member can't delete or edit it through the candidate routes.
        $this->actingAs($recruiter)->fromSpa()->deleteJson("/api/v1/ai/generations/{$id}")->assertForbidden();
    }

    public function test_ai_writing_is_rate_limited_per_user(): void
    {
        $run = $this->finishedAnalysis();
        Http::fake([self::AI.'llm/status' => Http::response($this->ready())]);
        Queue::fake();

        for ($i = 0; $i < 6; $i++) {
            AiGeneration::query()->update(['status' => AnalysisStatus::Completed]); // let each press start a new one
            $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")->assertSuccessful();
        }
        $this->actingAs($run->user)->fromSpa()->postJson("/api/v1/analyses/{$run->id}/interview-questions")
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'You’ve asked for a lot of AI writing. Try again in a minute.');
    }
}
