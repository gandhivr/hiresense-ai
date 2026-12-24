<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * "Confirm your email address", sent when an account is created and on request. The link opens
 * the React app, which confirms it through the API (AppServiceProvider builds the URL).
 */
class VerifyEmailNotification extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.verification.expire', 1440);
        $lasts = $minutes >= 120 ? intdiv($minutes, 60).' hours' : $minutes.' minutes';

        return (new MailMessage)
            ->subject('Confirm your email for HireSense')
            ->greeting('Hello '.ResetPasswordNotification::firstName($notifiable).',')
            ->line('Confirm that this is your email address, so you can always get back into your HireSense account:')
            ->action('Confirm my email', $this->verificationUrl($notifiable))
            ->line("The link works for {$lasts}. You can ask for a new one from your account page.")
            ->line('If you didn’t create a HireSense account, ignore this email.');
    }
}
