<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobPostingResource;
use App\Models\JobPosting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** Read access to jobs for any signed-in user: the published list, and single jobs per policy. */
class JobPostingController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = $validated['q'] ?? null;

        $jobs = JobPosting::published()
            ->with(['organization', 'requirements'])
            ->when($term, function ($query, string $term) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term).'%';
                $query->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('location', 'like', $like));
            })
            ->latest('published_at')
            ->paginate(config('hiresense.jobs.per_page'))
            ->withQueryString();

        return JobPostingResource::collection($jobs);
    }

    public function show(Request $request, JobPosting $job): JobPostingResource
    {
        Gate::authorize('view', $job);
        $job->load(['organization', 'requirements']);

        // A candidate sees whether they've applied. Set here, for this user only, never eager
        // loaded generally, so one candidate's application can't show up on another's page.
        $user = $request->user();
        if ($user->isCandidate()) {
            $job->setRelation('myApplication', $user->applications()->where('job_posting_id', $job->id)->first());
        }

        return new JobPostingResource($job);
    }
}
