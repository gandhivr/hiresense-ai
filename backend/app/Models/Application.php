<?php

namespace App\Models;

use App\Enums\AiGenerationKind;
use App\Enums\ApplicationStage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A candidate's application to a published job. It keeps its own copy of the resume file and
 * its own analysis, both frozen when the candidate applied. Every field is written by code.
 */
class Application extends Model
{
    protected $guarded = ['*'];

    /** The storage path is internal; clients use the authorised /resume route instead. */
    protected $hidden = ['resume_storage_key'];

    protected function casts(): array
    {
        return [
            'stage' => ApplicationStage::class,
            'resume_file_size' => 'integer',
            'applied_at' => 'datetime',
            'stage_changed_at' => 'datetime',
        ];
    }

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function analysis(): HasOne
    {
        return $this->hasOne(AnalysisRun::class);
    }

    /** The latest AI-written summary for the hiring team (Phase 6). */
    public function aiSummary(): HasOne
    {
        return $this->hasOne(AiGeneration::class)->ofMany(
            ['id' => 'max'],
            fn ($q) => $q->where('kind', AiGenerationKind::RecruiterSummary->value),
        );
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ApplicationNote::class)->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ApplicationEvent::class)->orderBy('id');
    }

    /** Assessment invitations and attempts (Phase 10): one per round, plus any retests, oldest first. */
    public function attempts(): HasMany
    {
        return $this->hasMany(AssessmentAttempt::class)->orderBy('id');
    }

    /** The questions the hiring team prepared for this applicant's interview rounds, in order. */
    public function preparedQuestions(): HasMany
    {
        return $this->hasMany(PreparedQuestion::class)->orderBy('position')->orderBy('id');
    }

    /** Records a stage change (or the first stage, when $from is null) in the timeline. */
    public function recordStage(?ApplicationStage $from, ApplicationStage $to, ?User $actor): void
    {
        $event = new ApplicationEvent;
        $event->forceFill([
            'application_id' => $this->id,
            'actor_id' => $actor?->id,
            'from_stage' => $from?->value,
            'to_stage' => $to->value,
            'created_at' => now(),
        ])->save();
    }
}
