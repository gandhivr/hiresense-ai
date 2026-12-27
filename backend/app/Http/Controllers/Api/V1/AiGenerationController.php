<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ai\StartAiGeneration;
use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Enums\ParseStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiGenerationResource;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\InterviewQuestion;
use App\Models\Resume;
use App\Models\User;
use App\Services\Ai\AiFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Phase 6: text written by a language model (docs/ai-service.md). It only words things; the
 * facts come from the analysis. Each request runs in the background (RunAiGeneration) and the
 * page polls GET /ai/generations/{id} until it is completed or failed.
 */
class AiGenerationController extends Controller
{
    public function __construct(private AiFeatures $features, private StartAiGeneration $startGeneration) {}

    /** GET /ai/status — whether AI writing is switched on and its model is ready. */
    public function status(): JsonResponse
    {
        return response()->json(['data' => $this->features->status() + ['auto_draft_rounds' => (bool) config('hiresense.assessments.auto_draft')]]);
    }

    /** POST /analyses/{analysis}/interview-questions — a practice set for the job in this analysis. */
    public function storeInterview(Request $request, AnalysisRun $analysis): JsonResponse
    {
        Gate::authorize('view', $analysis);
        $this->ensureCompleted($analysis);

        return $this->start($request->user(), AiGenerationKind::InterviewQuestions, ['analysis_run_id' => $analysis->id], $analysis->job_title);
    }

    /** POST /analyses/{analysis}/suggestions — clearer wording for resume lines, for this job. */
    public function storeSuggestions(Request $request, AnalysisRun $analysis): JsonResponse
    {
        Gate::authorize('view', $analysis);
        $this->ensureCompleted($analysis);
        $resume = $analysis->resume_id ? Resume::find($analysis->resume_id) : null;
        if (! $resume || $analysis->application_id !== null) {
            throw ValidationException::withMessages(['analysis' => 'Suggestions work on your own analyses, where the resume is still yours to change.']);
        }
        if ($resume->parse_status !== ParseStatus::Parsed) {
            throw ValidationException::withMessages(['analysis' => 'Wait until this resume shows “Ready”, then try again.']);
        }

        return $this->start($request->user(), AiGenerationKind::ResumeSuggestions,
            ['analysis_run_id' => $analysis->id, 'resume_id' => $resume->id], $analysis->job_title);
    }

    /** POST /recruiter/applications/{application}/summary — a short summary of the evidence, for the hiring team. */
    public function storeSummary(Request $request, Application $application): JsonResponse
    {
        Gate::authorize('review', $application);
        $run = $application->analysis;
        if (! $run || $run->status !== AnalysisStatus::Completed) {
            throw ValidationException::withMessages(['application' => 'The estimate for this application isn’t ready yet, so there is nothing to summarise.']);
        }

        return $this->start($request->user(), AiGenerationKind::RecruiterSummary,
            ['application_id' => $application->id, 'analysis_run_id' => $run->id], $application->jobPosting?->title);
    }

    /** GET /ai/generations/{generation} */
    public function show(AiGeneration $generation): AiGenerationResource
    {
        Gate::authorize('view', $generation);

        return new AiGenerationResource($generation->load('questions'));
    }

    /** GET /analyses/{analysis}/ai — this analysis's latest suggestions and its practice sets. */
    public function forAnalysis(Request $request, AnalysisRun $analysis): JsonResponse
    {
        Gate::authorize('view', $analysis);
        $generations = AiGeneration::query()
            ->where('analysis_run_id', $analysis->id)
            ->where('user_id', $request->user()->id)
            ->whereIn('kind', [AiGenerationKind::InterviewQuestions, AiGenerationKind::ResumeSuggestions])
            ->withCount(['questions', 'questions as practiced_count' => fn ($q) => $q->whereNotNull('practiced_at')])
            ->latest('id')
            ->get();
        $suggestions = $generations->firstWhere('kind', AiGenerationKind::ResumeSuggestions);

        return response()->json(['data' => [
            'suggestions' => $suggestions ? new AiGenerationResource($suggestions) : null,
            'interview_sets' => AiGenerationResource::collection($generations->where('kind', AiGenerationKind::InterviewQuestions)->values()),
        ]]);
    }

    /** GET /interview-sets — the candidate's saved practice sets. */
    public function interviewSets(Request $request): AnonymousResourceCollection
    {
        return AiGenerationResource::collection(
            AiGeneration::query()
                ->where('user_id', $request->user()->id)
                ->where('kind', AiGenerationKind::InterviewQuestions)
                ->withCount(['questions', 'questions as practiced_count' => fn ($q) => $q->whereNotNull('practiced_at')])
                ->latest('id')
                ->paginate(20)
        );
    }

    /** PATCH /ai/generations/{generation} — dismiss resume suggestions (indexes). */
    public function update(Request $request, AiGeneration $generation): AiGenerationResource
    {
        Gate::authorize('update', $generation);
        if ($generation->kind !== AiGenerationKind::ResumeSuggestions) {
            throw ValidationException::withMessages(['dismissed' => 'Only suggestions can be dismissed.']);
        }
        $validated = $request->validate([
            'dismissed' => ['present', 'array', 'max:20'],
            'dismissed.*' => ['integer', 'min:0', 'max:19'],
        ]);
        $generation->forceFill(['dismissed' => array_values(array_unique(array_map('intval', $validated['dismissed'])))])->save();

        return new AiGenerationResource($generation);
    }

    /** PATCH /ai/generations/{generation}/questions/{question} — tick a question off as practised, or undo. */
    public function practice(Request $request, AiGeneration $generation, InterviewQuestion $question): JsonResponse
    {
        Gate::authorize('update', $generation);
        $validated = $request->validate(['practiced' => ['required', 'boolean']]);
        $question->forceFill(['practiced_at' => $validated['practiced'] ? ($question->practiced_at ?? now()) : null])->save();

        return response()->json(['data' => ['id' => $question->id, 'practiced' => $question->practiced_at !== null]]);
    }

    /** DELETE /ai/generations/{generation} */
    public function destroy(AiGeneration $generation): Response
    {
        Gate::authorize('delete', $generation);
        $generation->delete();

        return response()->noContent();
    }

    private function ensureCompleted(AnalysisRun $analysis): void
    {
        if ($analysis->status !== AnalysisStatus::Completed) {
            throw ValidationException::withMessages(['analysis' => 'Wait until the analysis is finished, then try again.']);
        }
    }

    /** @param array<string, int> $link the analysis, resume or application it is about */
    private function start(User $user, AiGenerationKind $kind, array $link, ?string $jobTitle): JsonResponse
    {
        $generation = $this->startGeneration->handle($user, $kind, $link, $jobTitle);

        // Pressing the button again while one is being written returns that one (200).
        return $generation->wasRecentlyCreated
            ? (new AiGenerationResource($generation->fresh()))->response()->setStatusCode(202)
            : (new AiGenerationResource($generation))->response()->setStatusCode(200);
    }
}
