<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The "choose a new password" email. Queued, so asking for a reset answers just as fast whether
 * or not an account uses that address. The link opens the React app (AppServiceProvider).
 */
class ResetPasswordNotification extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject('Choose a new HireSense password')
            ->greeting('Hello '.self::firstName($notifiable).',')
            ->line('Someone asked to reset the password for your HireSense account. If that was you, choose a new password here:')
            ->action('Choose a new password', $this->resetUrl($notifiable))
            ->line("The link works once, for {$minutes} minutes. Choosing a new password signs you out on every other device.")
            ->line('If you didn’t ask for this, ignore this email. Your password stays the same.');
    }

    public static function firstName(object $notifiable): string
    {
        $name = trim((string) ($notifiable->name ?? ''));

        return $name === '' ? 'there' : explode(' ', $name)[0];
    }
}
