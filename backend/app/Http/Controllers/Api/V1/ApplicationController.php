<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Applications\SubmitApplication;
use App\Enums\AnalysisStatus;
use App\Enums\ApplicationStage;
use App\Enums\AuditAction;
use App\Enums\JobStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AnalysisRunResource;
use App\Http\Resources\ApplicationResource;
use App\Jobs\RunAnalysis;
use App\Models\Application;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Services\Audit\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Applying to jobs, as a candidate. Applying copies the chosen resume and freezes the match
 * request, so the hiring team reads exactly what was sent. The estimate is calculated in the
 * background; the application itself never waits for (or depends on) the AI service.
 */
class ApplicationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $applications = $request->user()->applications()
            ->with(['jobPosting.organization', 'analysis'])
            ->latest('applied_at')
            ->latest('id')
            ->paginate(15);

        return ApplicationResource::collection($applications);
    }

    public function store(Request $request, JobPosting $job, SubmitApplication $submit): JsonResponse
    {
        Gate::authorize('view', $job);
        $validated = $request->validate(['resume_id' => ['required', 'integer']]);

        if ($job->status !== JobStatus::Published) {
            // Checked again by SubmitApplication; here so a closed job says so before the resume is looked up.
            throw ValidationException::withMessages(['job' => 'This job isn’t accepting applications.']);
        }
        $resume = Resume::with(['sections', 'skills'])->findOrFail($validated['resume_id']);
        Gate::authorize('view', $resume);

        $application = $submit->handle($request->user(), $job, $resume);

        return (new ApplicationResource($this->loaded($application)))->response()->setStatusCode(201);
    }

    public function show(Application $application): ApplicationResource
    {
        Gate::authorize('view', $application); // on this candidate-only route: the candidate who applied

        return new ApplicationResource($this->loaded($application));
    }

    public function withdraw(Request $request, Application $application): ApplicationResource
    {
        Gate::authorize('withdraw', $application);

        DB::transaction(function () use ($application, $request) {
            $current = Application::whereKey($application->id)->lockForUpdate()->firstOrFail();
            if (! $current->stage->canWithdraw()) {
                throw ValidationException::withMessages(['stage' => 'This application is already closed.']);
            }
            $from = $current->stage;
            $current->forceFill(['stage' => ApplicationStage::Withdrawn, 'stage_changed_at' => now()])->save();
            $current->recordStage($from, ApplicationStage::Withdrawn, $request->user());
        });
        Audit::record(AuditAction::ApplicationWithdrawn, $application, ['job_id' => $application->job_posting_id]);

        return new ApplicationResource($this->loaded($application->fresh()));
    }

    /** The resume copy that was sent, to the candidate or the job's hiring team only. */
    public function resume(Request $request, Application $application): StreamedResponse
    {
        Gate::authorize('view', $application);
        $disk = Storage::disk(config('hiresense.resumes.disk'));
        abort_unless($disk->exists($application->resume_storage_key), 404, 'The file is no longer available.');

        // Who on the hiring team opened a candidate's resume. The candidate opening their own isn't logged.
        if ($request->user()->id !== $application->user_id) {
            Audit::record(AuditAction::ApplicationResumeViewed, $application, ['job_id' => $application->job_posting_id]);
        }

        return $disk->response($application->resume_storage_key, $application->resume_filename, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    /** Calculate the estimate again after the AI service was unavailable. Same frozen input. */
    public function retryAnalysis(Application $application): JsonResponse
    {
        Gate::authorize('view', $application);
        $run = $application->analysis;
        if (! $run || $run->status !== AnalysisStatus::Failed) {
            throw ValidationException::withMessages(['analysis' => 'Only an estimate that couldn’t be calculated can be tried again.']);
        }

        $run->findings()->delete();
        $run->forceFill([
            'status' => AnalysisStatus::Queued,
            'error_message' => null,
            'started_at' => null,
            'completed_at' => null,
            'correlation_id' => (string) Str::uuid(),
        ])->save();
        RunAnalysis::dispatch($run->id);

        return (new AnalysisRunResource($run))->response()->setStatusCode(202);
    }

    private function loaded(Application $application): Application
    {
        return $application->load(['jobPosting.organization', 'analysis.findings', 'events', 'attempts']);
    }
}
