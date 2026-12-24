<?php

namespace App\Models;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Text a language model wrote: an interview practice set, resume line suggestions, or a
 * recruiter summary. Set only by the app (guarded), never from request input.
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

    public function questions(): HasMany
    {
        return $this->hasMany(InterviewQuestion::class)->orderBy('position');
    }
}
