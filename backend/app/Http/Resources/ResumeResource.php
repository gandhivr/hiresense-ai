<?php

namespace App\Http\Resources;

use App\Models\ResumeSection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Resume */
class ResumeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'original_filename' => $this->original_filename,
            'file_size' => $this->file_size,
            'page_count' => $this->page_count,
            'parse_status' => $this->parse_status->value,
            'parse_error' => $this->parse_error,
            'parsed_at' => $this->parsed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Authorised, session-protected route; there is no public URL for resume files.
            'file_url' => "/api/v1/resumes/{$this->id}/file",
            'skills_count' => $this->whenCounted('skills'),
            'parser_version' => $this->parser_version,
            'taxonomy_version' => $this->taxonomy_version,
            'education_level' => $this->education_level,
            'certifications' => $this->certifications ?? [],
            'warnings' => $this->parse_warnings ?? [],
            'skills' => CandidateSkillResource::collection($this->whenLoaded('skills')),
            'sections' => $this->whenLoaded('sections', fn () => $this->sections->map(fn (ResumeSection $s) => [
                'type' => $s->section_type,
                'heading' => $s->heading,
                'page' => $s->page_reference,
                'text' => $s->extracted_text,
            ])),
        ];
    }
}
