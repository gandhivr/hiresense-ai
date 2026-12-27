<?php

namespace App\Models;

use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question the hiring team prepared for one applicant's interview round. The candidate never
 * sees this list: an invitation takes a copy, and that copy is what they are asked.
 */
class PreparedQuestion extends Model
{
    /** Enough for a long interview; more would not fit in one round's time. */
    public const MAX = 15;

    /** The applicant, the round, the order and where it came from are set in code. */
    protected $fillable = ['type', 'topic', 'body', 'key_points', 'code_language', 'marks'];

    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'key_points' => 'array',
            'about' => 'array',
            'marks' => 'integer',
            'position' => 'integer',
            'ai_drafted' => 'boolean',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(AssessmentRound::class, 'assessment_round_id');
    }

    /**
     * The question as an attempt keeps it (see AssessmentQuestion::toPaperItem). What it is about
     * goes with it, for the team only.
     *
     * @return array<string, mixed>
     */
    public function toPaperItem(): array
    {
        return [
            'question_id' => null,
            'type' => $this->type->value,
            'topic' => $this->topic,
            'body' => $this->body,
            'marks' => $this->marks,
            'options' => null,
            'correct_options' => null,
            'key_points' => array_values($this->key_points ?? []),
            'code_language' => $this->type === QuestionType::Code ? $this->code_language : null,
            'about' => $this->about,
            'ai_drafted' => $this->ai_drafted,
        ];
    }
}
