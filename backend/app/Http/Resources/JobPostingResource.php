<?php

namespace App\Http\Resources;

use App\Enums\RequirementType;
use App\Models\JobRequirement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\JobPosting */
class JobPostingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $skills = fn (RequirementType $type) => $this->requirements
            ->where('requirement_type', $type)
            ->values()
            ->map(fn (JobRequirement $r) => [
                'name' => $r->raw_text,
                'skill_id' => $r->skill_id,
                'recognized' => $r->skill_id !== null,
            ]);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status->value,
            'is_personal' => $this->isPersonalTarget(),
            'location_type' => $this->location_type?->value,
            'location' => $this->location,
            'experience_min_years' => $this->experience_min_years,
            'organization' => $this->whenLoaded('organization', fn () => $this->organization
                ? ['id' => $this->organization->id, 'name' => $this->organization->name]
                : null),
            'required_skills' => $skills(RequirementType::Required),
            'preferred_skills' => $skills(RequirementType::Preferred),
            // Recruiter lists only.
            'applications_count' => $this->whenCounted('applications'),
            'new_applications_count' => $this->whenCounted('new_applications'),
            // Candidate job page only: their own application to this job, if any.
            'my_application' => $this->whenLoaded('myApplication', fn () => [
                'id' => $this->myApplication->id,
                'stage' => $this->myApplication->stage->value,
                'applied_at' => $this->myApplication->applied_at?->toIso8601String(),
            ]),
            'published_at' => $this->published_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Lets the UI show only the buttons this user may use.
            'can' => [
                'update' => $user?->can('update', $this->resource) ?? false,
                'delete' => $user?->can('delete', $this->resource) ?? false,
            ],
        ];
    }
}
