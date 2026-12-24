<?php

namespace Tests\Feature\Applications;

use App\Jobs\RunAnalysis;
use App\Models\Application;
use App\Models\JobPosting;
use App\Models\User;
use App\Services\Ai\AiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;

/** The hiring team's side: applicants per job, the evidence, notes and stages, limited to their organization. */
class RecruiterApplicationTest extends TestCase
{
    use MatchFixtures, RefreshDatabase;

    private User $recruiter;

    private JobPosting $job;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(recruiter: $this->recruiter);
    }

    /** A fictional candidate who has applied to $job, with the estimate already calculated. */
    private function applicant(string $name, ?JobPosting $job = null, bool $analysed = true): Application
    {
        $job ??= $this->job;
        $candidate = User::factory()->candidate()->create(['name' => $name]);
        $key = "resumes/{$candidate->id}/cv.pdf";
        Storage::disk('local')->put($key, "%PDF-1.4\n%%EOF\n");
        $resume = $this->parsedResume($candidate, $key);

        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id])
            ->assertCreated()
            ->json('data.id');
        $application = Application::findOrFail($id);

        if ($analysed) {
            Http::fake(['http://ai.test/internal/v1/match' => Http::response($this->matched())]);
            (new RunAnalysis($application->analysis->id))->handle(app(AiClient::class));
        }

        return $application;
    }

    public function test_applicants_are_listed_in_the_order_they_applied_with_evidence_not_scores(): void
    {
        $first = $this->applicant('Asha Fictional');
        $this->travel(5)->minutes();
        $second = $this->applicant('Kiran Fictional', analysed: false);
        $this->applicant('Someone Elsewhere', $this->publishedJob(recruiter: $this->recruiterWithOrg('Other Org')));

        $res = $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/jobs/{$this->job->id}/applications");

        $res->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.candidate.name', 'Asha Fictional')
            ->assertJsonPath('data.0.summary.status', 'completed')
            // Django or FastAPI counts once: 2 required requirements, both shown with evidence.
            ->assertJsonPath('data.0.summary.coverage.required', ['total' => 2, 'evidenced' => 2, 'listed' => 0, 'not_found' => 0])
            ->assertJsonPath('data.0.summary.coverage.preferred.not_found', 1)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.1.summary.status', 'queued')
            ->assertJsonPath('data.1.summary.coverage', null)
            ->assertJsonPath('meta.stage_counts.applied', 2)
            ->assertJsonPath('meta.stage_counts.interview', 0)
            ->assertJsonMissingPath('data.0.analysis')
            ->assertJsonMissingPath('data.0.summary.score');
        $this->assertStringNotContainsString('"score"', $res->getContent());

        $this->getJson("/api/v1/recruiter/jobs/{$this->job->id}/applications?order=newest")->assertJsonPath('data.0.id', $second->id);
        $this->getJson("/api/v1/recruiter/jobs/{$this->job->id}/applications?stage=interview")->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/recruiter/jobs/{$this->job->id}/applications?stage=hired")->assertUnprocessable();

        // Counts on the job list and the dashboard.
        $this->getJson('/api/v1/recruiter/jobs')
            ->assertJsonPath('data.0.applications_count', 2)
            ->assertJsonPath('data.0.new_applications_count', 2);
        $this->getJson('/api/v1/recruiter/dashboard')
            ->assertJsonPath('data.applications', 2)
            ->assertJsonPath('data.new_applications', 2);
    }

    public function test_the_detail_view_has_the_explained_estimate_resume_and_timeline(): void
    {
        $application = $this->applicant('Asha Fictional');

        $this->actingAs($this->recruiter)->fromSpa()->getJson("/api/v1/recruiter/applications/{$application->id}")
            ->assertOk()
            ->assertJsonPath('data.candidate.name', 'Asha Fictional')
            ->assertJsonPath('data.analysis.score', 72)
            ->assertJsonPath('data.analysis.score_label', 'estimated match')
            ->assertJsonPath('data.analysis.findings.1.skill', 'Django')
            ->assertJsonPath('data.analysis.findings.1.evidence.0.text', 'Built REST APIs in Python and Django.')
            ->assertJsonPath('data.resume.file_url', "/api/v1/applications/{$application->id}/resume")
            ->assertJsonPath('data.notes', [])
            ->assertJsonPath('data.timeline.0.to', 'applied')
            ->assertJsonPath('data.timeline.0.by', 'candidate')
            ->assertJsonPath('data.can_change_stage', true);
    }

    public function test_moving_stages_and_adding_notes_is_recorded_with_who_did_it(): void
    {
        $application = $this->applicant('Asha Fictional');
        $this->actingAs($this->recruiter)->fromSpa();
        $status = "/api/v1/applications/{$application->id}/status";

        $this->patchJson($status, ['stage' => 'reviewing'])->assertOk()->assertJsonPath('data.stage', 'reviewing');
        $this->patchJson($status, ['stage' => 'interview', 'note' => 'Good Django evidence. Ask about testing.'])
            ->assertOk()
            ->assertJsonPath('data.stage', 'interview')
            ->assertJsonPath('data.notes.0.body', 'Good Django evidence. Ask about testing.')
            ->assertJsonPath('data.notes.0.is_mine', true)
            ->assertJsonPath('data.timeline.2.from', 'reviewing')
            ->assertJsonPath('data.timeline.2.to', 'interview')
            ->assertJsonPath('data.timeline.2.by', $this->recruiter->name);

        // Same stage again: no new timeline entry.
        $this->patchJson($status, ['stage' => 'interview'])->assertOk()->assertJsonCount(3, 'data.timeline');

        $this->postJson("/api/v1/applications/{$application->id}/notes", ['body' => '  Spoke on the phone; available in March.  '])
            ->assertCreated()
            ->assertJsonPath('data.body', 'Spoke on the phone; available in March.')
            ->assertJsonPath('data.author.name', $this->recruiter->name);
        $this->postJson("/api/v1/applications/{$application->id}/notes", ['body' => '   '])->assertUnprocessable();
        $this->postJson("/api/v1/applications/{$application->id}/notes", ['body' => str_repeat('x', 2001)])->assertUnprocessable();

        // Only a person on the hiring team, and only to the stages they own.
        $this->patchJson($status, ['stage' => 'withdrawn'])->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->patchJson($status, ['stage' => 'hired'])->assertUnprocessable();
        $this->assertSame('interview', $application->fresh()->stage->value);
        $this->assertSame(2, $application->notes()->count());
    }

    public function test_a_withdrawn_application_can_no_longer_be_moved(): void
    {
        $application = $this->applicant('Asha Fictional');
        $this->actingAs($application->candidate)->fromSpa()
            ->postJson("/api/v1/applications/{$application->id}/withdraw")->assertOk();

        $this->actingAs($this->recruiter)
            ->patchJson("/api/v1/applications/{$application->id}/status", ['stage' => 'interview'])
            ->assertUnprocessable()->assertJsonValidationErrors(['stage' => 'withdrew']);
        $this->getJson("/api/v1/recruiter/applications/{$application->id}")
            ->assertJsonPath('data.stage', 'withdrawn')
            ->assertJsonPath('data.can_change_stage', false);
        // Notes still work: the team may want to record why.
        $this->postJson("/api/v1/applications/{$application->id}/notes", ['body' => 'Withdrew; accepted another offer.'])->assertCreated();
    }

    public function test_other_organizations_and_candidates_get_nothing(): void
    {
        $application = $this->applicant('Asha Fictional');
        $outsider = $this->recruiterWithOrg('Other Org');
        $id = $application->id;

        $this->actingAs($outsider)->fromSpa();
        $this->getJson("/api/v1/recruiter/jobs/{$this->job->id}/applications")->assertNotFound();
        $this->getJson("/api/v1/recruiter/applications/{$id}")->assertNotFound();
        $this->patchJson("/api/v1/applications/{$id}/status", ['stage' => 'rejected'])->assertNotFound();
        $this->postJson("/api/v1/applications/{$id}/notes", ['body' => 'x'])->assertNotFound();
        $this->getJson('/api/v1/recruiter/dashboard')->assertJsonPath('data.applications', 0);

        // Candidates can't use the hiring team's endpoints, even for their own application.
        $this->actingAs($application->candidate);
        $this->getJson("/api/v1/recruiter/applications/{$id}")->assertForbidden();
        $this->patchJson("/api/v1/applications/{$id}/status", ['stage' => 'offer'])->assertForbidden();
        $this->postJson("/api/v1/applications/{$id}/notes", ['body' => 'x'])->assertForbidden();

        $this->assertSame('applied', $application->fresh()->stage->value);
        $this->assertSame(0, $application->notes()->count());
    }

    public function test_a_closed_job_still_shows_its_applicants(): void
    {
        $this->applicant('Asha Fictional');
        $this->actingAs($this->recruiter)->fromSpa()->postJson("/api/v1/jobs/{$this->job->id}/close")->assertOk();

        $this->getJson("/api/v1/recruiter/jobs/{$this->job->id}/applications")->assertOk()->assertJsonCount(1, 'data');
    }
}
