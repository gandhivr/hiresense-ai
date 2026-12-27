<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ApplicationStage;
use App\Enums\AuditAction;
use App\Enums\JobStatus;
use App\Enums\RequirementType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Jobs\JobPostingRequest;
use App\Http\Resources\JobPostingResource;
use App\Jobs\DraftRoundsForNewJob;
use App\Models\JobPosting;
use App\Services\Audit\Audit;
use App\Services\Jobs\JobRequirementWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Recruiter job management. Every action is limited to the recruiter's own organization
 * by JobPostingPolicy. Lifecycle: draft → published → closed (→ published again).
 */
class RecruiterJobController extends Controller
{
    private const FIELDS = ['title', 'description', 'location_type', 'location', 'experience_min_years'];

    public function __construct(private readonly JobRequirementWriter $requirements) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([JobStatus::Draft->value, JobStatus::Published->value, JobStatus::Closed->value])],
        ]);
        $org = $request->user()->organization();
        abort_if($org === null, 403, 'Your account is not linked to an organization.');

        $jobs = JobPosting::where('organization_id', $org->id)
            ->with(['organization', 'requirements'])
            ->withCount([
                'applications',
                'applications as new_applications_count' => fn ($q) => $q->where('stage', ApplicationStage::Applied->value),
            ])
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest()
            ->paginate(config('hiresense.jobs.per_page'))
            ->withQueryString();

        return JobPostingResource::collection($jobs);
    }

    public function store(JobPostingRequest $request): JsonResponse
    {
        Gate::authorize('create', JobPosting::class);
        $user = $request->user();

        $job = DB::transaction(function () use ($request, $user) {
            $job = new JobPosting($this->fields($request));
            $job->organization_id = $user->organization()->id;
            $job->created_by = $user->id;
            $job->status = JobStatus::Draft;
            $job->save();
            $this->requirements->sync($job, $request->skills('required_skills'), $request->skills('preferred_skills'));

            return $job;
        });
        Audit::record(AuditAction::JobCreated, $job, ['title' => $job->title]);

        return $this->resource($job)->response()->setStatusCode(201);
    }

    /** Full replacement of the posting's fields and skills (PUT semantics). */
    public function update(JobPostingRequest $request, JobPosting $job): JobPostingResource
    {
        Gate::authorize('update', $job);

        DB::transaction(function () use ($request, $job) {
            $job->fill($this->fields($request))->save();
            $this->requirements->sync($job, $request->skills('required_skills'), $request->skills('preferred_skills'));
        });
        Audit::record(AuditAction::JobUpdated, $job, ['title' => $job->title]);

        return $this->resource($job);
    }

    public function publish(Request $request, JobPosting $job): JobPostingResource
    {
        Gate::authorize('update', $job);

        if ($job->status !== JobStatus::Published) {
            $hasRequired = $job->requirements()->where('requirement_type', RequirementType::Required)->exists();
            if (! $hasRequired) {
                throw ValidationException::withMessages([
                    'required_skills' => 'Add at least one required skill before publishing.',
                ]);
            }
            $first = $job->published_at === null;
            $job->status = JobStatus::Published;
            $job->published_at = now();
            $job->closed_at = null;
            $job->save();
            Audit::record(AuditAction::JobPublished, $job, ['title' => $job->title]);
            if ($first && config('hiresense.assessments.auto_draft')) {
                DraftRoundsForNewJob::dispatch($job->id, $request->user()->id);
            }
        }

        return $this->resource($job);
    }

    public function close(JobPosting $job): JobPostingResource
    {
        Gate::authorize('update', $job);

        if ($job->status !== JobStatus::Published) {
            throw ValidationException::withMessages(['status' => 'Only published jobs can be closed.']);
        }
        $job->status = JobStatus::Closed;
        $job->closed_at = now();
        $job->save();
        Audit::record(AuditAction::JobClosed, $job, ['title' => $job->title]);

        return $this->resource($job);
    }

    public function destroy(JobPosting $job): Response
    {
        Gate::authorize('delete', $job);
        $job->delete();
        Audit::record(AuditAction::JobDeleted, $job, ['title' => $job->title]);

        return response()->noContent();
    }

    /** Validated fields, with absent optional fields reset to null (PUT semantics). */
    private function fields(JobPostingRequest $request): array
    {
        return array_merge(
            array_fill_keys(self::FIELDS, null),
            $request->safe()->only(self::FIELDS),
        );
    }

    private function resource(JobPosting $job): JobPostingResource
    {
        return new JobPostingResource($job->fresh(['organization', 'requirements']));
    }
}
