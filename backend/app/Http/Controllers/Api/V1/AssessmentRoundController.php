<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assessments\RoundRequest;
use App\Http\Resources\AssessmentRoundResource;
use App\Models\AssessmentQuestion;
use App\Models\AssessmentRound;
use App\Models\JobPosting;
use App\Services\Audit\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A job's assessment rounds (Phase 10), managed by whoever may edit the job. Changes apply to
 * invitations sent afterwards: an invitation keeps the round's title and time it was sent with,
 * and an attempt the questions it was given.
 */
class AssessmentRoundController extends Controller
{
    public const MAX_ROUNDS = 6;

    public function index(JobPosting $job): AnonymousResourceCollection
    {
        Gate::authorize('update', $job);

        return AssessmentRoundResource::collection($job->rounds()->with('questions')->withCount('attempts')->get());
    }

    public function store(RoundRequest $request, JobPosting $job): JsonResponse
    {
        Gate::authorize('update', $job);
        if ($job->rounds()->count() >= self::MAX_ROUNDS) {
            throw ValidationException::withMessages(['type' => 'A job can have up to '.self::MAX_ROUNDS.' rounds.']);
        }
        $ids = $this->ownQuestions($request, $job);

        $round = DB::transaction(function () use ($request, $job, $ids) {
            $round = new AssessmentRound($request->settings());
            $round->job_posting_id = $job->id;
            $round->position = (int) $job->rounds()->max('position') + 1;
            $round->save();
            $this->syncQuestions($round, $ids);

            return $round;
        });
        Audit::record(AuditAction::RoundSaved, $round, ['job_id' => $job->id, 'questions' => count($ids), 'new' => true]);

        return (new AssessmentRoundResource($round->load('questions')->loadCount('attempts')))->response()->setStatusCode(201);
    }

    public function update(RoundRequest $request, AssessmentRound $round): AssessmentRoundResource
    {
        Gate::authorize('manage', $round);
        $ids = $this->ownQuestions($request, $round->jobPosting);

        DB::transaction(function () use ($request, $round, $ids) {
            $round->fill($request->settings())->save();
            $this->syncQuestions($round, $ids);
        });
        Audit::record(AuditAction::RoundSaved, $round, ['job_id' => $round->job_posting_id, 'questions' => count($ids), 'new' => false]);

        return new AssessmentRoundResource($round->load('questions')->loadCount('attempts'));
    }

    /** Only a round nobody has been invited to can go; otherwise its invitations and answers would go with it. */
    public function destroy(AssessmentRound $round): Response
    {
        Gate::authorize('manage', $round);
        if ($round->attempts()->exists()) {
            throw ValidationException::withMessages(['round' => 'Applicants have been invited to this round, so it can’t be removed. You can still edit it.']);
        }

        $job = $round->jobPosting;
        DB::transaction(function () use ($round, $job) {
            $round->delete();
            $this->renumber($job, $job->rounds()->pluck('id')->all());
        });
        Audit::record(AuditAction::RoundDeleted, $round, ['job_id' => $job->id]);

        return response()->noContent();
    }

    /** Puts the rounds in the order given: every round of the job, once each. */
    public function reorder(Request $request, JobPosting $job): AnonymousResourceCollection
    {
        Gate::authorize('update', $job);
        $ids = array_map('intval', $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct'],
        ])['ids']);

        $existing = $job->rounds()->pluck('id')->all();
        if (count($ids) !== count($existing) || array_diff($ids, $existing) !== []) {
            throw ValidationException::withMessages(['ids' => 'List every round of this job once.']);
        }
        DB::transaction(fn () => $this->renumber($job, $ids));
        Audit::record(AuditAction::RoundSaved, $job, ['reordered' => count($ids)]);

        return $this->index($job);
    }

    /** @return list<int> the ids, checked to be in this job's organization's bank */
    private function ownQuestions(RoundRequest $request, JobPosting $job): array
    {
        $ids = $request->questionIds();
        $found = AssessmentQuestion::where('organization_id', $job->organization_id)->whereIn('id', $ids)->count();
        if ($found !== count($ids)) {
            throw ValidationException::withMessages(['question_ids' => 'Some of these questions aren’t in your question bank.']);
        }

        return $ids;
    }

    /** @param list<int> $ids */
    private function syncQuestions(AssessmentRound $round, array $ids): void
    {
        $round->questions()->sync(collect($ids)->mapWithKeys(fn (int $id, int $i) => [$id => ['position' => $i]])->all());
    }

    /** @param list<int> $ids */
    private function renumber(JobPosting $job, array $ids): void
    {
        foreach ($ids as $i => $id) {
            AssessmentRound::whereKey($id)->where('job_posting_id', $job->id)->update(['position' => $i + 1]);
        }
    }
}
