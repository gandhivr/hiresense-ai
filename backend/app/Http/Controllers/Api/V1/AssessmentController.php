<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Assessments\FinishAttempt;
use App\Actions\Assessments\MonitorAttempt;
use App\Actions\Assessments\TakeAssessment;
use App\Enums\MonitoringEvent;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttemptResource;
use App\Models\AssessmentAttempt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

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
            'window' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $answer = $take->saveAnswer($attempt, $position, $validated, $request->user(), $validated['window'] ?? null);

        return response()->json([
            'data' => ['position' => $answer->position, 'saved_at' => $answer->updated_at?->toIso8601String()],
            'meta' => ['server_now' => now()->toIso8601String()],
        ]);
    }

    /** In a one-at-a-time round: leaves the question they are on for the next one. There is no way back. */
    public function next(Request $request, AssessmentAttempt $attempt, TakeAssessment $take): AttemptResource
    {
        Gate::authorize('take', $attempt);
        $validated = $request->validate([
            'position' => ['required', 'integer', 'min:0', 'max:1000'],
            'window' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        return $this->detail($take->next($attempt, (int) $validated['position'], $request->user(), $validated['window'] ?? null));
    }

    public function submit(Request $request, AssessmentAttempt $attempt, TakeAssessment $take): AttemptResource
    {
        Gate::authorize('take', $attempt);

        return $this->detail($take->submit($attempt, $request->user()));
    }

    /** A monitored test page opened: it becomes the one window that may answer. */
    public function open(Request $request, AssessmentAttempt $attempt, MonitorAttempt $monitor): Response
    {
        Gate::authorize('take', $attempt);
        $monitor->open($attempt, $request->validate(['window' => ['required', 'string', 'max:64']])['window']);

        return response()->noContent();
    }

    /** What the monitored page noticed since it last reported. */
    public function events(Request $request, AssessmentAttempt $attempt, MonitorAttempt $monitor): Response
    {
        Gate::authorize('take', $attempt);
        $validated = $request->validate([
            'window' => ['required', 'string', 'max:64'],
            'events' => ['required', 'array', 'max:50'],
            'events.*.type' => ['required', Rule::enum(MonitoringEvent::class)->only(MonitoringEvent::reportable())],
            'events.*.ago_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'events.*.position' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'events.*.seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'events.*.characters' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
        $monitor->record($attempt, $validated['window'], $validated['events']);

        return response()->noContent();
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
