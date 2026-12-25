<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A candidate's answer to one question of an attempt, by its place in the attempt's paper.
 * Choice answers are marked by code when the attempt is submitted; written and code answers by
 * a person on the hiring team. Every field is written by code.
 */
class AssessmentAnswer extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'selected_options' => 'array',
            'marks_awarded' => 'float',
            'marked_at' => 'datetime',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AssessmentAttempt::class, 'assessment_attempt_id');
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marker_id');
    }
}
