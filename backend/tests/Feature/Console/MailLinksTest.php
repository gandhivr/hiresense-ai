<?php

namespace Tests\Feature\Console;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** hiresense:mail-links reads the emails MAIL_MAILER=log wrote, so links can be followed without a mail server. */
class MailLinksTest extends TestCase
{
    use RefreshDatabase;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = storage_path('framework/testing/mail-links-'.getmypid().'.log');
        File::delete($this->log);
        config([
            'mail.default' => 'log',
            'mail.mailers.log.channel' => 'mail',
            'logging.channels.mail.path' => $this->log,
            'hiresense.frontend_url' => 'https://app.example.test',
        ]);
    }

    protected function tearDown(): void
    {
        File::delete($this->log);
        parent::tearDown();
    }

    /** @return list<array{to: string, subject: string, sent_at: string, links: list<string>}> */
    private function links(array $options = []): array
    {
        Artisan::call('hiresense:mail-links', ['--path' => $this->log, '--json' => true, ...$options]);

        return json_decode(Artisan::output(), true);
    }

    public function test_it_lists_the_newest_emails_with_their_links(): void
    {
        $asha = User::factory()->unverified()->create(['name' => 'Asha Fictional', 'email' => 'asha@example.test']);
        $kiran = User::factory()->create(['email' => 'kiran@example.test']);

        $asha->notify(new VerifyEmailNotification);
        $kiran->notify(new ResetPasswordNotification('a-reset-token'));

        $all = $this->links();
        $this->assertCount(2, $all);
        $this->assertSame('kiran@example.test', $all[0]['to']); // newest first
        $this->assertSame('Choose a new HireSense password', $all[0]['subject']);
        // The email header also links to APP_URL; the action link is the one that matters.
        $this->assertContains('https://app.example.test/reset-password?token=a-reset-token&email=kiran%40example.test', $all[0]['links']);

        $mine = $this->links(['--to' => 'ASHA@example.test']);
        $this->assertCount(1, $mine);
        $this->assertSame('Confirm your email for HireSense', $mine[0]['subject']);
        $verify = array_values(array_filter($mine[0]['links'], fn ($l) => str_contains($l, '/verify-email?')));
        $this->assertCount(1, $verify);
        $this->assertStringStartsWith('https://app.example.test/verify-email?id='.$asha->id.'&hash=', $verify[0]);
        $this->assertStringContainsString('&signature=', $verify[0]);

        $this->assertCount(1, $this->links(['--limit' => 1]));
    }

    public function test_without_a_log_it_says_how_to_turn_it_on(): void
    {
        $this->artisan('hiresense:mail-links', ['--path' => $this->log])
            ->expectsOutputToContain('Set MAIL_MAILER=log and MAIL_LOG_CHANNEL=mail')
            ->assertSuccessful();
    }
}
