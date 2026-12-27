<?php

namespace App\Actions\Ai;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Models\AiGeneration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the hiring team does with an AI-drafted question: add it, or dismiss it. A draft is only
 * ever added by a person, and only once. The caller has checked access to what it is about.
 */
final class HandleDraft
{
    /**
     * Marks a draft as added and returns it. Call it in the transaction that saves the question,
     * so a question that can't be saved leaves its draft in place.
     *
     * @param  array<string, int>  $link  what the draft must belong to
     * @return array<string, mixed>
     */
    public function add(int $generationId, int $index, AiGenerationKind $kind, array $link): array
    {
        $generation = AiGeneration::where('kind', $kind)->where($link)->whereKey($generationId)->lockForUpdate()->first();
        $draft = $generation?->status === AnalysisStatus::Completed ? ($generation->content['questions'][$index] ?? null) : null;
        if ($draft === null) {
            throw ValidationException::withMessages(['draft' => 'That draft is no longer there. Refresh the page and try again.']);
        }
        $added = $generation->content['added'] ?? [];
        if (in_array($index, $added, true)) {
            throw ValidationException::withMessages(['draft' => 'That draft has already been added.']);
        }
        $generation->forceFill(['content' => ['added' => [...$added, $index]] + $generation->content])->save();

        return $draft;
    }

    /** Dismisses a draft, or brings it back. */
    public function dismiss(AiGeneration $generation, int $index, bool $dismissed): AiGeneration
    {
        return DB::transaction(function () use ($generation, $index, $dismissed) {
            $current = AiGeneration::whereKey($generation->id)->lockForUpdate()->firstOrFail();
            if (! isset($current->content['questions'][$index])) {
                throw ValidationException::withMessages(['index' => 'There is no such draft.']);
            }
            $others = array_values(array_diff($current->dismissed ?? [], [$index]));
            $current->forceFill(['dismissed' => $dismissed ? [...$others, $index] : $others])->save();

            return $current;
        });
    }
}
