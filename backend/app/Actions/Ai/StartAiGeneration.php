<?php

namespace App\Actions\Ai;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Enums\AuditAction;
use App\Jobs\RunAiGeneration;
use App\Models\AiGeneration;
use App\Models\User;
use App\Services\Ai\AiFeatures;
use App\Services\Audit\Audit;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Queues one piece of AI writing (docs/ai-service.md). Asking again while the same piece is
 * being written returns that one (its `wasRecentlyCreated` is false). The caller has already
 * checked access to what it is about.
 */
final class StartAiGeneration
{
    public function __construct(private AiFeatures $features) {}

    /**
     * @param  array<string, int>  $link  the analysis, resume, application, assessment, job or organization it is about
     * @param  array<string, mixed>|null  $content  what the job starts from, for writing done in steps
     * @param  array<string, mixed>  $same  what else makes a request the same as one being written
     */
    public function handle(User $user, AiGenerationKind $kind, array $link, ?string $jobTitle, ?array $content = null, array $same = []): AiGeneration
    {
        $status = $this->features->status(fresh: true);
        $status = $kind->usesQuestionWriter() ? $status['question_writer'] : $status;
        if (! $status['enabled']) {
            throw ValidationException::withMessages(['ai' => 'AI writing features are switched off.']);
        }
        if (! $status['ready']) {
            throw ValidationException::withMessages(['ai' => $status['message'] ?: 'The AI model isn’t ready right now.']);
        }

        $pending = AiGeneration::query()
            ->where('kind', $kind)
            ->whereIn('status', [AnalysisStatus::Queued, AnalysisStatus::Running])
            ->where($link + $same)
            ->when($kind->isPersonal(), fn ($q) => $q->where('user_id', $user->id))
            ->first();
        if ($pending) {
            return $pending;
        }

        $generation = new AiGeneration;
        $generation->forceFill($link + [
            'kind' => $kind,
            'user_id' => $user->id,
            'status' => AnalysisStatus::Queued,
            'job_title' => $jobTitle ? Str::limit($jobTitle, 160, '') : null,
            'content' => $content,
            'correlation_id' => (string) Str::uuid(),
        ])->save();
        RunAiGeneration::dispatch($generation->id);
        Audit::record(AuditAction::AiRequested, $generation, ['kind' => $kind->value], $user);

        return $generation;
    }
}
