<?php

namespace Tests\Feature\Console;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** `php artisan hiresense:create-admin`: how a real server gets its first admin. */
class CreateAdminTest extends TestCase
{
    use RefreshDatabase;

    private const PROMPT = 'Password (at least 12 characters; leave empty to generate one)';

    public function test_it_creates_an_active_admin_with_the_password_typed(): void
    {
        $this->artisan('hiresense:create-admin', ['--name' => 'Ops Admin', '--email' => 'Ops@Example.test'])
            ->expectsQuestion(self::PROMPT, 'correct-horse-battery')
            ->expectsOutputToContain('Admin account created for ops@example.test.')
            ->doesntExpectOutputToContain('Password:')
            ->assertSuccessful();

        $admin = User::where('email', 'ops@example.test')->firstOrFail();
        $this->assertSame(Role::Admin, $admin->role);
        $this->assertSame('active', $admin->status);
        $this->assertTrue(Hash::check('correct-horse-battery', $admin->password));

        $log = AuditLog::where('action', AuditAction::AdminCreated->value)->sole();
        $this->assertNull($log->user_id); // nobody signed in: the command line
        $this->assertSame($admin->id, $log->subject_id);
        $this->assertSame('php artisan hiresense:create-admin', $log->user_agent);
    }

    public function test_without_a_terminal_it_generates_a_password_and_shows_it_once(): void
    {
        Artisan::call('hiresense:create-admin', ['--name' => 'Ops Admin', '--email' => 'ops@example.test', '--no-interaction' => true]);
        $this->assertSame(1, preg_match('/Password: (\S+)/', Artisan::output(), $match));
        $this->assertGreaterThanOrEqual(24, strlen($match[1]));

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'ops@example.test', 'password' => $match[1]])
            ->assertOk()
            ->assertJsonPath('data.role', 'admin');
    }

    public function test_it_refuses_a_taken_email_a_bad_email_and_a_short_password(): void
    {
        User::factory()->candidate()->create(['email' => 'taken@example.test']);

        $this->artisan('hiresense:create-admin', ['--name' => 'A', '--email' => 'taken@example.test'])
            ->expectsOutputToContain('already been taken')
            ->assertFailed();
        $this->artisan('hiresense:create-admin', ['--name' => 'A', '--email' => 'not-an-email'])
            ->expectsOutputToContain('valid email')
            ->assertFailed();
        $this->artisan('hiresense:create-admin', ['--name' => 'A', '--email' => 'new@example.test'])
            ->expectsQuestion(self::PROMPT, 'too-short')
            ->expectsOutputToContain('at least 12 characters')
            ->assertFailed();

        $this->assertSame(0, User::where('role', Role::Admin->value)->count());
    }
}
