<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ai\StartAiGeneration;
use App\Enums\AiGenerationKind;
use App\Enums\AttemptStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiGenerationResource;
use App\Models\AssessmentAttempt;
use App\Services\Ai\LlmPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Phase 10c: AI help for the hiring team with a submitted assessment. Suggested marks change
 * nothing until a person sets a mark (RecruiterAssessmentController::mark), and the notes are
 * written only once every answer has its mark. The candidate sees neither.
 */
class AssessmentAiController extends Controller
{
    public function __construct(private readonly StartAiGeneration $startGeneration) {}

    /** POST /recruiter/assessments/{attempt}/suggest-marks — for the written answers still to mark, or all of them. */
    public function suggestMarks(Request $request, AssessmentAttempt $attempt): JsonResponse
    {
        $this->authorizeSubmitted($attempt);
        $positions = LlmPayload::answersToMark($attempt);
        if ($positions === []) {
            throw ValidationException::withMessages(['assessment' => 'There are no written answers with a marking guide here, so there is nothing to suggest marks for.']);
        }

        return $this->start($request, $attempt, AiGenerationKind::AnswerMarks, ['positions' => $positions, 'items' => []]);
    }

    /** POST /recruiter/assessments/{attempt}/summary — notes on how the test went, from its final marks. */
    public function summary(Request $request, AssessmentAttempt $attempt): JsonResponse
    {
        $this->authorizeSubmitted($attempt);
        $toMark = $attempt->unmarkedCount();
        if ($toMark > 0) {
            throw ValidationException::withMessages(['assessment' => $toMark === 1
                ? 'One answer still needs a mark. Mark it first, so the summary matches the marks.'
                : "{$toMark} answers still need marks. Mark them first, so the summary matches the marks."]);
        }

        return $this->start($request, $attempt, AiGenerationKind::AssessmentSummary);
    }

    private function authorizeSubmitted(AssessmentAttempt $attempt): void
    {
        Gate::authorize('review', $attempt);
        if ($attempt->status !== AttemptStatus::Submitted) {
            throw ValidationException::withMessages(['assessment' => 'This works once the assessment is submitted.']);
        }
    }

    /** @param array<string, mixed>|null $content what the job starts from */
    private function start(Request $request, AssessmentAttempt $attempt, AiGenerationKind $kind, ?array $content = null): JsonResponse
    {
        $generation = $this->startGeneration->handle(
            $request->user(),
            $kind,
            ['assessment_attempt_id' => $attempt->id, 'application_id' => $attempt->application_id],
            $attempt->application->jobPosting?->title,
            $content,
        );

        // Pressing the button again while one is being written returns that one (200).
        return (new AiGenerationResource($generation->wasRecentlyCreated ? $generation->fresh() : $generation))
            ->response()
            ->setStatusCode($generation->wasRecentlyCreated ? 202 : 200);
    }
}
