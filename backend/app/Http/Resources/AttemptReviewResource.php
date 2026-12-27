<?php

namespace App\Http\Resources;

use App\Enums\AttemptStatus;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An attempt as the hiring team sees it. In lists: where it stands and its marks. In the detail
 * view (answers loaded, once submitted): every question with the answer key or marking guide,
 * the candidate's answer, and who marked it. Marks are a record for people to read; nothing
 * acts on them.
 *
 * @mixin AssessmentAttempt
 */
class AttemptReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $submitted = $this->status === AttemptStatus::Submitted;
        $application = $this->relationLoaded('application') ? $this->application : null;
        $passMark = $this->relationLoaded('round') ? $this->round?->pass_mark : null;
        $answers = $this->relationLoaded('answers') ? $this->answers->keyBy('position') : null;

        return [
            'id' => $this->id,
            'application_id' => $this->application_id,
            'round_id' => $this->assessment_round_id,
            'status' => $this->displayStatus(),
            'try_number' => $this->try_number,
            'retest_reason' => $this->retest_reason,
            // In the detail view: every try at this round, this one included.
            'tries' => $this->when((bool) $application?->relationLoaded('attempts'), fn () => $application->attempts
                ->map(fn (AssessmentAttempt $a) => ['id' => $a->id, 'try_number' => $a->try_number, 'status' => $a->displayStatus()])
                ->values()),
            'round' => [
                'type' => $this->round_type->value,
                'type_label' => $this->round_type->label(),
                'title' => $this->round_title,
                'minutes' => $this->minutesAllowed(),
                'extra_minutes' => $this->extra_minutes,
                'pass_mark' => $passMark,
            ],
            'invited_by' => $this->relationLoaded('inviter') ? $this->inviter?->name : null,
            'available_until' => $this->available_until?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'deadline_at' => $this->deadline_at?->toIso8601String(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'submitted_by' => $this->submitted_by,
            'monitored' => (bool) $this->monitored,
            'camera' => (bool) $this->camera,
            'question_count' => $this->paper !== null ? count($this->questions()) : null,
            'marks' => $submitted ? [
                'awarded' => $this->marks_awarded ?? 0.0,
                'available' => $this->marks_available,
                'to_mark' => $this->unmarkedCount(),
            ] : null,
            'candidate' => $application?->relationLoaded('candidate') ? [
                'name' => $application->candidate?->name,
                'email' => $application->candidate?->email,
            ] : null,
            'job' => $application?->relationLoaded('jobPosting') ? [
                'id' => $application->jobPosting?->id,
                'title' => $application->jobPosting?->title,
            ] : null,
            // Facts from the candidate's browser, for a person to weigh. Never a verdict.
            'monitoring' => $this->when((bool) $this->monitored && $this->relationLoaded('events'), fn () => [
                'connected' => $this->active_window !== null,
                'events' => $this->events->map(fn (AssessmentEvent $e) => [
                    'id' => $e->id,
                    'type' => $e->type->value,
                    'label' => $e->type->label(),
                    'position' => $e->position,
                    'seconds' => $e->seconds,
                    'characters' => $e->characters,
                    'occurred_at' => $e->occurred_at?->toIso8601String(),
                ])->values(),
            ]),
            // AI help for the team, in the detail view only. The candidate's own resource has neither.
            'ai' => $this->when($submitted && $this->relationLoaded('markSuggestions'), fn () => [
                'marks' => $this->markSuggestions ? new AiGenerationResource($this->markSuggestions) : null,
                'summary' => $this->aiSummary ? new AiGenerationResource($this->aiSummary) : null,
            ]),
            'questions' => $this->when($submitted && $answers !== null, fn () => array_map(function (array $q, int $i) use ($answers) {
                /** @var AssessmentAnswer|null $a */
                $a = $answers->get($i);

                return [
                    'position' => $i,
                    'type' => $q['type'],
                    'topic' => $q['topic'],
                    'body' => $q['body'],
                    'marks' => $q['marks'],
                    'options' => $q['options'],
                    'correct_options' => $q['correct_options'],
                    'key_points' => $q['key_points'],
                    'code_language' => $q['code_language'],
                    // A question prepared for this applicant: what it is about, if an AI drafted it.
                    'about' => $q['about'] ?? null,
                    'ai_drafted' => (bool) ($q['ai_drafted'] ?? false),
                    'answer' => [
                        'selected_options' => $a?->selected_options ?? [],
                        'text' => $a?->text ?? '',
                        'marks_awarded' => $a?->marks_awarded,
                        'marked_by' => $a?->marked_by,
                        'marker' => $a?->marked_by === 'recruiter' ? ($a->marker?->name ?? 'A former team member') : null,
                        'marked_at' => $a?->marked_at?->toIso8601String(),
                    ],
                ];
            }, $this->questions(), array_keys($this->questions()))),
        ];
    }
}
