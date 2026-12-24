<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\CandidateSkill */
class CandidateSkillResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category,
            'source' => $this->source->value,
            'strength' => $this->strength,
            'mentions' => $this->mentions,
            'evidence' => $this->evidence ?? [],
            'recognized' => $this->skill_id !== null,
            'hidden' => $this->hidden_at !== null,
        ];
    }
}
