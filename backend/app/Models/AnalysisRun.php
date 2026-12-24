<?php

namespace App\Models;

use App\Enums\AnalysisStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One match analysis of a resume against a job. The score is an estimate to help a person
 * decide, never a pass or fail. All fields are written by code, so nothing is mass assignable.
 */
class AnalysisRun extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status' => AnalysisStatus::class,
            'score' => 'integer',
            'breakdown' => 'array',
            'notes' => 'array',
            'relevance_pairs' => 'array',
            'input' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resume(): BelongsTo
    {
        return $this->belongsTo(Resume::class);
    }

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    /** Set when this is the analysis sent with an application (frozen input, shared with the recruiter). */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(AnalysisFinding::class)->orderBy('position');
    }

    /**
     * How many of the job's skills the resume shows, per requirement type. An either/or
     * requirement counts once, at its best member, as in the score. Null until completed.
     *
     * @return array<string, array{total: int, evidenced: int, listed: int, not_found: int}>|null
     */
    public function coverage(): ?array
    {
        if ($this->status !== AnalysisStatus::Completed) {
            return null;
        }
        $rank = ['missing' => 0, 'unclear' => 1, 'weak' => 2, 'matched' => 3];
        $coverage = [];

        foreach (['required', 'preferred'] as $type) {
            $findings = $this->findings->where('requirement_type', $type)
                ->keyBy(fn (AnalysisFinding $f) => mb_strtolower($f->skill_name));
            $counted = [];
            $best = [];
            foreach ($findings as $key => $finding) {
                if (isset($counted[$key])) {
                    continue;
                }
                $status = 'missing';
                foreach ([$finding->skill_name, ...($finding->alternatives ?? [])] as $name) {
                    $member = $findings->get(mb_strtolower($name));
                    $counted[mb_strtolower($name)] = true;
                    if ($member && ($rank[$member->status] ?? 0) > $rank[$status]) {
                        $status = $member->status;
                    }
                }
                $best[] = $status;
            }
            $counts = array_count_values($best);
            $coverage[$type] = [
                'total' => count($best),
                'evidenced' => $counts['matched'] ?? 0,
                'listed' => $counts['weak'] ?? 0,
                'not_found' => ($counts['missing'] ?? 0) + ($counts['unclear'] ?? 0),
            ];
        }

        return $coverage;
    }
}
