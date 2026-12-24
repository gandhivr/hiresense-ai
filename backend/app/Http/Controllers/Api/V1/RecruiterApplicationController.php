<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Applications\ReviewApplication;
use App\Enums\ApplicationStage;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicantResource;
use App\Models\Application;
use App\Models\JobPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The hiring team's side of applications, limited to their organization's jobs by policy.
 * Applicants are listed in the order they applied, never by score: HireSense doesn't rank
 * people. Every stage change is made by a person and recorded with who made it.
 */
class RecruiterApplicationController extends Controller
{
    public function index(Request $request, JobPosting $job): AnonymousResourceCollection
    {
        Gate::authorize('reviewApplications', $job);
        $validated = $request->validate([
            'stage' => ['nullable', Rule::enum(ApplicationStage::class)],
            'order' => ['nullable', Rule::in(['oldest', 'newest'])],
        ]);
        $direction = ($validated['order'] ?? 'oldest') === 'newest' ? 'desc' : 'asc';

        $counts = $job->applications()
            ->selectRaw('stage, COUNT(*) as total')
            ->groupBy('stage')
            ->pluck('total', 'stage');

        $applications = $job->applications()
            ->with(['candidate:id,name,email', 'analysis.findings'])
            ->when($validated['stage'] ?? null, fn ($q, $stage) => $q->where('stage', $stage))
            ->orderBy('applied_at', $direction)
            ->orderBy('id', $direction)
            ->paginate(20)
            ->withQueryString();

        // Counts across every stage, for the filter tabs (meta.total is the filtered page's own total).
        return ApplicantResource::collection($applications)->additional(['meta' => [
            'stage_counts' => collect(ApplicationStage::cases())
                ->mapWithKeys(fn (ApplicationStage $s) => [$s->value => (int) ($counts[$s->value] ?? 0)]),
        ]]);
    }

    public function show(Application $application): ApplicantResource
    {
        Gate::authorize('review', $application);

        return new ApplicantResource($this->loaded($application));
    }

    /** PATCH /applications/{id}/status: move to another stage, optionally with a note saying why. */
    public function updateStage(Request $request, Application $application, ReviewApplication $review): ApplicantResource
    {
        Gate::authorize('review', $application);
        $validated = $request->validate([
            'stage' => ['required', Rule::in(ApplicationStage::forRecruiters())],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $review->moveStage($application, ApplicationStage::from($validated['stage']), (string) ($validated['note'] ?? ''), $request->user());

        return new ApplicantResource($this->loaded($application->fresh()));
    }

    public function storeNote(Request $request, Application $application, ReviewApplication $review): JsonResponse
    {
        Gate::authorize('review', $application);
        $validated = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        $note = $review->addNote($application, $validated['body'], $request->user())->load('author:id,name');

        return response()->json(['data' => [
            'id' => $note->id,
            'body' => $note->body,
            'author' => ['id' => $note->author->id, 'name' => $note->author->name],
            'is_mine' => true,
            'created_at' => $note->created_at?->toIso8601String(),
        ]], 201);
    }

    private function loaded(Application $application): Application
    {
        return $application->load([
            'candidate:id,name,email',
            'jobPosting',
            'analysis.findings',
            'notes.author:id,name',
            'events.actor:id,name',
            'aiSummary',
        ]);
    }
}
