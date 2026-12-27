<?php

namespace App\Http\Resources;

use App\Enums\AttemptStatus;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An assessment as the candidate sees it. While it is in progress, the questions come without
 * the answer key or the marking guide; after it is submitted, the questions aren't shown again
 * and neither are marks: marking is the hiring team's. In a one-at-a-time round, only the
 * question they are on is sent, never the ones to come.
 *
 * @mixin AssessmentAttempt
 */
class AttemptResource extends JsonResource
{
    /** Include the questions and saved answers (the detail view of an attempt in progress). */
    public bool $withPaper = false;

    public function toArray(Request $request): array
    {
        $job = $this->relationLoaded('application') ? $this->application?->jobPosting : null;
        $inProgress = $this->status === AttemptStatus::InProgress;
        $showPaper = $this->withPaper && $inProgress;

        return [
            'id' => $this->id,
            'application_id' => $this->application_id,
            'status' => $this->displayStatus(),
            // 2 or more is a retest. Why the team allowed it stays with the team.
            'try_number' => $this->try_number,
            'round' => [
                'type' => $this->round_type->value,
                'type_label' => $this->round_type->label(),
                'title' => $this->round_title,
                'instructions' => $this->instructions,
                'minutes' => $this->minutesAllowed(),
            ],
            'job' => $job ? [
                'id' => $job->id,
                'title' => $job->title,
                'organization' => $job->relationLoaded('organization') ? $job->organization?->name : null,
            ] : null,
            // Whether the page watches for leaving, pasting and so on; the rules say so before Start.
            'monitored' => (bool) $this->monitored,
            // Whether it can be taken only with the camera on. The picture never leaves the browser.
            'camera' => (bool) $this->camera,
            // One question at a time, in order, with no way back.
            'one_at_a_time' => $this->isOneAtATime(),
            'question_count' => $this->paper !== null ? count($this->questions()) : $this->expectedQuestions(),
            'available_until' => $this->available_until?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'deadline_at' => $this->deadline_at?->toIso8601String(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'submitted_by' => $this->submitted_by,
            'questions' => $this->when($showPaper, fn () => array_map(fn (array $q, int $i) => [
                'position' => $i,
                'type' => $q['type'],
                'topic' => $q['topic'],
                'body' => $q['body'],
                'marks' => $q['marks'],
                'options' => $q['options'] === null ? null : array_map(fn ($o) => ['id' => $o['id'], 'text' => $o['text']], $q['options']),
                'code_language' => $q['code_language'],
            ], $this->openQuestions(), array_keys($this->openQuestions()))),
            'answers' => $this->when($showPaper, fn () => $this->answers->whereIn('position', array_keys($this->openQuestions()))->map(fn (AssessmentAnswer $a) => [
                'position' => $a->position,
                'selected_options' => $a->selected_options ?? [],
                'text' => $a->text ?? '',
                'saved_at' => $a->updated_at?->toIso8601String(),
            ])->values()),
        ];
    }

    /** @return array<int, array<string, mixed>> the questions they may see now, by position */
    private function openQuestions(): array
    {
        return $this->isOneAtATime()
            ? array_intersect_key($this->questions(), [$this->current_position => true])
            : $this->questions();
    }

    /** Before the start, the questions aren't drawn yet: how many the round will give, and how many were prepared. */
    private function expectedQuestions(): ?int
    {
        if (! $this->relationLoaded('round') || $this->round === null) {
            return null;
        }
        $pool = $this->round->questions_count ?? $this->round->questions()->count();

        return $this->round->drawCount((int) $pool) + count($this->prepared ?? []);
    }
}
