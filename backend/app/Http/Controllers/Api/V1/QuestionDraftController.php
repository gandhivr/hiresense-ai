<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ai\HandleDraft;
use App\Actions\Ai\StartAiGeneration;
use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Enums\RoundType;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiGenerationResource;
use App\Models\AiGeneration;
use App\Models\Application;
use App\Models\AssessmentRound;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 10d: questions drafted by a language model, for the question bank or for one applicant's
 * interview. A draft is a starting point: it reaches the bank or an interview only when a person
 * adds it (QuestionBankController::store, PreparedQuestionController::store).
 */
class QuestionDraftController extends Controller
{
    public function __construct(private readonly StartAiGeneration $startGeneration) {}

    /** GET /recruiter/questions/drafts — this recruiter's latest drafts for the bank, or null. */
    public function latest(Request $request): JsonResponse
    {
        $drafts = AiGeneration::where('kind', AiGenerationKind::QuestionDrafts)
            ->where('user_id', $request->user()->id)
            ->where('organization_id', $this->organization($request)->id)
            ->latest('id')
            ->first();

        return response()->json(['data' => $drafts ? new AiGenerationResource($drafts) : null]);
    }

    /** POST /recruiter/questions/drafts — a few questions on one topic. */
    public function storeForBank(Request $request): JsonResponse
    {
        $org = $this->organization($request);
        $validated = $request->validate([
            'topic' => ['required', 'string', 'min:2', 'max:80'],
            'type' => ['required', Rule::in(['single_choice', 'short_text', 'long_text', 'code'])],
            'level' => ['required', Rule::in(['basic', 'intermediate', 'advanced'])],
            'count' => ['required', 'integer', 'min:1', 'max:5'],
            'code_language' => ['nullable', 'string', 'max:30'],
        ]);

        return $this->start($request, AiGenerationKind::QuestionDrafts, ['organization_id' => $org->id], $validated);
    }

    /** POST /recruiter/applications/{application}/rounds/{round}/drafts — questions about this resume and this job. */
    public function storeForInterview(Request $request, Application $application, AssessmentRound $round): JsonResponse
    {
        Gate::authorize('review', $application);
        abort_unless($round->job_posting_id === $application->job_posting_id && $round->type === RoundType::Interview, 404);
        $validated = $request->validate(['count' => ['required', 'integer', 'min:1', 'max:8']]);
        $run = $application->analysis;
        if (! $run || $run->status !== AnalysisStatus::Completed) {
            throw ValidationException::withMessages(['application' => 'The estimate for this application isn’t ready yet, so there is nothing to draft questions from.']);
        }

        return $this->start($request, AiGenerationKind::InterviewDraft, [
            'application_id' => $application->id,
            'assessment_round_id' => $round->id,
            'analysis_run_id' => $run->id,
        ], $validated, $application->jobPosting?->title);
    }

    /** PATCH /recruiter/drafts/{generation} — dismiss one draft, or bring it back. */
    public function update(Request $request, AiGeneration $generation, HandleDraft $drafts): AiGenerationResource
    {
        Gate::authorize('manageDraft', $generation);
        $validated = $request->validate(['index' => ['required', 'integer', 'min:0', 'max:20'], 'dismissed' => ['required', 'boolean']]);

        return new AiGenerationResource($drafts->dismiss($generation, (int) $validated['index'], (bool) $validated['dismissed']));
    }

    /**
     * @param  array<string, int>  $link
     * @param  array<string, mixed>  $asked
     */
    private function start(Request $request, AiGenerationKind $kind, array $link, array $asked, ?string $jobTitle = null): JsonResponse
    {
        $generation = $this->startGeneration->handle($request->user(), $kind, $link, $jobTitle, ['request' => $asked]);

        // Pressing the button again while one is being written returns that one (200).
        return (new AiGenerationResource($generation->wasRecentlyCreated ? $generation->fresh() : $generation))
            ->response()
            ->setStatusCode($generation->wasRecentlyCreated ? 202 : 200);
    }

    private function organization(Request $request): Organization
    {
        $org = $request->user()->organization();
        abort_if($org === null, 403, 'Join an organization to build a question bank.');

        return $org;
    }
}
