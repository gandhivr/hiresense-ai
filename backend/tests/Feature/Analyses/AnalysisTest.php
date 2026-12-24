<?php

namespace Tests\Feature\Analyses;

use App\Enums\AnalysisStatus;
use App\Enums\ParseStatus;
use App\Jobs\RunAnalysis;
use App\Models\AnalysisRun;
use App\Models\JobPosting;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiServiceUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;

class AnalysisTest extends TestCase
{
    use MatchFixtures, RefreshDatabase;

    private const URL = 'http://ai.test/internal/v1/match';

    private function queuedRun(User $candidate, $resume, JobPosting $job): AnalysisRun
    {
        Queue::fake();
        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $job->id])
            ->assertAccepted()
            ->json('data.id');

        return AnalysisRun::findOrFail($id);
    }

    public function test_starting_an_analysis_queues_it(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $job = $this->publishedJob();
        Queue::fake();

        $res = $this->actingAs($candidate)->fromSpa()->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $job->id]);

        $res->assertAccepted()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.score', null)
            ->assertJsonPath('data.score_label', 'estimated match')
            ->assertJsonPath('data.resume.filename', 'Demo CV.pdf')
            ->assertJsonPath('data.job.title', 'Backend Engineer (Python)');
        Queue::assertPushed(RunAnalysis::class, fn (RunAnalysis $j) => $j->runId === $res->json('data.id'));

        // Pressing the button again while it runs returns the same analysis.
        $this->actingAs($candidate)->fromSpa()->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $job->id])
            ->assertOk()->assertJsonPath('data.id', $res->json('data.id'));
        $this->assertSame(1, AnalysisRun::count());
    }

    public function test_the_resume_must_be_read_first(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $resume->forceFill(['parse_status' => ParseStatus::Pending])->save();

        $this->actingAs($candidate)->fromSpa()
            ->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $this->publishedJob()->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('resume_id');
    }

    public function test_only_your_resume_and_jobs_you_can_see(): void
    {
        $candidate = User::factory()->candidate()->create();
        $other = User::factory()->candidate()->create();
        $mine = $this->parsedResume($candidate);
        $theirs = $this->parsedResume($other, 'resumes/test/theirs.pdf');
        $published = $this->publishedJob();
        $draft = JobPosting::factory()->forRecruiter($this->recruiterWithOrg('Other Org'))->create();
        $theirTarget = JobPosting::factory()->targetOf($other)->create();
        $myTarget = JobPosting::factory()->targetOf($candidate)->create();
        Queue::fake();

        $post = fn ($resume, $job) => $this->actingAs($candidate)->fromSpa()
            ->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $job->id]);

        $post($theirs, $published)->assertNotFound();
        $post($mine, $draft)->assertNotFound();
        $post($mine, $theirTarget)->assertNotFound();
        $post($mine, $myTarget)->assertAccepted();

        $this->actingAs($this->recruiterWithOrg('Third Org'))->fromSpa()
            ->postJson('/api/v1/analyses', ['resume_id' => $mine->id, 'job_id' => $published->id])
            ->assertForbidden();
    }

    public function test_the_job_sends_corrected_skills_and_stores_the_explained_result(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $excel = $resume->skills()->where('name', 'Excel')->first();
        $excel->hidden_at = now();
        $excel->save();
        $resume->skills()->create(['name' => 'Redis', 'source' => 'candidate']);
        $job = $this->publishedJob();
        $run = $this->queuedRun($candidate, $resume, $job);
        Http::fake([self::URL => Http::response($this->matched())]);

        (new RunAnalysis($run->id))->handle(app(AiClient::class));

        Http::assertSent(function (Request $r) use ($run, $job) {
            $skills = collect($r['resume']['skills'])->keyBy('name');

            return $r->url() === self::URL
                && $r->hasHeader('X-Correlation-ID', $run->correlation_id)
                && ! $skills->has('Excel') // marked "not right"
                && $skills['Redis']['source'] === 'candidate'
                && $skills['Redis']['strength'] === 'weak'
                && $skills['Python']['evidence'][0]['section'] === 'experience'
                && collect($r['resume']['sections'])->pluck('type')->all() === ['experience'] // no header (contact details)
                && $r['resume']['education']['highest_level'] === 'bachelor'
                && $r['job']['required_skills'] === ['Python', 'Django', 'FastAPI']
                && $r['job']['preferred_skills'] === ['Redis']
                && $r['job']['description'] === $job->description
                && ! array_key_exists('alternatives', $r['job']); // read from the description by the service
        });

        $run->refresh();
        $this->assertSame(AnalysisStatus::Completed, $run->status);
        $this->assertSame(72, $run->score);
        $this->assertSame(['v1', '2026.12.3', 'resume-1'], [$run->score_version, $run->taxonomy_version, $run->parser_version]);
        $this->assertCount(4, $run->breakdown);
        $this->assertSame(['Python', 'Django', 'FastAPI', 'Redis'], $run->findings->pluck('skill_name')->all());
        $this->assertSame(['Django'], $run->findings[2]->alternatives);
        $this->assertNotNull($run->completed_at);

        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses/{$run->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.score', 72)
            ->assertJsonPath('data.findings.0.evidence.0.text', 'Built REST APIs in Python and Django.')
            ->assertJsonPath('data.findings.2.note', 'Not found, but the job accepts Django instead, which the resume shows.')
            ->assertJsonPath('data.breakdown.0.detail', '2 of 2 shown with evidence; 1 either/or requirement counted once')
            ->assertJsonPath('data.notes.0', 'This is an estimate to help a person decide. It is never a pass or fail.')
            ->assertJsonPath('data.job.is_personal', false);
    }

    public function test_an_outage_is_retried_then_shown_as_a_clean_failure(): void
    {
        $candidate = User::factory()->candidate()->create();
        $run = $this->queuedRun($candidate, $this->parsedResume($candidate), $this->publishedJob());
        Http::fake([self::URL => Http::response('Service Unavailable', 503)]);
        $job = new RunAnalysis($run->id);

        try {
            $job->handle(app(AiClient::class));
            $this->fail('An outage must be thrown so the queue retries it.');
        } catch (AiServiceUnavailable) {
        }
        $this->assertSame(AnalysisStatus::Running, $run->fresh()->status);

        $job->failed(new AiServiceUnavailable('down'));

        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses/{$run->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.score', null)
            ->assertJsonPath('data.error_message', RunAnalysis::UNAVAILABLE_MESSAGE);
    }

    public function test_a_refused_request_fails_without_retrying(): void
    {
        $candidate = User::factory()->candidate()->create();
        $run = $this->queuedRun($candidate, $this->parsedResume($candidate), $this->publishedJob());
        Http::fake([self::URL => Http::response(['detail' => [['loc' => ['body'], 'msg' => 'bad']]], 422)]);

        (new RunAnalysis($run->id))->handle(app(AiClient::class));

        $run->refresh();
        $this->assertSame(AnalysisStatus::Failed, $run->status);
        $this->assertStringContainsString('try again later', $run->error_message);
    }

    public function test_the_whole_loop_runs_through_the_queue(): void
    {
        // phpunit.xml uses the sync queue: the analysis completes during the request.
        Http::fake([self::URL => Http::response($this->matched())]);
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $job = $this->publishedJob();

        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson('/api/v1/analyses', ['resume_id' => $resume->id, 'job_id' => $job->id])
            ->assertAccepted()->json('data.id');

        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses/{$id}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonCount(4, 'data.findings');
    }

    public function test_history_is_private_and_newest_first(): void
    {
        $candidate = User::factory()->candidate()->create();
        $other = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $job = $this->publishedJob();
        $first = $this->queuedRun($candidate, $resume, $job);
        $first->forceFill(['status' => AnalysisStatus::Completed, 'score' => 60, 'completed_at' => now()])->save();
        $second = $this->queuedRun($candidate, $resume, $job);
        $theirs = $this->queuedRun($other, $this->parsedResume($other, 'resumes/test/o.pdf'), $job);

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/analyses')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.score', 60)
            ->assertJsonMissingPath('data.0.findings');

        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses?job_id={$job->id}&resume_id={$resume->id}")
            ->assertJsonCount(2, 'data');
        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/analyses/{$theirs->id}")->assertNotFound();
        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/analyses/{$theirs->id}")->assertNotFound();

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/candidate/dashboard')
            ->assertJsonPath('data.analyses', 2)
            ->assertJsonPath('data.latest_analysis.id', $first->id)
            ->assertJsonPath('data.latest_analysis.score', 60);

        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/analyses/{$first->id}")->assertNoContent();
        $this->assertDatabaseMissing('analysis_runs', ['id' => $first->id]);
    }

    public function test_deleting_the_resume_deletes_its_analyses(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $run = $this->queuedRun($candidate, $resume, $this->publishedJob());

        $resume->delete();

        $this->assertDatabaseMissing('analysis_runs', ['id' => $run->id]);
    }
}
