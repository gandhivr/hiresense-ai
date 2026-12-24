<?php

namespace Tests\Feature\Admin;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The admin area: who may enter, the health check, accounts and the activity log. */
class AdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create(['name' => 'Demo Admin']);
    }

    private function fakeAiService(bool $up = true): void
    {
        Http::fake([
            'http://ai.test/internal/v1/ping' => $up ? Http::response(['status' => 'ok']) : Http::response(null, 503),
            'http://ai.test/internal/v1/llm/status' => Http::response(['enabled' => false, 'ready' => false, 'provider' => 'none', 'model' => null, 'message' => 'Off']),
        ]);
    }

    public function test_only_admins_can_enter(): void
    {
        $this->fromSpa()->getJson('/api/v1/admin/overview')->assertUnauthorized();

        foreach ([User::factory()->candidate()->create(), $this->recruiterWithOrg()] as $user) {
            $this->actingAs($user)->fromSpa();
            $this->getJson('/api/v1/admin/overview')->assertForbidden();
            $this->getJson('/api/v1/admin/users')->assertForbidden();
            $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();
            $this->patchJson("/api/v1/admin/users/{$user->id}", ['status' => 'active'])->assertForbidden();
        }
    }

    public function test_overview_reports_health_and_counts(): void
    {
        $this->fakeAiService();
        User::factory()->candidate()->count(2)->create();
        $this->recruiterWithOrg();
        DB::table('failed_jobs')->insert([
            'uuid' => 'demo-uuid', 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ParseResume']),
            'exception' => "App\\Services\\Ai\\AiServiceUnavailable: The AI service could not be reached. in C:\\app\\AiClient.php:85\nStack trace:\n#0 ...",
            'failed_at' => now(),
        ]);

        $res = $this->actingAs($this->admin())->fromSpa()->getJson('/api/v1/admin/overview')->assertOk();

        $res->assertJsonPath('data.health.database.ok', true)
            ->assertJsonPath('data.health.ai_service.ok', true)
            ->assertJsonPath('data.health.ai_writing.enabled', false)
            ->assertJsonPath('data.health.queue.failed', 1)
            ->assertJsonPath('data.health.queue.recent_failures.0.job', 'ParseResume')
            ->assertJsonPath('data.health.queue.recent_failures.0.error', 'AiServiceUnavailable: The AI service could not be reached.')
            ->assertJsonPath('data.counts.users.candidate', 2)
            ->assertJsonPath('data.counts.users.recruiter', 1)
            ->assertJsonPath('data.counts.users.admin', 1);
        $this->assertStringNotContainsString('C:\\\\app', $res->getContent());
    }

    public function test_overview_says_when_the_ai_service_is_down(): void
    {
        $this->fakeAiService(up: false);

        $this->actingAs($this->admin())->fromSpa()->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.health.ai_service.ok', false)
            ->assertJsonPath('data.health.ai_service.message', 'The AI service answered 503.');
    }

    public function test_users_can_be_searched_and_filtered_without_exposing_secrets(): void
    {
        $admin = $this->admin();
        User::factory()->candidate()->create(['name' => 'Kiran Demo', 'email' => 'kiran.demo@example.test']);
        User::factory()->candidate()->create(['name' => 'Asha Demo', 'email' => 'asha.demo@example.test']);
        $recruiter = $this->recruiterWithOrg('Demo Hiring Co');

        $this->actingAs($admin)->fromSpa();
        $this->getJson('/api/v1/admin/users?q=kiran')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', 'kiran.demo@example.test')
            ->assertJsonMissingPath('data.0.password')->assertJsonMissingPath('data.0.remember_token');

        $this->getJson('/api/v1/admin/users?role=recruiter')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $recruiter->id)
            ->assertJsonPath('data.0.organization.name', 'Demo Hiring Co');

        // "%" is searched for literally, not as a wildcard.
        $this->getJson('/api/v1/admin/users?q=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/users?role=owner')->assertUnprocessable();
    }

    public function test_suspending_signs_the_account_out_and_is_logged(): void
    {
        $admin = $this->admin();
        $candidate = User::factory()->candidate()->create();

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/me')->assertOk();

        $this->actingAs($admin)->patchJson("/api/v1/admin/users/{$candidate->id}", ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $log = AuditLog::where('action', AuditAction::UserSuspended->value)->sole();
        $this->assertSame([$admin->id, $candidate->id], [$log->user_id, $log->subject_id]);

        // Their open session stops working at once, with a reason. (A session reloads the user on each
        // request, so this uses a fresh copy, as the browser's next request would.)
        $this->app['auth']->forgetGuards();
        $this->actingAs($candidate->fresh(), 'web')->getJson('/api/v1/me')
            ->assertUnauthorized()->assertJsonPath('message', 'This account is suspended.');

        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->patchJson("/api/v1/admin/users/{$candidate->id}", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame(1, AuditLog::where('action', AuditAction::UserReactivated->value)->count());

        // Setting the same status again changes nothing and logs nothing.
        $this->patchJson("/api/v1/admin/users/{$candidate->id}", ['status' => 'active'])->assertOk();
        $this->assertSame(1, AuditLog::where('action', AuditAction::UserReactivated->value)->count());
    }

    public function test_admins_cant_suspend_themselves_or_other_admins(): void
    {
        $admin = $this->admin();
        $other = User::factory()->admin()->create();

        $this->actingAs($admin)->fromSpa();
        $this->patchJson("/api/v1/admin/users/{$admin->id}", ['status' => 'suspended'])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'You can’t suspend your own account.');
        $this->patchJson("/api/v1/admin/users/{$other->id}", ['status' => 'suspended'])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'Admin accounts can’t be suspended here.');
        $this->assertSame('active', $other->fresh()->status);
    }

    public function test_activity_log_lists_newest_first_with_filters(): void
    {
        $admin = $this->admin();
        $candidate = User::factory()->candidate()->create(['name' => 'Kiran Demo']);

        // Kiran signs in and out; someone fails to sign in to Kiran's account.
        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => $candidate->email, 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => $candidate->email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->actingAs($admin);
        $all = $this->getJson('/api/v1/admin/audit-logs')->assertOk();
        $all->assertJsonPath('data.0.action', 'auth.logout')
            ->assertJsonPath('data.0.action_label', 'Signed out')
            ->assertJsonPath('data.0.actor.name', 'Kiran Demo')
            ->assertJsonPath('data.2.action', 'auth.login_failed')
            ->assertJsonPath('data.2.actor', null)
            ->assertJsonPath('data.2.subject.name', 'Kiran Demo')
            ->assertJsonPath('meta.retention_days', 90);
        $this->assertContains('auth', $all->json('meta.areas'));

        $this->getJson('/api/v1/admin/audit-logs?action=auth.login_failed')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/audit-logs?area=auth')->assertJsonCount(3, 'data');
        // A person's activity includes what was done to their account.
        $this->getJson("/api/v1/admin/audit-logs?user_id={$candidate->id}")->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/admin/audit-logs?from='.now()->addDay()->toDateString())->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/audit-logs?action=made.up')->assertUnprocessable();
    }
}
