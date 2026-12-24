<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test Candidate',
            'email' => 'cand@example.com',
            'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1',
            'role' => 'candidate',
        ], $overrides);
    }

    public function test_candidate_can_register_and_is_signed_in(): void
    {
        $res = $this->fromSpa()->postJson('/api/v1/auth/register', $this->registerPayload());

        $res->assertCreated()
            ->assertJsonPath('data.email', 'cand@example.com')
            ->assertJsonPath('data.role', 'candidate')
            ->assertJsonMissingPath('data.password');

        $user = User::where('email', 'cand@example.com')->firstOrFail();
        $this->assertSame(Role::Candidate, $user->role);
        $this->assertNotNull($user->candidateProfile);
        $this->assertAuthenticatedAs($user);
    }

    public function test_recruiter_registration_creates_organization_membership(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->registerPayload([
            'email' => 'rec@example.com',
            'role' => 'recruiter',
            'organization_name' => 'Acme Hiring',
        ]))->assertCreated()->assertJsonPath('data.organization.name', 'Acme Hiring');

        $user = User::where('email', 'rec@example.com')->firstOrFail();
        $this->assertSame(Role::Recruiter, $user->role);
        $this->assertSame('owner', $user->organizations()->first()->pivot->member_role);
    }

    public function test_recruiter_must_provide_organization_name(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->registerPayload(['role' => 'recruiter']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization_name');
    }

    public function test_nobody_can_self_register_as_admin(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->registerPayload(['role' => 'admin']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'cand@example.com']);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        User::factory()->create(['email' => 'cand@example.com']);

        $this->fromSpa()->postJson('/api/v1/auth/register', $this->registerPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_user_can_log_in_and_fetch_profile(): void
    {
        $user = User::factory()->recruiter()->create(['email' => 'rec@example.com']);

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'rec@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.role', 'recruiter');

        $this->fromSpa()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email', 'rec@example.com');
    }

    public function test_wrong_password_gives_generic_error(): void
    {
        User::factory()->create(['email' => 'cand@example.com']);

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'cand@example.com', 'password' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');

        $this->assertGuest();
    }

    public function test_suspended_user_cannot_log_in(): void
    {
        $user = User::factory()->create(['email' => 'cand@example.com']);
        $user->status = 'suspended';
        $user->save();

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'cand@example.com', 'password' => 'password'])
            ->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_login_is_rate_limited(): void
    {
        User::factory()->create(['email' => 'cand@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'cand@example.com', 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'cand@example.com', 'password' => 'password'])
            ->assertTooManyRequests();
    }

    public function test_logout_ends_the_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->fromSpa()->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertGuest('web');
    }

    public function test_me_requires_authentication_and_answers_json(): void
    {
        $this->fromSpa()->getJson('/api/v1/me')->assertUnauthorized()->assertJsonStructure(['message']);
    }
}
