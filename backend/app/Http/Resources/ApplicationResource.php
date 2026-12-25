<?php

namespace App\Http\Resources;

use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\AssessmentAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An application as the candidate sees it: the job, where it stands, its timeline, and the
 * same resume copy and estimate the hiring team sees. Never the team's notes or names.
 *
 * @mixin Application
 */
class ApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'stage' => $this->stage->value,
            'can_withdraw' => $this->stage->canWithdraw(),
            'applied_at' => $this->applied_at?->toIso8601String(),
            'stage_changed_at' => $this->stage_changed_at?->toIso8601String(),
            'job' => $this->whenLoaded('jobPosting', fn () => [
                'id' => $this->jobPosting->id,
                'title' => $this->jobPosting->title,
                'status' => $this->jobPosting->status->value,
                'organization' => $this->jobPosting->relationLoaded('organization') ? $this->jobPosting->organization?->name : null,
            ]),
            'resume' => self::resume($this->resource),
            'analysis' => $this->whenLoaded('analysis', fn () => $this->analysis ? new AnalysisRunResource($this->analysis) : null),
            'timeline' => $this->whenLoaded('events', fn () => $this->events->map(fn (ApplicationEvent $e) => [
                'from' => $e->from_stage?->value,
                'to' => $e->to_stage->value,
                'at' => $e->created_at?->toIso8601String(),
            ])),
            // Invitations from the hiring team: never marks, which are the team's.
            'assessments' => $this->whenLoaded('attempts', fn () => $this->attempts->map(fn (AssessmentAttempt $a) => [
                'id' => $a->id,
                'status' => $a->displayStatus(),
                'title' => $a->round_title,
                'type_label' => $a->round_type->label(),
                'minutes' => $a->minutesAllowed(),
                'available_until' => $a->available_until?->toIso8601String(),
                'submitted_at' => $a->submitted_at?->toIso8601String(),
            ])->values()),
        ];
    }

    /** @return array{filename: string, file_size: int, file_url: string} */
    public static function resume(Application $application): array
    {
        return [
            'filename' => $application->resume_filename,
            'file_size' => $application->resume_file_size,
            // Authorised, session-protected route; there is no public URL for resume files.
            'file_url' => "/api/v1/applications/{$application->id}/resume",
        ];
    }
}
