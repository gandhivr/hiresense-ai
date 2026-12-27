<?php

namespace App\Http\Resources;

use App\Models\PreparedQuestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A question prepared for one applicant, with its marking guide, for the hiring team only.
 *
 * @mixin PreparedQuestion
 */
class PreparedQuestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'topic' => $this->topic,
            'body' => $this->body,
            'marks' => $this->marks,
            'key_points' => $this->key_points ?? [],
            'code_language' => $this->code_language,
            // For a question an AI drafted: the resume line, skill or duty it started from.
            'about' => $this->about,
            'ai_drafted' => $this->ai_drafted,
        ];
    }
}
