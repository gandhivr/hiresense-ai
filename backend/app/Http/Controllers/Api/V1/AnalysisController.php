<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Analyses\RequestAnalysis;
use App\Enums\AiGenerationKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\AnalysisRunResource;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\JobPosting;
use App\Models\Resume;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/** A candidate's match analyses: start one, follow it, read it, look back through history. */
class AnalysisController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'job_id' => ['sometimes', 'integer'],
            'resume_id' => ['sometimes', 'integer'],
        ]);

        $runs = $request->user()->analysisRuns()
            ->with('jobPosting:id,status')
            ->when(isset($validated['job_id']), fn ($q) => $q->where('job_posting_id', $validated['job_id']))
            ->when(isset($validated['resume_id']), fn ($q) => $q->where('resume_id', $validated['resume_id']))
            ->latest('id')
            ->paginate(15);

        return AnalysisRunResource::collection($runs);
    }

    public function store(Request $request, RequestAnalysis $requestAnalysis): JsonResponse
    {
        $validated = $request->validate([
            'resume_id' => ['required', 'integer'],
            'job_id' => ['required', 'integer'],
        ]);

        $resume = Resume::findOrFail($validated['resume_id']);
        Gate::authorize('view', $resume);
        $job = JobPosting::findOrFail($validated['job_id']);
        Gate::authorize('view', $job); // published jobs, or the candidate's own job targets

        $run = $requestAnalysis->handle($request->user(), $resume, $job);

        // 200 when the same analysis was already queued or running, 202 for a new one.
        return (new AnalysisRunResource($run))->response()->setStatusCode($run->wasRecentlyCreated ? 202 : 200);
    }

    public function show(AnalysisRun $analysis): AnalysisRunResource
    {
        Gate::authorize('view', $analysis);

        return new AnalysisRunResource($analysis->load(['findings', 'jobPosting:id,status']));
    }

    public function destroy(AnalysisRun $analysis): Response
    {
        Gate::authorize('delete', $analysis);
        // Suggestions quote resume lines and only make sense with this analysis. Practice sets
        // quote nothing from the resume, so they stay (their analysis link becomes empty).
        AiGeneration::where('analysis_run_id', $analysis->id)->where('kind', AiGenerationKind::ResumeSuggestions)->delete();
        $analysis->delete();

        return response()->noContent();
    }
}
