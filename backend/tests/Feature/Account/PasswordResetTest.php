<?php

namespace Tests\Feature\Account;

use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** "Forgot your password?": an email link, then a new password. Nothing reveals who has an account. */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['hiresense.frontend_url' => 'https://app.example.test']);
    }

    private function tokenSentTo(User $user): string
    {
        $token = null;
        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    public function test_the_answer_is_the_same_whether_or_not_the_account_exists(): void
    {
        $user = User::factory()->candidate()->create(['email' => 'asha@example.test']);

        $known = $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'Asha@Example.test']);
        $unknown = $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.test']);

        $known->assertOk()->assertExactJson(['message' => PasswordResetController::LINK_SENT]);
        $unknown->assertOk()->assertExactJson(['message' => PasswordResetController::LINK_SENT]);
        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
        Notification::assertCount(1);
        // The log names the account that exists, and stores no typed address.
        $this->assertSame(1, AuditLog::where('action', 'auth.password_reset_requested')->count());
        $this->assertStringNotContainsString('nobody@', (string) AuditLog::all()->toJson());
    }

    public function test_the_email_links_to_the_app_and_is_queued(): void
    {
        $user = User::factory()->candidate()->create(['name' => 'Asha Demo', 'email' => 'asha@example.test']);
        $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'asha@example.test'])->assertOk();

        $mail = (new ResetPasswordNotification($this->tokenSentTo($user)))->toMail($user);

        $this->assertInstanceOf(ShouldQueue::class, new ResetPasswordNotification('t'));
        $this->assertSame('Choose a new HireSense password', $mail->subject);
        $this->assertSame('Hello Asha,', $mail->greeting);
        $this->assertStringStartsWith('https://app.example.test/reset-password?token=', $mail->actionUrl);
        $this->assertStringContainsString('email=asha%40example.test', $mail->actionUrl);
    }

    public function test_a_second_request_within_a_minute_sends_nothing_new(): void
    {
        $user = User::factory()->candidate()->create(['email' => 'asha@example.test']);
        $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'asha@example.test'])->assertOk();
        $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'asha@example.test'])
            ->assertOk()->assertJsonPath('message', PasswordResetController::LINK_SENT);

        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
        $this->assertSame('throttled', AuditLog::latest('id')->first()->properties['reason']);
    }

    public function test_the_link_sets_a_new_password_once_and_signs_out_everywhere(): void
    {
        $user = User::factory()->candidate()->unverified()->create(['email' => 'asha@example.test', 'password' => 'old-password-1']);
        $rememberBefore = $user->getRememberToken();
        $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'asha@example.test']);
        $token = $this->tokenSentTo($user);

        $reset = fn () => $this->fromSpa()->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'asha@example.test',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ]);

        $reset()->assertOk()->assertJsonPath('message', 'Your password has been changed. Sign in with your new password.');

        $user->refresh();
        $this->assertTrue(Hash::check('new-password-2', $user->password));
        $this->assertNotSame($rememberBefore, $user->getRememberToken(), 'remember-me cookies must stop working');
        $this->assertTrue($user->hasVerifiedEmail(), 'opening the link proves the inbox is theirs');
        $this->assertSame(1, AuditLog::where('action', 'auth.password_reset')->where('user_id', $user->id)->count());
        $this->assertGuest('web');

        // The link works once.
        $reset()->assertUnprocessable()->assertJsonPath('errors.token.0', PasswordResetController::BAD_LINK);

        // Old password out, new one in.
        $this->assertFalse(Auth::guard('web')->validate(['email' => 'asha@example.test', 'password' => 'old-password-1']));
        $this->assertTrue(Auth::guard('web')->validate(['email' => 'asha@example.test', 'password' => 'new-password-2']));
    }

    public function test_a_wrong_token_and_an_unknown_address_get_the_same_answer(): void
    {
        User::factory()->candidate()->create(['email' => 'asha@example.test']);
        $payload = ['password' => 'new-password-2', 'password_confirmation' => 'new-password-2'];

        $this->fromSpa()->postJson('/api/v1/auth/reset-password', $payload + ['token' => str_repeat('a', 64), 'email' => 'asha@example.test'])
            ->assertUnprocessable()->assertJsonPath('errors.token.0', PasswordResetController::BAD_LINK);
        $this->fromSpa()->postJson('/api/v1/auth/reset-password', $payload + ['token' => str_repeat('a', 64), 'email' => 'nobody@example.test'])
            ->assertUnprocessable()->assertJsonPath('errors.token.0', PasswordResetController::BAD_LINK);
    }

    public function test_the_new_password_follows_the_usual_rules(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/reset-password', [
            'token' => 'x', 'email' => 'asha@example.test', 'password' => 'short', 'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_one_address_can_only_be_sent_a_few_links(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'target@example.test'])->assertOk();
            $this->travel(61)->seconds();
        }
        $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => 'target@example.test'])->assertTooManyRequests();
    }
}
