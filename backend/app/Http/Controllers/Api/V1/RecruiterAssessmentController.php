<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Assessments\FinishAttempt;
use App\Actions\Assessments\ReviewAssessments;
use App\Enums\RoundType;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttemptReviewResource;
use App\Models\Application;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentRound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Assessments from the hiring team's side (Phase 10): the job's rounds and this applicant's
 * invitations, inviting, cancelling, and reading and marking a submitted attempt.
 */
class RecruiterAssessmentController extends Controller
{
    public function __construct(private readonly FinishAttempt $finish) {}

    /** The job's rounds, and where this applicant stands in each. */
    public function forApplication(Application $application): JsonResponse
    {
        Gate::authorize('review', $application);
        $this->closeOverdue($application->attempts()->get());

        $rounds = $application->jobPosting->rounds()->withCount('questions')->get();
        $attempts = $application->attempts()->with('inviter:id,name', 'round:id,pass_mark')->get();
        $prepared = $application->preparedQuestions()->get(['id', 'assessment_round_id'])->countBy('assessment_round_id');
        $preparedFor = fn (AssessmentRound $r) => $r->type === RoundType::Interview ? (int) $prepared->get($r->id, 0) : 0;

        return response()->json(['data' => [
            'rounds' => $rounds->map(fn (AssessmentRound $r) => [
                'id' => $r->id,
                'type' => $r->type->value,
                'type_label' => $r->type->label(),
                'title' => $r->title,
                'duration_minutes' => $r->duration_minutes,
                // What this applicant would get: the round's own questions and those prepared for them.
                'questions' => $r->drawCount($r->questions_count) + $preparedFor($r),
                'prepared' => $preparedFor($r),
                'pool' => $r->questions_count,
                'pass_mark' => $r->pass_mark,
                'monitored' => $r->monitored,
                'camera' => $r->camera,
            ]),
            'attempts' => AttemptReviewResource::collection($attempts),
        ]]);
    }

    public function invite(Request $request, Application $application, ReviewAssessments $review): JsonResponse
    {
        Gate::authorize('review', $application);
        $validated = $request->validate([
            'round_id' => ['required', 'integer'],
            'days' => ['nullable', 'integer', 'min:1', 'max:14'],
            'extra_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'monitored' => ['sometimes', 'boolean'],
            'camera' => ['sometimes', 'boolean'],
            'retest_reason' => ['nullable', 'string', 'max:200'], // needed once they have submitted this round
        ]);
        $round = AssessmentRound::whereKey($validated['round_id'])->where('job_posting_id', $application->job_posting_id)->first();
        if ($round === null) {
            throw ValidationException::withMessages(['round_id' => 'Choose one of this job’s rounds.']);
        }

        $attempt = $review->invite(
            $application,
            $round,
            (int) ($validated['days'] ?? 3),
            (int) ($validated['extra_minutes'] ?? 0),
            $request->user(),
            // Adjustments for one candidate: monitoring, or only the camera, can be left out, never added to a round without it.
            $round->monitored && (bool) ($validated['monitored'] ?? true),
            $validated['retest_reason'] ?? null,
            $round->camera && (bool) ($validated['camera'] ?? true),
        );

        return (new AttemptReviewResource($attempt->load('inviter:id,name')))->response()->setStatusCode(201);
    }

    public function show(AssessmentAttempt $attempt): AttemptReviewResource
    {
        Gate::authorize('review', $attempt);
        $this->closeOverdue(collect([$attempt]));

        return new AttemptReviewResource($attempt->fresh()->load([
            'application.candidate:id,name,email',
            'application.jobPosting:id,title,organization_id',
            'application.attempts' => fn ($q) => $q->where('assessment_round_id', $attempt->assessment_round_id),
            'answers.marker:id,name',
            'events',
            'markSuggestions',
            'aiSummary',
            'inviter:id,name',
            'round:id,pass_mark',
        ]));
    }

    public function cancel(AssessmentAttempt $attempt, Request $request, ReviewAssessments $review): Response
    {
        Gate::authorize('review', $attempt);
        $review->cancel($attempt, $request->user());

        return response()->noContent();
    }

    public function mark(Request $request, AssessmentAttempt $attempt, int $position, ReviewAssessments $review): AttemptReviewResource
    {
        Gate::authorize('review', $attempt);
        $validated = $request->validate(['marks' => ['required', 'numeric', 'min:0', 'max:100']]);
        $review->mark($attempt, $position, (float) $validated['marks'], $request->user());

        return $this->show($attempt);
    }

    /** Attempts whose time ran out are submitted before anyone reads them (the scheduler does it too). */
    private function closeOverdue($attempts): void
    {
        foreach ($attempts as $attempt) {
            if ($attempt->isPastDeadline()) {
                $this->finish->handle($attempt, 'time_up');
            }
        }
    }
}
