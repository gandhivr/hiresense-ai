<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Rate limits on sign-in, uploads and anything that calls the AI service, and the 429
 * answer the app shows. The limiters count every request, valid or not.
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
    }

    public function test_one_address_cant_try_many_accounts(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => "guess{$i}@example.test", 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        $res = $this->postJson('/api/v1/auth/login', ['email' => 'guess99@example.test', 'password' => 'wrong']);

        $res->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many sign-in attempts. Wait a minute, then try again.')
            ->assertHeader('Retry-After');
        $this->assertGreaterThan(0, $res->json('retry_after'));
    }

    public function test_uploads_are_limited_per_person(): void
    {
        $candidate = User::factory()->candidate()->create();
        $this->actingAs($candidate)->fromSpa();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/resumes', [])->assertUnprocessable(); // still counts
        }

        $this->postJson('/api/v1/resumes', [])
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many requests. Wait a minute, then try again.');

        // Someone else isn't affected.
        $this->actingAs(User::factory()->candidate()->create())->postJson('/api/v1/resumes', [])->assertUnprocessable();
    }

    public function test_requests_that_call_the_ai_service_share_one_limit(): void
    {
        $this->actingAs(User::factory()->candidate()->create())->fromSpa();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/analyses', [])->assertUnprocessable();
            $this->postJson('/api/v1/jobs/999999/applications', [])->assertNotFound();
        }

        $this->postJson('/api/v1/analyses', [])->assertTooManyRequests();
    }

    public function test_recruiter_writes_are_limited(): void
    {
        $this->actingAs($this->recruiterWithOrg())->fromSpa();

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/v1/jobs', [])->assertUnprocessable();
        }

        $this->postJson('/api/v1/jobs', [])->assertTooManyRequests();
    }

    public function test_reads_have_a_baseline_limit(): void
    {
        $this->actingAs(User::factory()->candidate()->create())->fromSpa();

        for ($i = 0; $i < 240; $i++) {
            $this->getJson('/api/v1/resumes')->assertOk();
        }

        $this->getJson('/api/v1/resumes')->assertTooManyRequests();
    }

    public function test_every_route_has_the_baseline_limit_and_every_change_its_own(): void
    {
        $withoutBaseline = [];
        $changesWithoutOwnLimit = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $throttles = collect($route->gatherMiddleware())
                ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));
            $name = implode('|', $route->methods()).' '.$route->uri();

            if (! $throttles->contains('throttle:api')) {
                $withoutBaseline[] = $name;
            }
            // Signing out must always work, so it has only the baseline.
            $isChange = array_diff($route->methods(), ['GET', 'HEAD']) !== [];
            if ($isChange && $route->uri() !== 'api/v1/auth/logout' && $throttles->count() < 2) {
                $changesWithoutOwnLimit[] = $name;
            }
        }

        $this->assertSame([], $withoutBaseline, 'Routes without the baseline limit');
        $this->assertSame([], $changesWithoutOwnLimit, 'Changes without a limit of their own');
    }
}
