<?php

namespace App\Models;

use App\Enums\SkillSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A skill in one resume: found by the AI service, or added by the candidate. */
class CandidateSkill extends Model
{
    protected $fillable = ['skill_id', 'name', 'category', 'source', 'strength', 'mentions', 'evidence'];

    protected function casts(): array
    {
        return [
            'source' => SkillSource::class,
            'mentions' => 'integer',
            'evidence' => 'array',
            'hidden_at' => 'datetime',
        ];
    }

    public function resume(): BelongsTo
    {
        return $this->belongsTo(Resume::class);
    }

    /** Skills used for matching: everything the candidate hasn't marked "not right". */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at');
    }
}
