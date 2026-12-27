<?php

namespace App\Actions\Assessments;

use App\Enums\AttemptStatus;
use App\Enums\MonitoringEvent;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monitoring of an attempt whose invitation asked for it: which window may answer, and what the
 * page noticed. The facts come from the candidate's own browser, so they can be incomplete; the
 * hiring team reads them next to the answers, and nothing is decided from them.
 */
final class MonitorAttempt
{
    /** Enough for any honest attempt; more would only be a page flooding the report. */
    public const MAX_EVENTS = 500;

    /** Makes this window the one that may answer. Taking over from another window is recorded. */
    public function open(AssessmentAttempt $attempt, string $window): void
    {
        DB::transaction(function () use ($attempt, $window) {
            $current = $this->lockOpen($attempt);
            if ($current->active_window === $window) {
                return; // the same page, reloaded
            }
            if ($current->active_window !== null) {
                $this->add($current, MonitoringEvent::OtherWindow, now());
            }
            $current->forceFill(['active_window' => $window])->save();
        });
    }

    /**
     * @param  list<array{type: string, ago_ms: int, position?: int|null, seconds?: int|null, characters?: int|null}>  $events
     */
    public function record(AssessmentAttempt $attempt, string $window, array $events): void
    {
        DB::transaction(function () use ($attempt, $window, $events) {
            $current = $this->lockOpen($attempt);
            self::checkWindow($current, $window);

            $room = self::MAX_EVENTS - $current->events()->count();
            // Camera facts count only when the candidate was told the camera is used.
            $events = array_values(array_filter(
                $events,
                fn (array $e) => $current->camera || ! MonitoringEvent::from($e['type'])->needsCamera(),
            ));

            foreach (array_slice($events, 0, max(0, $room)) as $event) {
                // Timed by the server: the page says only how long ago it was.
                $at = now()->subMilliseconds($event['ago_ms']);
                $position = $event['position'] ?? null;
                $this->add(
                    $current,
                    MonitoringEvent::from($event['type']),
                    $at->lessThan($current->started_at) ? $current->started_at : $at,
                    isset($current->questions()[$position ?? -1]) ? $position : null,
                    $event['seconds'] ?? null,
                    $event['characters'] ?? null,
                );
            }
        });
    }

    /** In a monitored attempt, only the window that opened it last may answer. */
    public static function checkWindow(AssessmentAttempt $attempt, ?string $window): void
    {
        if ($attempt->monitored && $attempt->active_window !== $window) {
            throw ValidationException::withMessages(['window' => 'This assessment is open in another window.']);
        }
    }

    private function lockOpen(AssessmentAttempt $attempt): AssessmentAttempt
    {
        $current = AssessmentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
        if (! $current->monitored || $current->status !== AttemptStatus::InProgress || $current->isPastDeadline()) {
            throw ValidationException::withMessages(['attempt' => 'This assessment isn’t being monitored.']);
        }

        return $current;
    }

    private function add(
        AssessmentAttempt $attempt,
        MonitoringEvent $type,
        CarbonInterface $at,
        ?int $position = null,
        ?int $seconds = null,
        ?int $characters = null,
    ): void {
        (new AssessmentEvent)->forceFill([
            'assessment_attempt_id' => $attempt->id,
            'type' => $type,
            'position' => $position,
            'seconds' => $seconds,
            'characters' => $characters,
            'occurred_at' => $at,
        ])->save();
    }
}
