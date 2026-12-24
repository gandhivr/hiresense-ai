<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How one job skill was (or wasn't) found in the resume, with the quotes that show it. */
class AnalysisFinding extends Model
{
    protected $fillable = [
        'skill_id', 'skill_name', 'requirement_type', 'status', 'recognized', 'via',
        'alternatives', 'evidence', 'note', 'position',
    ];

    protected function casts(): array
    {
        return [
            'recognized' => 'boolean',
            'alternatives' => 'array',
            'evidence' => 'array',
            'position' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class, 'analysis_run_id');
    }
}
