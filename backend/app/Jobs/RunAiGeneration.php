<?php

namespace App\Jobs;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Models\AiGeneration;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiRequestRejected;
use App\Services\Ai\LlmPayload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Asks the AI service's language model to write one piece of text, and stores it with its model and prompt version. */
class RunAiGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** A local model may need a minute to load before it answers. Keep below the queue's retry_after. */
    public int $timeout = 240;

    public const UNAVAILABLE_MESSAGE = 'The AI model isn’t available right now, so nothing was written. Try again in a few minutes.';

    public const GONE_MESSAGE = 'What this was based on has been deleted or changed, so nothing was written.';

    private const CATEGORIES = ['technical', 'behavioural', 'scenario'];

    private const FOCUS_TYPES = ['skill', 'responsibility', 'general'];

    private const GAP_STATUSES = ['missing', 'weak', 'unclear'];

    public function __construct(public int $generationId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [20, 60];
    }

    public function handle(AiClient $ai): void
    {
        $generation = AiGeneration::find($this->generationId);
        if (! $generation || $generation->status->isFinished()) {
            return;
        }

        $payload = LlmPayload::for($generation);
        if ($payload === null) {
            $this->markFailed($generation, self::GONE_MESSAGE);

            return;
        }

        $generation->forceFill(['status' => AnalysisStatus::Running, 'started_at' => $generation->started_at ?? now()])->save();

        try {
            $result = $ai->llm($generation->kind, $payload, $generation->correlation_id);
        } catch (AiRequestRejected $e) {
            // Switched off, declined, or no usable answer after the service's own retry: final.
            $this->markFailed($generation, $e->getMessage());

            return;
        }

        $this->store($generation, $result);
    }

    public function failed(?Throwable $e): void
    {
        $generation = AiGeneration::find($this->generationId);
        if ($generation && ! $generation->status->isFinished()) {
            $this->markFailed($generation, self::UNAVAILABLE_MESSAGE);
        }
    }

    private function markFailed(AiGeneration $generation, string $message): void
    {
        $generation->forceFill([
            'status' => AnalysisStatus::Failed,
            'error_message' => Str::limit($message, 250),
            'completed_at' => now(),
        ])->save();
    }

    /** @param array<string, mixed> $result */
    private function store(AiGeneration $generation, array $result): void
    {
        $meta = is_array($result['meta'] ?? null) ? $result['meta'] : [];

        DB::transaction(function () use ($generation, $result, $meta) {
            $content = null;
            match ($generation->kind) {
                AiGenerationKind::InterviewQuestions => $this->storeQuestions($generation, $result['questions'] ?? []),
                AiGenerationKind::ResumeSuggestions => $content = [
                    'suggestions' => self::suggestions($result['suggestions'] ?? []),
                    'dropped' => (int) ($meta['dropped'] ?? 0),
                ],
                AiGenerationKind::RecruiterSummary => $content = self::summary($result) + ['dropped' => (int) ($meta['dropped'] ?? 0)],
            };

            $generation->forceFill([
                'status' => AnalysisStatus::Completed,
                'content' => $content,
                'provider' => Str::limit((string) ($meta['provider'] ?? ''), 20, '') ?: null,
                'model' => Str::limit((string) ($meta['model'] ?? ''), 80, '') ?: null,
                'prompt_version' => Str::limit((string) ($meta['prompt_version'] ?? ''), 20, '') ?: null,
                'error_message' => null,
                'completed_at' => now(),
            ])->save();
        });
    }

    private function storeQuestions(AiGeneration $generation, mixed $questions): void
    {
        $generation->questions()->delete(); // a retried attempt starts clean
        $rows = collect(is_array($questions) ? $questions : [])
            ->filter(fn ($q) => is_array($q) && in_array($q['category'] ?? null, self::CATEGORIES, true) && is_string($q['question'] ?? null))
            ->take(12)
            ->values();
        foreach ($rows as $i => $q) {
            $generation->questions()->forceCreate([
                'position' => $i,
                'category' => $q['category'],
                'focus_type' => in_array($q['focus_type'] ?? null, self::FOCUS_TYPES, true) ? $q['focus_type'] : 'general',
                'focus' => is_string($q['focus'] ?? null) ? Str::limit($q['focus'], 300, '') : null,
                'question' => Str::limit($q['question'], 600, ''),
                'why' => is_string($q['why'] ?? null) ? Str::limit($q['why'], 400, '') : null,
                'strong_answer' => self::strings($q['strong_answer'] ?? [], 5, 300),
            ]);
        }
    }

    /** @return list<array<string, string>> */
    private static function suggestions(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($s) => is_array($s) && is_string($s['original'] ?? null) && is_string($s['rewrite'] ?? null))
            ->take(8)
            ->map(fn ($s) => [
                'original' => Str::limit($s['original'], 600, ''),
                'section' => Str::limit((string) ($s['section'] ?? ''), 30, ''),
                'rewrite' => Str::limit($s['rewrite'], 600, ''),
                'why' => Str::limit((string) ($s['why'] ?? ''), 400, ''),
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private static function summary(array $result): array
    {
        return [
            'summary' => Str::limit((string) ($result['summary'] ?? ''), 1200, ''),
            'strengths' => collect(is_array($result['strengths'] ?? null) ? $result['strengths'] : [])
                ->filter(fn ($s) => is_array($s) && is_string($s['skill'] ?? null))
                ->take(6)
                ->map(fn ($s) => [
                    'skill' => Str::limit($s['skill'], 100, ''),
                    'point' => Str::limit((string) ($s['point'] ?? ''), 400, ''),
                    'evidence' => ParseResume::evidence([$s['evidence'] ?? null])[0] ?? null,
                ])
                ->values()
                ->all(),
            'gaps' => collect(is_array($result['gaps'] ?? null) ? $result['gaps'] : [])
                ->filter(fn ($g) => is_array($g) && is_string($g['skill'] ?? null))
                ->take(6)
                ->map(fn ($g) => [
                    'skill' => Str::limit($g['skill'], 100, ''),
                    'status' => in_array($g['status'] ?? null, self::GAP_STATUSES, true) ? $g['status'] : 'unclear',
                    'point' => Str::limit((string) ($g['point'] ?? ''), 400, ''),
                ])
                ->values()
                ->all(),
            'to_check' => self::strings($result['to_check'] ?? [], 4, 300),
        ];
    }

    /** @return list<string> */
    private static function strings(mixed $items, int $max, int $length): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($s) => is_string($s) && trim($s) !== '')
            ->take($max)
            ->map(fn ($s) => Str::limit(trim($s), $length, ''))
            ->values()
            ->all();
    }
}
