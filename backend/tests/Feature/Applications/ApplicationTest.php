<?php

namespace Tests\Feature\Applications;

use App\Enums\AnalysisStatus;
use App\Jobs\RunAnalysis;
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
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;

/** The candidate's side of applying: what gets sent, what stays frozen, and who can see it. */
class ApplicationTest extends TestCase
{
    use MatchFixtures, RefreshDatabase;

    private const URL = 'http://ai.test/internal/v1/match';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
    }

    /** A candidate with a parsed resume whose file exists on the (fake) private disk. */
    private function candidateWithResume(): array
    {
        $candidate = User::factory()->candidate()->create();
        $key = "resumes/{$candidate->id}/cv.pdf";
        Storage::disk('local')->put($key, "%PDF-1.4\nfictional resume\n%%EOF\n");

        return [$candidate, $this->parsedResume($candidate, $key)];
    }

    private function apply(User $candidate, JobPosting $job, Resume $resume): Application
    {
        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id])
            ->assertCreated()
            ->json('data.id');

        return Application::findOrFail($id);
    }

    public function test_applying_sends_a_copy_of_the_resume_and_queues_the_estimate(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $job = $this->publishedJob();

        $res = $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id]);

        $res->assertCreated()
            ->assertJsonPath('data.stage', 'applied')
            ->assertJsonPath('data.can_withdraw', true)
            ->assertJsonPath('data.job.title', 'Backend Engineer (Python)')
            ->assertJsonPath('data.resume.filename', 'Demo CV.pdf')
            ->assertJsonPath('data.analysis.status', 'queued')
            ->assertJsonPath('data.timeline.0.to', 'applied')
            ->assertJsonMissingPath('data.resume_storage_key')
            ->assertJsonMissingPath('data.notes');

        $application = Application::sole();
        $this->assertNotSame($resume->storage_key, $application->resume_storage_key);
        $this->assertStringStartsWith("applications/{$candidate->id}/", $application->resume_storage_key);
        Storage::disk('local')->assertExists($application->resume_storage_key);
        $this->assertSame($resume->id, $application->resume_id);

        $run = $application->analysis;
        $this->assertNull($run->resume_id);
        $this->assertSame($candidate->id, $run->user_id);
        // The frozen request: skills and sections, never the header with name and contact lines.
        $this->assertSame(['Python', 'Django', 'Excel'], array_column($run->input['resume']['skills'], 'name'));
        $this->assertNotContains('header', array_column($run->input['resume']['sections'], 'type'));
        Queue::assertPushed(RunAnalysis::class, fn (RunAnalysis $j) => $j->runId === $run->id);

        // The job page now says so.
        $this->getJson("/api/v1/jobs/{$job->id}")->assertJsonPath('data.my_application.id', $application->id);
    }

    public function test_who_can_apply_and_to_what(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $url = fn (JobPosting $j) => "/api/v1/jobs/{$j->id}/applications";
        $this->actingAs($candidate)->fromSpa();

        $closed = JobPosting::factory()->forRecruiter($this->recruiterWithOrg('Closed Co'))->closed()->create();
        $draft = JobPosting::factory()->forRecruiter($this->recruiterWithOrg('Draft Co'))->create();
        $target = JobPosting::factory()->targetOf($candidate)->create();

        $this->postJson($url($closed), ['resume_id' => $resume->id])->assertNotFound(); // closed jobs aren't visible to candidates
        $this->postJson($url($draft), ['resume_id' => $resume->id])->assertNotFound();
        $this->postJson($url($target), ['resume_id' => $resume->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['job' => 'isn’t accepting applications']);

        $job = $this->publishedJob();
        $this->postJson($url($job), [])->assertUnprocessable()->assertJsonValidationErrors('resume_id');

        // Someone else's resume: 404, never a hint that it exists.
        [, $othersResume] = $this->candidateWithResume();
        $this->actingAs($candidate)->postJson($url($job), ['resume_id' => $othersResume->id])->assertNotFound();

        // A resume that hasn't been read yet.
        $resume->forceFill(['parse_status' => 'pending'])->save();
        $this->postJson($url($job), ['resume_id' => $resume->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['resume_id' => 'hasn’t been read yet']);
        $resume->forceFill(['parse_status' => 'parsed'])->save();

        // Once per job.
        $this->postJson($url($job), ['resume_id' => $resume->id])->assertCreated();
        $this->postJson($url($job), ['resume_id' => $resume->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['job' => 'already applied']);
        $this->assertSame(1, Application::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('applications'));

        // Recruiters don't apply.
        $recruiter = $this->recruiterWithOrg('Other Co');
        $this->actingAs($recruiter)->postJson($url($job), ['resume_id' => $resume->id])->assertForbidden();
    }

    public function test_the_estimate_compares_what_was_sent_even_after_the_resume_and_job_change(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $job = $this->publishedJob();
        $application = $this->apply($candidate, $job, $resume);

        // After applying, the candidate hides a skill and the recruiter rewrites the job.
        $resume->skills()->where('name', 'Excel')->update(['hidden_at' => now()]);
        $job->forceFill(['description' => 'Completely different text.'])->save();

        Http::fake([self::URL => Http::response($this->matched())]);
        (new RunAnalysis($application->analysis->id))->handle(app(AiClient::class));

        Http::assertSent(function (Request $r) {
            $skills = array_column($r['resume']['skills'], 'name');

            return in_array('Excel', $skills, true) && str_contains($r['job']['description'], 'Django or FastAPI');
        });
        $run = $application->analysis->fresh();
        $this->assertSame(AnalysisStatus::Completed, $run->status);
        $this->assertSame(72, $run->score);

        // It belongs to the application: not in the candidate's own history, and not deletable there.
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/analyses')->assertJsonCount(0, 'data');
        $this->deleteJson("/api/v1/analyses/{$run->id}")->assertForbidden();
        $this->getJson('/api/v1/candidate/dashboard')
            ->assertJsonPath('data.analyses', 0)
            ->assertJsonPath('data.applications', 1)
            ->assertJsonPath('data.active_applications', 1);

        // The candidate sees the same estimate the hiring team sees, with its evidence.
        $this->getJson("/api/v1/applications/{$application->id}")
            ->assertOk()
            ->assertJsonPath('data.analysis.score', 72)
            ->assertJsonPath('data.analysis.findings.0.skill', 'Python');
    }

    public function test_deleting_or_replacing_the_source_resume_leaves_the_application_intact(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $application = $this->apply($candidate, $this->publishedJob(), $resume);

        $this->deleteJson("/api/v1/resumes/{$resume->id}")->assertNoContent();

        $application->refresh();
        $this->assertNull($application->resume_id);
        Storage::disk('local')->assertExists($application->resume_storage_key);
        $this->assertNotNull($application->analysis);
        $this->get("/api/v1/applications/{$application->id}/resume")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_withdrawing(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $application = $this->apply($candidate, $this->publishedJob(), $resume);

        $this->postJson("/api/v1/applications/{$application->id}/withdraw")
            ->assertOk()
            ->assertJsonPath('data.stage', 'withdrawn')
            ->assertJsonPath('data.can_withdraw', false)
            ->assertJsonPath('data.timeline.1.from', 'applied')
            ->assertJsonPath('data.timeline.1.to', 'withdrawn');
        $this->postJson("/api/v1/applications/{$application->id}/withdraw")
            ->assertUnprocessable()->assertJsonValidationErrors('stage');

        $this->getJson('/api/v1/candidate/dashboard')->assertJsonPath('data.active_applications', 0);

        // Another candidate can neither see nor withdraw it.
        [$other] = $this->candidateWithResume();
        $this->actingAs($other)->getJson("/api/v1/applications/{$application->id}")->assertNotFound();
        $this->postJson("/api/v1/applications/{$application->id}/withdraw")->assertNotFound();
    }

    public function test_the_candidate_never_sees_the_teams_notes_or_names(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $recruiter = $this->recruiterWithOrg();
        $application = $this->apply($candidate, $this->publishedJob(recruiter: $recruiter), $resume);

        $this->actingAs($recruiter)->patchJson("/api/v1/applications/{$application->id}/status", [
            'stage' => 'interview', 'note' => 'Strong Django evidence; ask about testing.',
        ])->assertOk();

        $res = $this->actingAs($candidate)->getJson("/api/v1/applications/{$application->id}")->assertOk();
        $res->assertJsonPath('data.stage', 'interview')
            ->assertJsonMissingPath('data.notes')
            ->assertJsonMissingPath('data.timeline.1.by');
        $this->assertStringNotContainsString('Strong Django evidence', $res->getContent());
        $this->assertStringNotContainsString($recruiter->name, $res->getContent());

        $this->getJson('/api/v1/applications')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stage', 'interview');
    }

    public function test_the_resume_copy_is_only_for_the_candidate_and_the_jobs_team(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $recruiter = $this->recruiterWithOrg();
        $application = $this->apply($candidate, $this->publishedJob(recruiter: $recruiter), $resume);
        $url = "/api/v1/applications/{$application->id}/resume";

        $this->actingAs($candidate)->get($url)->assertOk();
        $res = $this->actingAs($recruiter)->get($url)->assertOk();
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->actingAs($this->recruiterWithOrg('Another Org'))->get($url)->assertNotFound();
        [$otherCandidate] = $this->candidateWithResume();
        $this->actingAs($otherCandidate)->get($url)->assertNotFound();
    }

    /** A PDF link opened without a session (a plain browser GET, no JSON Accept header). */
    public function test_a_signed_out_browser_request_for_a_file_gets_401_not_an_error(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $application = $this->apply($candidate, $this->publishedJob(), $resume);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(['Accept' => 'text/html,application/pdf']);

        $this->get("/api/v1/applications/{$application->id}/resume")->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
        $this->get("/api/v1/resumes/{$resume->id}/file")->assertUnauthorized();
    }

    public function test_an_estimate_that_failed_can_be_tried_again_with_the_same_input(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $recruiter = $this->recruiterWithOrg();
        $application = $this->apply($candidate, $this->publishedJob(recruiter: $recruiter), $resume);
        $run = $application->analysis;
        $url = "/api/v1/applications/{$application->id}/analysis";

        $this->postJson($url)->assertUnprocessable(); // still queued: nothing to retry

        (new RunAnalysis($run->id))->failed(new AiServiceUnavailable('down'));
        $this->assertSame(AnalysisStatus::Failed, $run->fresh()->status);

        Queue::fake();
        $this->actingAs($recruiter)->postJson($url)->assertAccepted()->assertJsonPath('data.status', 'queued');
        Queue::assertPushed(RunAnalysis::class, fn (RunAnalysis $j) => $j->runId === $run->id);
        $this->assertSame($run->input, AnalysisRun::find($run->id)->input);
        $this->actingAs($this->recruiterWithOrg('Another Org'))->postJson($url)->assertNotFound();
    }
}
