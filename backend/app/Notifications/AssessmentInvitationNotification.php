<?php

namespace App\Notifications;

use App\Models\AssessmentAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "You're invited to an assessment": what it is, how long it takes, and when to start by. */
class AssessmentInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Cancelled before the email went out: then there is nothing to send. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(private readonly AssessmentAttempt $attempt, private readonly int $questionCount) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $attempt = $this->attempt->loadMissing('application.jobPosting.organization');
        $job = $attempt->application?->jobPosting;
        $where = trim(($job?->title ?? 'a job').($job?->organization ? ' at '.$job->organization->name : ''));
        $minutes = $attempt->minutesAllowed();
        $questions = $this->questionCount === 1 ? '1 question' : "{$this->questionCount} questions";

        $mail = (new MailMessage)
            ->subject("Assessment for {$where}: {$attempt->round_title}")
            ->greeting('Hello '.ResetPasswordNotification::firstName($notifiable).',')
            ->line($attempt->try_number > 1
                ? "The hiring team for {$where} has invited you to take an assessment again: {$attempt->round_title}. It starts from the beginning, and they keep your earlier answers too."
                : "The hiring team for {$where} has invited you to an assessment: {$attempt->round_title}.")
            ->line("It has {$questions} and takes {$minutes} minutes once you start. Start it any time before "
                .$attempt->available_until?->format('j F Y, H:i T').'.')
            ->action('Open the assessment', rtrim((string) config('hiresense.frontend_url'), '/')."/candidate/assessments/{$attempt->id}")
            ->line('Choose a quiet moment: once you start, the timer keeps running even if you close the page.');

        return $attempt->camera
            ? $mail->line('You need a computer with a camera, and it stays on during the test. The picture is checked in your own browser and is never sent or saved. No camera, or need another arrangement? Ask the hiring team before you start.')
            : $mail;
    }
}
