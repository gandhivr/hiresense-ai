<?php

namespace Tests\Feature\Account;

use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Confirming an email address: sent on sign-up, opened in the app, confirmed through the API. */
class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['hiresense.frontend_url' => 'https://app.example.test']);
    }

    /** The API address the app calls for a link in the email (what VerifyEmailPage does). */
    private function apiPathFor(User $user): string
    {
        $url = (new VerifyEmailNotification)->toMail($user)->actionUrl;
        $this->assertStringStartsWith('https://app.example.test/verify-email?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return "/api/v1/auth/email/verify/{$q['id']}/{$q['hash']}?expires={$q['expires']}&signature={$q['signature']}";
    }

    public function test_signing_up_sends_a_confirmation_email(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', [
            'name' => 'Asha Demo', 'email' => 'asha@example.test', 'role' => 'candidate',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ])->assertCreated()->assertJsonPath('data.email_verified', false);

        $user = User::where('email', 'asha@example.test')->firstOrFail();
        Notification::assertSentTo($user, VerifyEmailNotification::class);
        $this->assertFalse($user->hasVerifiedEmail());
    }

    public function test_the_link_confirms_the_address_without_signing_in(): void
    {
        $user = User::factory()->candidate()->unverified()->create();

        $this->fromSpa()->postJson($this->apiPathFor($user))
            ->assertOk()
            ->assertJsonPath('data.already_confirmed', false)
            ->assertJsonPath('message', 'Thanks! Your email address is confirmed.');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame(1, AuditLog::where('action', 'auth.email_verified')->where('user_id', $user->id)->count());

        // Opening it again is harmless.
        $this->fromSpa()->postJson($this->apiPathFor($user))->assertOk()->assertJsonPath('data.already_confirmed', true);
        $this->assertSame(1, AuditLog::where('action', 'auth.email_verified')->count());

        $this->actingAs($user->fresh())->getJson('/api/v1/me')->assertJsonPath('data.email_verified', true);
    }

    public function test_a_changed_expired_or_tampered_link_is_refused(): void
    {
        $user = User::factory()->candidate()->unverified()->create();
        $path = $this->apiPathFor($user);

        // Tampered signature.
        $this->fromSpa()->postJson(str_replace('signature=', 'signature=0', $path))
            ->assertForbidden()->assertJsonPath('message', 'This link has expired or isn’t complete. Ask for a new one from your account page.');

        // Another account's id with this signature.
        $other = User::factory()->candidate()->unverified()->create();
        $this->fromSpa()->postJson(str_replace("/verify/{$user->id}/", "/verify/{$other->id}/", $path))->assertForbidden();

        // An address changed since the link was sent: the hash no longer matches.
        $user->forceFill(['email' => 'new-address@example.test'])->save();
        $this->fromSpa()->postJson($path)->assertForbidden()->assertJsonPath('message', EmailVerificationController::BAD_LINK);

        // Too old.
        $fresh = $this->apiPathFor($user->fresh());
        $this->travel(25)->hours();
        $this->fromSpa()->postJson($fresh)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_a_new_link_can_be_asked_for_from_the_account(): void
    {
        $user = User::factory()->candidate()->unverified()->create(['email' => 'asha@example.test']);

        $this->actingAs($user)->fromSpa()->postJson('/api/v1/account/email/verification-notification')
            ->assertOk()->assertJsonPath('message', 'We’ve sent a new confirmation link to asha@example.test.');
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);

        $verified = User::factory()->candidate()->create();
        $this->actingAs($verified)->postJson('/api/v1/account/email/verification-notification')
            ->assertOk()->assertJsonPath('message', 'Your email address is already confirmed.');
        Notification::assertNotSentTo($verified, VerifyEmailNotification::class);
    }

    public function test_asking_for_new_links_is_limited(): void
    {
        $user = User::factory()->candidate()->unverified()->create();
        $this->actingAs($user)->fromSpa();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/account/email/verification-notification')->assertOk();
        }
        $this->postJson('/api/v1/account/email/verification-notification')->assertTooManyRequests();
    }
}
