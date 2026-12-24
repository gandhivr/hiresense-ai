<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * For local development, where MAIL_MAILER=log writes emails to storage/logs/mail.log instead of
 * sending them: prints the newest ones with their links, so "forgot your password" and "confirm
 * your email" can be tried without a mail server. The browser journeys use it the same way.
 */
class ShowMailLinks extends Command
{
    protected $signature = 'hiresense:mail-links
        {--to= : Only emails to this address}
        {--limit=5 : How many emails, newest first}
        {--json : Print JSON (for scripts)}
        {--path= : The log to read (default: storage/logs/mail.log)}';

    protected $description = 'Show the links in emails written to the mail log (MAIL_MAILER=log)';

    /** Monolog starts every entry with "[date] channel.LEVEL: ". */
    private const ENTRY = '/^\[(\d{4}-\d{2}-\d{2}[ T][0-9:.+\-]+)\] [\w-]+\.[A-Z]+: /m';

    public function handle(): int
    {
        $path = $this->option('path') ?: storage_path('logs/mail.log');
        $limit = max(1, (int) $this->option('limit'));
        $to = Str::lower((string) $this->option('to'));

        $emails = File::exists($path) ? $this->read($path) : [];
        if ($to !== '') {
            $emails = array_values(array_filter($emails, fn ($e) => str_contains(Str::lower($e['to']), $to)));
        }
        $emails = array_slice(array_reverse($emails), 0, $limit);

        if ($this->option('json')) {
            $this->line(json_encode($emails, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($emails === []) {
            $this->info(File::exists($path)
                ? 'No emails'.($to !== '' ? " to {$to}" : '').' in '.$path.' yet. The queue worker sends them, so check that it is running.'
                : "No mail log at {$path}. Set MAIL_MAILER=log and MAIL_LOG_CHANNEL=mail in backend/.env.");

            return self::SUCCESS;
        }

        foreach ($emails as $email) {
            $this->newLine();
            $this->line("<options=bold>{$email['subject']}</>");
            $this->line("To {$email['to']}, {$email['sent_at']}");
            foreach ($email['links'] as $link) {
                $this->line("  {$link}");
            }
        }

        return self::SUCCESS;
    }

    /** @return list<array{to: string, subject: string, sent_at: string, links: list<string>}> oldest first */
    private function read(string $path): array
    {
        // The newest emails are at the end; a long-lived log can be large.
        $size = filesize($path) ?: 0;
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, $size - 2_000_000));
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        $parts = preg_split(self::ENTRY, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $emails = [];
        // [before, date, body, date, body, ...]
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $body = $parts[$i + 1];
            if (! preg_match('/^To: (.+)$/mi', $body, $to)) {
                continue; // not an email
            }
            preg_match('/^Subject: (.+)$/mi', $body, $subject);
            // Links from the plain-text part: the HTML part repeats them, HTML-escaped.
            $plain = Str::contains($body, 'Content-Type: text/html') ? Str::before($body, 'Content-Type: text/html') : $body;
            preg_match_all('#https?://[^\s<>"\')\]]+#', $plain, $links);

            $emails[] = [
                'to' => trim($to[1]),
                'subject' => trim($subject[1] ?? ''),
                'sent_at' => $parts[$i],
                'links' => array_values(array_unique(array_map(fn ($l) => html_entity_decode(rtrim($l, '.,'), ENT_QUOTES), $links[0]))),
            ];
        }

        return $emails;
    }
}
