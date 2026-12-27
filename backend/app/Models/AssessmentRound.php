<?php

namespace App\Models;

use App\Enums\RoundType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One round of a job's assessment: a timed set of questions drawn from the question bank.
 * Editing a round affects only invitations sent afterwards; existing ones keep what they were sent.
 */
class AssessmentRound extends Model
{
    /** job_posting_id and position are set in code. */
    protected $fillable = ['type', 'title', 'instructions', 'duration_minutes', 'question_count', 'shuffle', 'pass_mark', 'monitored', 'camera'];

    protected function casts(): array
    {
        return [
            'type' => RoundType::class,
            'duration_minutes' => 'integer',
            'question_count' => 'integer',
            'shuffle' => 'boolean',
            'pass_mark' => 'integer',
            'monitored' => 'boolean',
            'camera' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    /** The questions this round draws from, in the order the team set. */
    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(AssessmentQuestion::class, 'assessment_round_questions')
            ->withPivot('position')
            ->orderByPivot('position');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(AssessmentAttempt::class);
    }

    /** How many questions each candidate gets: the set number, or the whole pool if it is smaller or unset. */
    public function drawCount(int $poolSize): int
    {
        return $this->question_count ? min($this->question_count, $poolSize) : $poolSize;
    }
}
