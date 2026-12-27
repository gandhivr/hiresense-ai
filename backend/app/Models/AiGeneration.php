<?php

namespace App\Models;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Text a language model wrote: an interview practice set, resume line suggestions, a recruiter
 * summary, or suggested marks and notes for an assessment,
 * or drafted questions. Set only by the app (guarded), never from request input.
 */
class AiGeneration extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'kind' => AiGenerationKind::class,
            'status' => AnalysisStatus::class,
            'content' => 'array',
            'dismissed' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function analysisRun(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class);
    }

    public function resume(): BelongsTo
    {
        return $this->belongsTo(Resume::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function assessmentAttempt(): BelongsTo
    {
        return $this->belongsTo(AssessmentAttempt::class);
    }

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    /** Rounds drafted for a job that nobody has approved yet. */
    public function scopeOpenRoundDrafts(Builder $query, int $jobPostingId): Builder
    {
        return $query->where('kind', AiGenerationKind::RoundDraft)
            ->where('job_posting_id', $jobPostingId)
            ->whereNull('content->approved_round_id');
    }

    /**
     * Which model and prompt wrote it, from the AI service's answer.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, string|null>
     */
    public static function writer(array $meta): array
    {
        return [
            'provider' => Str::limit((string) ($meta['provider'] ?? ''), 20, '') ?: null,
            'model' => Str::limit((string) ($meta['model'] ?? ''), 80, '') ?: null,
            'prompt_version' => Str::limit((string) ($meta['prompt_version'] ?? ''), 20, '') ?: null,
        ];
    }

    public function questions(): HasMany
    {
        return $this->hasMany(InterviewQuestion::class)->orderBy('position');
    }
}
