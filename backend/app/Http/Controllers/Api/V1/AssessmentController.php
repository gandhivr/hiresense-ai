<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Assessments\FinishAttempt;
use App\Actions\Assessments\TakeAssessment;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttemptResource;
use App\Models\AssessmentAttempt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Assessments from the candidate's side (Phase 10): invitations, taking one against the
 * server's timer, and submitting. Every answer is saved as it is given.
 */
class AssessmentController extends Controller
{
    public function __construct(private readonly FinishAttempt $finish) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $mine = fn () => AssessmentAttempt::query()->whereHas('application', fn ($q) => $q->where('user_id', $request->user()->id));
        foreach ($mine()->where('status', 'in_progress')->get() as $attempt) {
            $this->closeIfOverdue($attempt, $request);
        }

        $attempts = $mine()
            ->with(['application.jobPosting.organization', 'round' => fn ($q) => $q->withCount('questions')])
            ->orderByDesc('id')
            ->get();

        return AttemptResource::collection($attempts)->additional(['meta' => ['server_now' => now()->toIso8601String()]]);
    }

    public function show(Request $request, AssessmentAttempt $attempt): AttemptResource
    {
        Gate::authorize('take', $attempt);

        return $this->detail($this->closeIfOverdue($attempt, $request));
    }

    public function start(Request $request, AssessmentAttempt $attempt, TakeAssessment $take): AttemptResource
    {
        Gate::authorize('take', $attempt);

        return $this->detail($take->start($attempt, $request->user()));
    }

    public function saveAnswer(Request $request, AssessmentAttempt $attempt, int $position, TakeAssessment $take): JsonResponse
    {
        Gate::authorize('take', $attempt);
        $validated = $request->validate([
            'selected_options' => ['sometimes', 'nullable', 'array', 'max:8'],
            'selected_options.*' => ['string', 'max:5'],
            'text' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ]);
        $answer = $take->saveAnswer($attempt, $position, $validated, $request->user());

        return response()->json([
            'data' => ['position' => $answer->position, 'saved_at' => $answer->updated_at?->toIso8601String()],
            'meta' => ['server_now' => now()->toIso8601String()],
        ]);
    }

    public function submit(Request $request, AssessmentAttempt $attempt, TakeAssessment $take): AttemptResource
    {
        Gate::authorize('take', $attempt);

        return $this->detail($take->submit($attempt, $request->user()));
    }

    private function detail(AssessmentAttempt $attempt): AttemptResource
    {
        $resource = new AttemptResource($attempt->load([
            'answers',
            'application.jobPosting.organization',
            'round' => fn ($q) => $q->withCount('questions'),
        ]));
        $resource->withPaper = true;

        return $resource->additional(['meta' => ['server_now' => now()->toIso8601String()]]);
    }

    private function closeIfOverdue(AssessmentAttempt $attempt, Request $request): AssessmentAttempt
    {
        return $attempt->isPastDeadline() ? $this->finish->handle($attempt, 'time_up', $request->user()) : $attempt;
    }
}
