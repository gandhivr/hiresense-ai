<?php

namespace Tests\Feature\Jobs;

use App\Enums\JobStatus;
use App\Models\JobPosting;
use App\Models\User;
use Database\Seeders\SkillSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecruiterJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillSeeder::class);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Backend Developer',
            'description' => str_repeat('Build and maintain REST APIs for our hiring product. ', 3),
            'location_type' => 'remote',
            'experience_min_years' => 2,
            'required_skills' => ['python', 'JS', 'postgres', 'Quantum Basket Weaving'],
            'preferred_skills' => ['docker'],
        ], $overrides);
    }

    public function test_recruiter_creates_a_draft_with_resolved_skills(): void
    {
        $recruiter = $this->recruiterWithOrg();

        $res = $this->actingAs($recruiter)->fromSpa()->postJson('/api/v1/jobs', $this->payload());

        $res->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.organization.name', 'Acme Hiring')
            ->assertJsonPath('data.required_skills.0.name', 'Python')
            ->assertJsonPath('data.required_skills.1.name', 'JavaScript')
            ->assertJsonPath('data.required_skills.2.name', 'PostgreSQL')
            // Unknown skills are kept as typed, marked unrecognised.
            ->assertJsonPath('data.required_skills.3.name', 'Quantum Basket Weaving')
            ->assertJsonPath('data.required_skills.3.recognized', false)
            ->assertJsonPath('data.preferred_skills.0.name', 'Docker')
            ->assertJsonPath('data.can.update', true);
    }

    public function test_aliases_of_the_same_skill_collapse_and_required_wins(): void
    {
        $recruiter = $this->recruiterWithOrg();

        $res = $this->actingAs($recruiter)->fromSpa()->postJson('/api/v1/jobs', $this->payload([
            'required_skills' => ['JavaScript', 'js', 'Python'],
            'preferred_skills' => ['ecmascript', 'Docker'],
        ]));

        // "js" duplicates JavaScript (case-insensitive distinct check fails only for identical text,
        // so the alias collapse happens in the writer). Preferred "ecmascript" is also JavaScript: dropped.
        $res->assertCreated();
        $this->assertSame(['JavaScript', 'Python'], array_column($res->json('data.required_skills'), 'name'));
        $this->assertSame(['Docker'], array_column($res->json('data.preferred_skills'), 'name'));
    }

    public function test_same_text_cannot_be_required_and_preferred(): void
    {
        $this->actingAs($this->recruiterWithOrg())->fromSpa()
            ->postJson('/api/v1/jobs', $this->payload(['preferred_skills' => ['Python']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preferred_skills');
    }

    public function test_candidates_cannot_create_jobs(): void
    {
        $candidate = User::factory()->candidate()->create();

        $this->actingAs($candidate)->fromSpa()->postJson('/api/v1/jobs', $this->payload())->assertForbidden();
    }

    public function test_publish_requires_a_required_skill_then_lists_publicly(): void
    {
        $recruiter = $this->recruiterWithOrg();
        $job = JobPosting::factory()->forRecruiter($recruiter)->create();

        $this->actingAs($recruiter)->fromSpa()->postJson("/api/v1/jobs/{$job->id}/publish")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('required_skills');

        $this->actingAs($recruiter)->fromSpa()->putJson("/api/v1/jobs/{$job->id}", $this->payload())->assertOk();
        $this->actingAs($recruiter)->fromSpa()->postJson("/api/v1/jobs/{$job->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $candidate = User::factory()->candidate()->create();
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/jobs')
            ->assertOk()
            ->assertJsonPath('data.0.id', $job->id)
            ->assertJsonPath('data.0.can.update', false);
    }

    public function test_close_removes_job_from_public_list(): void
    {
        $recruiter = $this->recruiterWithOrg();
        $job = JobPosting::factory()->forRecruiter($recruiter)->published()->create();

        $this->actingAs($recruiter)->fromSpa()->postJson("/api/v1/jobs/{$job->id}/close")
            ->assertOk()->assertJsonPath('data.status', 'closed');

        $candidate = User::factory()->candidate()->create();
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/jobs')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/jobs/{$job->id}")->assertNotFound();
    }

    public function test_update_replaces_fields_and_skills(): void
    {
        $recruiter = $this->recruiterWithOrg();
        $job = JobPosting::factory()->forRecruiter($recruiter)->create(['location' => 'Pune']);

        $this->actingAs($recruiter)->fromSpa()->putJson("/api/v1/jobs/{$job->id}", $this->payload([
            'title' => 'Senior Backend Developer',
            'required_skills' => ['Laravel'],
            'preferred_skills' => [],
        ]))->assertOk()
            ->assertJsonPath('data.title', 'Senior Backend Developer')
            ->assertJsonPath('data.location', null)
            ->assertJsonCount(1, 'data.required_skills')
            ->assertJsonCount(0, 'data.preferred_skills');
    }

    public function test_recruiter_cannot_touch_another_organizations_job(): void
    {
        $owner = $this->recruiterWithOrg('Owner Org');
        $other = $this->recruiterWithOrg('Other Org');
        $draft = JobPosting::factory()->forRecruiter($owner)->create();

        $this->actingAs($other)->fromSpa()->getJson("/api/v1/jobs/{$draft->id}")->assertNotFound();
        $this->actingAs($other)->fromSpa()->putJson("/api/v1/jobs/{$draft->id}", $this->payload())->assertNotFound();
        $this->actingAs($other)->fromSpa()->postJson("/api/v1/jobs/{$draft->id}/publish")->assertNotFound();
        $this->actingAs($other)->fromSpa()->deleteJson("/api/v1/jobs/{$draft->id}")->assertNotFound();

        $this->actingAs($other)->fromSpa()->getJson('/api/v1/recruiter/jobs')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(JobStatus::Draft, $draft->fresh()->status);
    }

    public function test_only_drafts_can_be_deleted(): void
    {
        $recruiter = $this->recruiterWithOrg();
        $draft = JobPosting::factory()->forRecruiter($recruiter)->create();
        $published = JobPosting::factory()->forRecruiter($recruiter)->published()->create();

        $this->actingAs($recruiter)->fromSpa()->deleteJson("/api/v1/jobs/{$published->id}")->assertForbidden();
        $this->actingAs($recruiter)->fromSpa()->deleteJson("/api/v1/jobs/{$draft->id}")->assertNoContent();

        $this->assertModelMissing($draft);
        $this->assertModelExists($published);
    }

    public function test_recruiter_dashboard_counts_jobs_by_status(): void
    {
        $recruiter = $this->recruiterWithOrg();
        JobPosting::factory()->forRecruiter($recruiter)->count(2)->create();
        JobPosting::factory()->forRecruiter($recruiter)->published()->create();

        $this->actingAs($recruiter)->fromSpa()->getJson('/api/v1/recruiter/dashboard')
            ->assertOk()
            ->assertJsonPath('data.jobs', 3)
            ->assertJsonPath('data.published_jobs', 1)
            ->assertJsonPath('data.draft_jobs', 2);
    }
}
