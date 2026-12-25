<?php

namespace App\Models;

use App\Enums\JobStatus;
use App\Enums\LocationType;
use App\Enums\RequirementType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobPosting extends Model
{
    use HasFactory;

    /** status, organization_id and created_by are set explicitly in code, never mass assigned. */
    protected $fillable = ['title', 'description', 'location_type', 'location', 'experience_min_years'];

    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'location_type' => LocationType::class,
            'experience_min_years' => 'integer',
            'published_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(JobRequirement::class)->orderBy('id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /** Assessment rounds (Phase 10), in order. */
    public function rounds(): HasMany
    {
        return $this->hasMany(AssessmentRound::class)->orderBy('position')->orderBy('id');
    }

    public function isPersonalTarget(): bool
    {
        return $this->status === JobStatus::Private;
    }

    /** @return list<string> */
    public function skillNames(RequirementType $type): array
    {
        return $this->requirements
            ->where('requirement_type', $type)
            ->pluck('raw_text')
            ->values()
            ->all();
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', JobStatus::Published);
    }
}
