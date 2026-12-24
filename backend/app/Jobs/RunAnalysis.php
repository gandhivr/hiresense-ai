<?php

namespace App\Jobs;

use App\Enums\AnalysisStatus;
use App\Enums\ParseStatus;
use App\Models\AnalysisRun;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Models\Skill;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiRequestRejected;
use App\Services\Ai\MatchPayload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Asks the AI service how well a resume matches a job, and stores the explained result. */
class RunAnalysis implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public const UNAVAILABLE_MESSAGE = 'The analysis service isn’t responding right now, so no score was calculated. Try again in a few minutes.';

    private const SIGNALS = ['required_skills', 'preferred_skills', 'relevant_experience', 'education'];

    private const STATUSES = ['matched', 'weak', 'missing', 'unclear'];

    public function __construct(public int $runId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 20];
    }

    public function handle(AiClient $ai): void
    {
        $run = AnalysisRun::find($this->runId);
        if (! $run || $run->status->isFinished()) {
            return;
        }

        // An application's analysis compares what was sent when the candidate applied, frozen in
        // `input`; later edits to the resume or the job don't change it.
        $payload = $run->input ?? $this->livePayload($run);
        if ($payload === null) {
            return;
        }

        $run->forceFill([
            'status' => AnalysisStatus::Running,
            'started_at' => $run->started_at ?? now(),
        ])->save();

        try {
            $result = $ai->match($payload, $run->correlation_id);
        } catch (AiRequestRejected $e) {
            $this->markFailed($run, $e->getMessage());

            return;
        }

        $this->store($run, $result);
    }

    /**
     * The request for a candidate's own analysis, built from the resume and job as they are now.
     * Null when there is nothing to send (the run is then finished or was deleted).
     *
     * @return array<string, mixed>|null
     */
    private function livePayload(AnalysisRun $run): ?array
    {
        $resume = Resume::with(['sections', 'skills'])->find($run->resume_id);
        $job = JobPosting::with('requirements')->find($run->job_posting_id);
        if (! $resume || ! $job) {
            return null; // deleted meanwhile; the run was deleted with it
        }
        if ($resume->parse_status !== ParseStatus::Parsed) {
            $this->markFailed($run, 'This resume hasn’t been read yet. Wait until it shows “Ready”, then try again.');

            return null;
        }
        $run->forceFill(['parser_version' => $resume->parser_version])->save();

        return MatchPayload::build($resume, $job);
    }

    public function failed(?Throwable $e): void
    {
        $run = AnalysisRun::find($this->runId);
        if ($run && ! $run->status->isFinished()) {
            $this->markFailed($run, self::UNAVAILABLE_MESSAGE);
        }
    }

    private function markFailed(AnalysisRun $run, string $message): void
    {
        $run->forceFill([
            'status' => AnalysisStatus::Failed,
            'error_message' => Str::limit($message, 250),
            'completed_at' => now(),
        ])->save();
    }

    /** @param array<string, mixed> $result MatchResponse */
    private function store(AnalysisRun $run, array $result): void
    {
        $findings = array_values(array_slice(array_filter((array) ($result['findings'] ?? []), 'is_array'), 0, 120));
        $skillIds = Skill::whereIn('canonical_name', array_filter(array_column($findings, 'skill'), 'is_string'))
            ->pluck('id', 'canonical_name')
            ->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id]);

        $score = $result['score'] ?? null;

        DB::transaction(function () use ($run, $result, $findings, $skillIds, $score) {
            $run->findings()->delete(); // a retried attempt starts clean

            foreach ($findings as $i => $f) {
                $name = Str::limit(trim((string) ($f['skill'] ?? '')), 100, '');
                if ($name === '') {
                    continue;
                }
                $run->findings()->create([
                    'skill_id' => $skillIds[mb_strtolower($name)] ?? null,
                    'skill_name' => $name,
                    'requirement_type' => ($f['requirement'] ?? null) === 'preferred' ? 'preferred' : 'required',
                    'status' => in_array($f['status'] ?? null, self::STATUSES, true) ? $f['status'] : 'unclear',
                    'recognized' => (bool) ($f['recognized'] ?? true),
                    'via' => isset($f['via']) ? Str::limit((string) $f['via'], 100, '') : null,
                    'alternatives' => array_values(array_filter((array) ($f['alternatives'] ?? []), 'is_string')),
                    'evidence' => ParseResume::evidence($f['evidence'] ?? []),
                    'note' => Str::limit((string) ($f['note'] ?? ''), 500, '') ?: null,
                    'position' => $i,
                ]);
            }

            $run->forceFill([
                'status' => AnalysisStatus::Completed,
                'score' => is_int($score) ? max(0, min(100, $score)) : null,
                'breakdown' => self::breakdown($result['breakdown'] ?? []),
                'notes' => array_values(array_map(fn ($n) => Str::limit($n, 500, ''), array_filter((array) ($result['notes'] ?? []), 'is_string'))),
                'relevance_pairs' => self::pairs($result['relevance_pairs'] ?? []),
                'score_version' => Str::limit((string) ($result['score_version'] ?? ''), 20, '') ?: null,
                'taxonomy_version' => Str::limit((string) ($result['taxonomy_version'] ?? ''), 20, '') ?: null,
                'error_message' => null,
                'completed_at' => now(),
            ])->save();
        });
    }

    /** @return list<array<string, mixed>> */
    private static function breakdown(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($b) => is_array($b) && in_array($b['signal'] ?? null, self::SIGNALS, true))
            ->map(fn ($b) => [
                'signal' => $b['signal'],
                'label' => Str::limit((string) ($b['label'] ?? ''), 80, ''),
                'weight' => (float) ($b['weight'] ?? 0),
                'applied_weight' => (float) ($b['applied_weight'] ?? 0),
                'included' => (bool) ($b['included'] ?? false),
                'value' => is_numeric($b['value'] ?? null) ? (float) $b['value'] : null,
                'points' => (float) ($b['points'] ?? 0),
                'max_points' => (float) ($b['max_points'] ?? 0),
                'detail' => Str::limit((string) ($b['detail'] ?? ''), 300, ''),
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private static function pairs(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($p) => is_array($p) && is_string($p['responsibility'] ?? null) && is_string($p['resume_line'] ?? null))
            ->take(5)
            ->map(fn ($p) => [
                'responsibility' => Str::limit($p['responsibility'], 500, ''),
                'resume_line' => Str::limit($p['resume_line'], 500, ''),
                'section' => Str::limit((string) ($p['section'] ?? ''), 30, ''),
                'similarity' => round((float) ($p['similarity'] ?? 0), 3),
            ])
            ->values()
            ->all();
    }
}
