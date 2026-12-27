<?php

namespace App\Http\Resources;

use App\Models\AssessmentQuestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A question in the bank, with its answer key, for the team that owns it.
 *
 * @mixin AssessmentQuestion
 */
class AssessmentQuestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'topic' => $this->topic,
            'body' => $this->body,
            'marks' => $this->marks,
            'options' => $this->options,
            'correct_options' => $this->correct_options,
            'key_points' => $this->key_points,
            'code_language' => $this->code_language,
            'ai_drafted' => (bool) $this->ai_drafted,
            'source' => $this->source,
            'rounds_count' => $this->whenCounted('rounds'),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
