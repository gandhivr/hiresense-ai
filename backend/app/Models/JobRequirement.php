<?php

namespace App\Models;

use App\Enums\RequirementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobRequirement extends Model
{
    protected $fillable = ['skill_id', 'raw_text', 'requirement_type'];

    protected function casts(): array
    {
        return ['requirement_type' => RequirementType::class];
    }

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }
}
