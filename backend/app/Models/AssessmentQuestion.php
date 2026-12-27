<?php

namespace App\Models;

use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A question in an organization's question bank. Choice questions carry their options and the
 * correct ones; written and code questions carry key points, the marking guide a good answer
 * covers. The bank can change freely: attempts keep their own copy of the questions they served.
 */
class AssessmentQuestion extends Model
{
    /** organization_id, created_by, ai_drafted and source are set in code. */
    protected $fillable = ['type', 'topic', 'body', 'options', 'correct_options', 'key_points', 'code_language', 'marks'];

    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'options' => 'array',
            'correct_options' => 'array',
            'key_points' => 'array',
            'marks' => 'integer',
            'ai_drafted' => 'boolean',
            'source' => 'array',
        ];
    }

    /**
     * Puts a question in an organization's bank.
     *
     * @param  array<string, mixed>  $attributes  from QuestionRequest
     * @param  array<string, string|null>|null  $source  documentation that backs the answer, if it was looked up
     */
    public static function addTo(int $organizationId, array $attributes, ?int $userId, bool $aiDrafted = false, ?array $source = null): self
    {
        $question = new self($attributes);
        $question->forceFill(['organization_id' => $organizationId, 'created_by' => $userId, 'ai_drafted' => $aiDrafted, 'source' => $source])->save();

        return $question;
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function rounds(): BelongsToMany
    {
        return $this->belongsToMany(AssessmentRound::class, 'assessment_round_questions');
    }

    /**
     * The question as an attempt keeps it: everything needed to show it and to mark it later.
     *
     * @return array<string, mixed>
     */
    public function toPaperItem(bool $shuffleOptions): array
    {
        $options = $this->options ?? [];
        if ($shuffleOptions && $this->type->isChoice()) {
            shuffle($options);
        }

        return [
            'question_id' => $this->id,
            'type' => $this->type->value,
            'topic' => $this->topic,
            'body' => $this->body,
            'marks' => $this->marks,
            'options' => $this->type->isChoice() ? array_values($options) : null,
            'correct_options' => $this->type->isChoice() ? array_values($this->correct_options ?? []) : null,
            'key_points' => $this->type->isChoice() ? null : array_values($this->key_points ?? []),
            'code_language' => $this->type === QuestionType::Code ? $this->code_language : null,
        ];
    }
}
