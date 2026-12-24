<?php

namespace App\Http\Resources;

use App\Enums\ApplicationStage;
use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\ApplicationNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An application as the hiring team sees it. In lists, the estimate is summarised as skill
 * coverage, without the score, so the list can't be read as a ranking; the detail view adds
 * the full explained estimate, notes and who changed what.
 *
 * @mixin Application
 */
class ApplicantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $userId = $request->user()?->id;
        $analysis = $this->relationLoaded('analysis') ? $this->analysis : null;

        return [
            'id' => $this->id,
            'stage' => $this->stage->value,
            'can_change_stage' => $this->stage !== ApplicationStage::Withdrawn,
            'applied_at' => $this->applied_at?->toIso8601String(),
            'stage_changed_at' => $this->stage_changed_at?->toIso8601String(),
            'candidate' => $this->whenLoaded('candidate', fn () => [
                'id' => $this->candidate->id,
                'name' => $this->candidate->name,
                'email' => $this->candidate->email,
            ]),
            'job' => $this->whenLoaded('jobPosting', fn () => [
                'id' => $this->jobPosting->id,
                'title' => $this->jobPosting->title,
                'status' => $this->jobPosting->status->value,
            ]),
            'resume' => ApplicationResource::resume($this->resource),
            'summary' => $this->whenLoaded('analysis', fn () => [
                'status' => $this->analysis->status->value,
                'coverage' => $this->analysis->relationLoaded('findings') ? $this->analysis->coverage() : null,
            ]),
            // The full estimate only in the detail view (the one that loads notes).
            'analysis' => $this->when(
                $this->relationLoaded('notes'),
                fn () => $analysis ? new AnalysisRunResource($analysis) : null,
            ),
            // The latest AI-written summary (Phase 6), for the hiring team only: this resource is never shown to candidates.
            'ai_summary' => $this->whenLoaded('aiSummary', fn () => $this->aiSummary ? new AiGenerationResource($this->aiSummary) : null),
            'notes' => $this->whenLoaded('notes', fn () =>$this->notes->map(fn (ApplicationNote $n) => [
                'id' => $n->id,
                'body' => $n->body,
                'author' => $n->author ? ['id' => $n->author->id, 'name' => $n->author->name] : null,
                'is_mine' => $n->author_id === $userId,
                'created_at' => $n->created_at?->toIso8601String(),
            ])),
            'timeline' => $this->whenLoaded('events', fn () => $this->events->map(fn (ApplicationEvent $e) => [
                'from' => $e->from_stage?->value,
                'to' => $e->to_stage->value,
                'by' => $e->actor_id === $this->user_id ? 'candidate' : ($e->actor?->name ?? 'A former team member'),
                'at' => $e->created_at?->toIso8601String(),
            ])),
        ];
    }
}
