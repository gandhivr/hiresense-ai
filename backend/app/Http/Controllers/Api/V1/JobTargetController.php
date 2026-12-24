<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Jobs\JobPostingRequest;
use App\Http\Resources\JobPostingResource;
use App\Models\JobPosting;
use App\Services\Jobs\JobRequirementWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A candidate's private job targets: job descriptions pasted from elsewhere so they can be
 * analysed like a published posting. Never visible to anyone else.
 */
class JobTargetController extends Controller
{
    private const MAX_TARGETS = 20;

    public function __construct(private readonly JobRequirementWriter $requirements) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $targets = $request->user()->jobTargets()->with(['organization', 'requirements'])->latest()->get();

        return JobPostingResource::collection($targets);
    }

    public function store(JobPostingRequest $request): JsonResponse
    {
        $user = $request->user();
        if ($user->jobTargets()->count() >= self::MAX_TARGETS) {
            throw ValidationException::withMessages([
                'title' => 'You can keep up to '.self::MAX_TARGETS.' job targets. Delete one to add another.',
            ]);
        }

        $job = DB::transaction(function () use ($request, $user) {
            $job = new JobPosting($request->safe()->only(['title', 'description', 'location_type', 'location', 'experience_min_years']));
            $job->organization_id = null;
            $job->created_by = $user->id;
            $job->status = JobStatus::Private;
            $job->save();
            $this->requirements->sync($job, $request->skills('required_skills'), $request->skills('preferred_skills'));

            return $job;
        });

        return (new JobPostingResource($job->fresh(['organization', 'requirements'])))->response()->setStatusCode(201);
    }

    public function destroy(JobPosting $job): Response
    {
        Gate::authorize('manageTarget', $job);
        $job->delete();

        return response()->noContent();
    }
}
