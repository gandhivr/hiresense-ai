<?php

namespace App\Http\Resources;

use App\Models\AssessmentRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A round as its hiring team sets it up: settings, the questions it draws from, and how many
 * each candidate gets.
 *
 * @mixin AssessmentRound
 */
class AssessmentRoundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $pool = $this->relationLoaded('questions') ? $this->questions : null;

        return [
            'id' => $this->id,
            'position' => $this->position,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'title' => $this->title,
            'instructions' => $this->instructions,
            'duration_minutes' => $this->duration_minutes,
            'question_count' => $this->question_count,
            'shuffle' => $this->shuffle,
            'pass_mark' => $this->pass_mark,
            'monitored' => (bool) $this->monitored,
            'camera' => (bool) $this->camera,
            'question_ids' => $pool?->pluck('id')->values(),
            // How many questions the pool has, their marks together, and how many each candidate gets.
            'pool' => $pool ? [
                'questions' => $pool->count(),
                'marks' => (int) $pool->sum('marks'),
                'draw' => $this->drawCount($pool->count()),
            ] : null,
            'attempts_count' => $this->whenCounted('attempts'),
        ];
    }
}
