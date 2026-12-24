<?php

namespace Tests\Feature\Auth;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_candidate_sees_candidate_dashboard_only(): void
    {
        $candidate = User::factory()->candidate()->create();

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/candidate/dashboard')
            ->assertOk()->assertJsonPath('data.role', 'candidate');

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/recruiter/dashboard')->assertForbidden();
    }

    public function test_recruiter_sees_recruiter_dashboard_only(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        Organization::create(['name' => 'Acme'])->members()->attach($recruiter->id, ['member_role' => 'owner']);

        $this->actingAs($recruiter)->fromSpa()->getJson('/api/v1/recruiter/dashboard')
            ->assertOk()->assertJsonPath('data.organization', 'Acme');

        $this->actingAs($recruiter)->fromSpa()->getJson('/api/v1/candidate/dashboard')->assertForbidden();
    }

    public function test_guests_cannot_reach_dashboards(): void
    {
        $this->fromSpa()->getJson('/api/v1/candidate/dashboard')->assertUnauthorized();
        $this->fromSpa()->getJson('/api/v1/recruiter/dashboard')->assertUnauthorized();
    }
}
