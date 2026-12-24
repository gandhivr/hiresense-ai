<?php

namespace App\Http\Resources;

use App\Models\AnalysisFinding;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\AnalysisRun */
class AnalysisRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'score' => $this->score,
            'score_label' => 'estimated match',
            'error_message' => $this->error_message,
            'resume' => [
                'id' => $this->resume_id,
                'filename' => $this->resume_filename,
            ],
            'job' => [
                'id' => $this->job_posting_id,
                'title' => $this->job_title,
                'is_personal' => $this->whenLoaded('jobPosting', fn () => $this->jobPosting->isPersonalTarget()),
            ],
            'breakdown' => $this->breakdown ?? [],
            'notes' => $this->notes ?? [],
            'relevance_pairs' => $this->relevance_pairs ?? [],
            'versions' => [
                'score' => $this->score_version,
                'taxonomy' => $this->taxonomy_version,
                'parser' => $this->parser_version,
            ],
            'findings' => $this->whenLoaded('findings', fn () => $this->findings->map(fn (AnalysisFinding $f) => [
                'skill' => $f->skill_name,
                'requirement' => $f->requirement_type,
                'status' => $f->status,
                'recognized' => $f->recognized,
                'via' => $f->via,
                'alternatives' => $f->alternatives ?? [],
                'evidence' => $f->evidence ?? [],
                'note' => $f->note,
            ])),
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
