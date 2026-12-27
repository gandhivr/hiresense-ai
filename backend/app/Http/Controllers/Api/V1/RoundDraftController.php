<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Assessments\ApproveRoundDraft;
use App\Actions\Assessments\StartRoundDraft;
use App\Enums\AiGenerationKind;
use App\Enums\RoundType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assessments\QuestionRequest;
use App\Http\Resources\AiGenerationResource;
use App\Http\Resources\AssessmentRoundResource;
use App\Models\AiGeneration;
use App\Models\JobPosting;
use App\Services\Assessments\RoundPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 11: whole rounds drafted from a job's skills and duties. The hiring team reads the
 * questions, changes or removes some, and approves the round once. Until then no candidate can
 * meet any of them. Single questions are put aside with QuestionDraftController::update.
 */
class RoundDraftController extends Controller
{
    /** GET /recruiter/jobs/{job}/round-drafts — those waiting for a decision, in the order they were started. */
    public function index(JobPosting $job): AnonymousResourceCollection
    {
        Gate::authorize('update', $job);

        return AiGenerationResource::collection(AiGeneration::openRoundDrafts($job->id)->oldest('id')->get());
    }

    /** POST /recruiter/jobs/{job}/round-drafts — replaces an earlier draft of the same kind. */
    public function store(Request $request, JobPosting $job, StartRoundDraft $start): JsonResponse
    {
        Gate::authorize('update', $job);
        $validated = $request->validate([
            'type' => ['required', Rule::in([RoundType::Technical->value, RoundType::Interview->value])],
            'count' => ['nullable', 'integer', 'min:'.RoundPlan::MIN_QUESTIONS, 'max:'.($request->input('type') === RoundType::Interview->value ? 8 : RoundPlan::MAX_QUESTIONS)],
            'level' => ['nullable', Rule::in(['basic', 'intermediate', 'advanced'])],
        ]);
        $generation = $start->handle(
            $request->user(), $job, RoundType::from($validated['type']), isset($validated['count']) ? (int) $validated['count'] : null, $validated['level'] ?? null,
        );

        // Asking again while one is being written returns that one (200).
        return (new AiGenerationResource($generation->wasRecentlyCreated ? $generation->fresh() : $generation))
            ->response()
            ->setStatusCode($generation->wasRecentlyCreated ? 202 : 200);
    }

    /** PUT /recruiter/round-drafts/{generation}/questions/{index} — a person's own version of a drafted question. */
    public function updateQuestion(QuestionRequest $request, AiGeneration $generation, int $index): AiGenerationResource
    {
        $this->authorizeDraft($generation);

        return new AiGenerationResource(DB::transaction(function () use ($request, $generation, $index) {
            $draft = ApproveRoundDraft::lockOpen($generation);
            $question = $draft->content['questions'][$index] ?? null;
            if ($question === null) {
                throw ValidationException::withMessages(['draft' => 'There is no such question.']);
            }
            if (isset($question['question_id'])) {
                throw ValidationException::withMessages(['draft' => 'This question is from your question bank. Change it there.']);
            }
            $data = $request->safe()->only(['type', 'topic', 'body', 'marks', 'options', 'correct', 'key_points', 'code_language']);
            if ($draft->content['request']['type'] === RoundType::Interview->value && in_array($data['type'], ['single_choice', 'multiple_choice'], true)) {
                throw ValidationException::withMessages(['type' => 'An interview is answered in writing. Choose another type.']);
            }

            $questions = $draft->content['questions'];
            // The checks were about the old wording, so they go with it.
            $questions[$index] = [...array_fill_keys(array_keys($question), null), ...$data, 'about' => $question['about'], 'edited' => true];
            $draft->forceFill(['content' => ['questions' => $questions] + $draft->content])->save();

            return $draft;
        }));
    }

    /** POST /recruiter/round-drafts/{generation}/approve — the one click that makes it a round. */
    public function approve(Request $request, AiGeneration $generation, ApproveRoundDraft $approve): JsonResponse
    {
        $this->authorizeDraft($generation);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'monitored' => ['required', 'boolean'],
            'camera' => ['required', 'boolean'],
        ]);
        $round = $approve->handle($request->user(), $generation->jobPosting, $generation, [
            'title' => trim($validated['title']),
            'duration_minutes' => (int) $validated['duration_minutes'],
            'monitored' => (bool) $validated['monitored'],
            'camera' => $validated['monitored'] && $validated['camera'],
        ]);

        return (new AssessmentRoundResource($round->load('questions')->loadCount('attempts')))->response()->setStatusCode(201);
    }

    /** DELETE /recruiter/round-drafts/{generation} — throws the draft away, also while it is being written. */
    public function destroy(AiGeneration $generation): Response
    {
        $this->authorizeDraft($generation);
        if (isset($generation->content['approved_round_id'])) {
            throw ValidationException::withMessages(['draft' => 'This round has already been added.']);
        }
        $generation->delete();

        return response()->noContent();
    }

    private function authorizeDraft(AiGeneration $generation): void
    {
        Gate::authorize('manageDraft', $generation);
        abort_unless($generation->kind === AiGenerationKind::RoundDraft, 404);
    }
}
