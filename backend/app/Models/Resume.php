<?php

namespace App\Models;

use App\Enums\ParseStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Resume extends Model
{
    /** user_id, storage_key and parse fields are set explicitly in code. */
    protected $fillable = ['original_filename', 'mime_type', 'file_size'];

    /** The storage path is internal; clients use the authorised /file route instead. */
    protected $hidden = ['storage_key'];

    protected function casts(): array
    {
        return [
            'parse_status' => ParseStatus::class,
            'file_size' => 'integer',
            'page_count' => 'integer',
            'parsed_at' => 'datetime',
            'certifications' => 'array',
            'parse_warnings' => 'array',
        ];
    }

    public function skills(): HasMany
    {
        return $this->hasMany(CandidateSkill::class)->orderBy('id');
    }

    public function analysisRuns(): HasMany
    {
        return $this->hasMany(AnalysisRun::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ResumeSection::class)->orderBy('position');
    }
}
