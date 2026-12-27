<?php

namespace App\Actions\Assessments;

use App\Enums\AnalysisStatus;
use App\Models\AiGeneration;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiRequestRejected;
use App\Services\Ai\DraftedQuestions;
use App\Services\Ai\LlmPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes a drafted round part by part, one queue job each (RunAiGeneration): a slow local model
 * never runs into the timeout, a retry repeats one part only, and the page shows questions as they
 * arrive. A part the model can't write is left out and the rest go on.
 */
final class WriteRoundDraft
{
    public const NOTHING_MESSAGE = 'None of the drafted questions passed the checks. Try again, or choose questions from your question bank.';

    public const STOPPED_MESSAGE = 'The AI model stopped responding, so some questions are missing.';

    private const JOB_INTERVIEW = '/internal/v1/llm/draft-job-interview';

    public function __construct(private AiClient $ai) {}

    /** Writes the next part. True while there is more to write. */
    public function next(AiGeneration $generation): bool
    {
        $done = $generation->content['done'];
        $step = $generation->content['steps'][$done] ?? null;
        if ($step === null) {
            $this->finish($generation);

            return false;
        }

        $generation->forceFill(['status' => AnalysisStatus::Running, 'started_at' => $generation->started_at ?? now()])->save();
        $interview = $step['type'] === 'interview';
        try {
            $result = $this->ai->llm(
                $generation->kind, LlmPayload::roundStep($generation, $step), $generation->correlation_id, $interview ? self::JOB_INTERVIEW : null,
            );
        } catch (AiRequestRejected $e) {
            if ($e->errorCode === 'llm_disabled') {
                $this->finish($generation, $e->getMessage());

                return false;
            }
            $result = [];
        }

        $current = $this->add($generation, $done, $step, $result);
        if ($current === null) {
            return false; // thrown away meanwhile
        }
        if ($done + 1 < count($current->content['steps'])) {
            return true;
        }
        $this->finish($current);

        return false;
    }

    /** Ends the draft with what there is, so a model that stops halfway doesn't cost what it wrote before. */
    public function finish(AiGeneration $generation, ?string $note = null): void
    {
        $written = ($generation->content['questions'] ?? []) !== [];
        $note = $note === null ? null : Str::limit($note, 250);
        $generation->forceFill([
            'status' => $written ? AnalysisStatus::Completed : AnalysisStatus::Failed,
            'error_message' => $written ? $note : ($note ?? self::NOTHING_MESSAGE),
            'completed_at' => now(),
        ])->save();
    }

    /**
     * Adds the questions to the draft as it is now: someone may have put one aside meanwhile.
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $result
     */
    private function add(AiGeneration $generation, int $done, array $step, array $result): ?AiGeneration
    {
        $meta = is_array($result['meta'] ?? null) ? $result['meta'] : [];
        $written = DraftedQuestions::parse($result['questions'] ?? [], $step['type'] === 'interview', (int) ($meta['dropped'] ?? 0));

        return DB::transaction(function () use ($generation, $done, $step, $meta, $written) {
            $current = AiGeneration::whereKey($generation->id)->lockForUpdate()->first();
            if ($current === null || $current->content['done'] !== $done) {
                return null;
            }
            $content = $current->content;
            $content['questions'] = [...$content['questions'], ...array_slice($written['questions'], 0, $step['count'])];
            $content['dropped'] += $written['dropped'];
            $content['done'] = $done + 1;
            $current->forceFill(['content' => $content] + ($meta === [] ? [] : AiGeneration::writer($meta)))->save();

            return $current;
        });
    }
}
