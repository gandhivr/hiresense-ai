<?php

namespace Tests\Feature\Jobs;

use App\Models\JobPosting;
use App\Models\User;
use Database\Seeders\SkillSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobTargetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillSeeder::class);
    }

    public function test_candidate_adds_a_private_target_that_only_they_can_see(): void
    {
        $owner = User::factory()->candidate()->create();
        $other = User::factory()->candidate()->create();
        $recruiter = $this->recruiterWithOrg();

        $res = $this->actingAs($owner)->fromSpa()->postJson('/api/v1/job-targets', [
            'title' => 'Data Engineer at SomeCo',
            'description' => str_repeat('Pasted job description from a careers site. ', 3),
            'required_skills' => ['pyspark', 'SQL'],
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.status', 'private')
            ->assertJsonPath('data.is_personal', true)
            ->assertJsonPath('data.organization', null)
            ->assertJsonPath('data.required_skills.0.name', 'PySpark');
        $id = $res->json('data.id');

        $this->actingAs($owner)->fromSpa()->getJson('/api/v1/job-targets')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($owner)->fromSpa()->getJson("/api/v1/jobs/{$id}")->assertOk();

        // Nobody else can see it, and it never appears in the public list.
        $this->actingAs($other)->fromSpa()->getJson("/api/v1/jobs/{$id}")->assertNotFound();
        $this->actingAs($recruiter)->fromSpa()->getJson("/api/v1/jobs/{$id}")->assertNotFound();
        $this->actingAs($owner)->fromSpa()->getJson('/api/v1/jobs')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_the_owner_can_delete_a_target(): void
    {
        $owner = User::factory()->candidate()->create();
        $other = User::factory()->candidate()->create();
        $target = JobPosting::factory()->targetOf($owner)->create();

        $this->actingAs($other)->fromSpa()->deleteJson("/api/v1/job-targets/{$target->id}")->assertNotFound();
        $this->actingAs($owner)->fromSpa()->deleteJson("/api/v1/job-targets/{$target->id}")->assertNoContent();
        $this->assertModelMissing($target);
    }

    public function test_targets_endpoint_cannot_delete_a_real_posting(): void
    {
        $candidate = User::factory()->candidate()->create();
        $posting = JobPosting::factory()->forRecruiter($this->recruiterWithOrg())->published()->create();

        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/job-targets/{$posting->id}")->assertNotFound();
        $this->assertModelExists($posting);
    }

    public function test_recruiters_cannot_use_targets(): void
    {
        $this->actingAs($this->recruiterWithOrg())->fromSpa()->getJson('/api/v1/job-targets')->assertForbidden();
    }
}
