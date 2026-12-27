<?php

namespace App\Models;

use App\Enums\AiGenerationKind;
use App\Enums\AttemptStatus;
use App\Enums\RoundType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An applicant's invitation to a round, and then their attempt at it. If the team allows a
 * retest, that is another attempt with the next try_number; earlier ones stay. The round's title,
 * type and time are copied when the invitation is sent; the questions, with the answer key,
 * when the candidate starts. In an interview round, the questions prepared for this applicant are
 * copied when the invitation is sent, and the candidate gets one question at a time, in order.
 * Every field is written by code.
 */
class AssessmentAttempt extends Model
{
    /** Answers saved this many seconds after the deadline still count: the request was on its way. */
    public const GRACE_SECONDS = 15;

    protected $guarded = ['*'];

    /** The answer key is in the paper; clients get it only through the resources. */
    protected $hidden = ['paper', 'prepared'];

    protected function casts(): array
    {
        return [
            'status' => AttemptStatus::class,
            'round_type' => RoundType::class,
            'try_number' => 'integer',
            'duration_minutes' => 'integer',
            'extra_minutes' => 'integer',
            'monitored' => 'boolean',
            'camera' => 'boolean',
            'paper' => 'array',
            'prepared' => 'array',
            'current_position' => 'integer',
            'available_until' => 'datetime',
            'started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'submitted_at' => 'datetime',
            'marks_awarded' => 'float',
            'marks_available' => 'integer',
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

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(AssessmentAnswer::class)->orderBy('position');
    }

    /** What the page noticed during a monitored attempt, in order. */
    public function events(): HasMany
    {
        return $this->hasMany(AssessmentEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** The latest AI-suggested marks, for the hiring team. They change nothing by themselves. */
    public function markSuggestions(): HasOne
    {
        return $this->latestWriting(AiGenerationKind::AnswerMarks);
    }

    /** The latest AI-written notes on how the test went, for the hiring team. */
    public function aiSummary(): HasOne
    {
        return $this->latestWriting(AiGenerationKind::AssessmentSummary);
    }

    private function latestWriting(AiGenerationKind $kind): HasOne
    {
        return $this->hasOne(AiGeneration::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('kind', $kind->value));
    }

    /** invited, expired, in_progress or submitted. */
    public function displayStatus(): string
    {
        return $this->isExpired() ? 'expired' : $this->status->value;
    }

    /** An invitation that wasn't started in time. */
    public function isExpired(): bool
    {
        return $this->status === AttemptStatus::Invited && $this->available_until !== null && $this->available_until->isPast();
    }

    public function minutesAllowed(): int
    {
        return $this->duration_minutes + $this->extra_minutes;
    }

    /** Started, and its time (plus the grace for requests on their way) has run out. */
    public function isPastDeadline(): bool
    {
        return $this->status === AttemptStatus::InProgress
            && $this->deadline_at !== null
            && now()->greaterThan($this->deadline_at->copy()->addSeconds(self::GRACE_SECONDS));
    }

    /** @return list<array<string, mixed>> */
    public function questions(): array
    {
        return $this->paper ?? [];
    }

    /** One question at a time, with no way back: current_position is the one they are on. */
    public function isOneAtATime(): bool
    {
        return $this->current_position !== null;
    }

    /** Submitted answers still waiting for a person to mark them. */
    public function unmarkedCount(): int
    {
        if ($this->status !== AttemptStatus::Submitted) {
            return 0;
        }

        return $this->relationLoaded('answers')
            ? $this->answers->whereNull('marks_awarded')->count()
            : $this->answers()->whereNull('marks_awarded')->count();
    }
}
