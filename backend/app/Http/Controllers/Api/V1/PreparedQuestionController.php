<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ai\HandleDraft;
use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Enums\AuditAction;
use App\Enums\RoundType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assessments\QuestionRequest;
use App\Http\Resources\AiGenerationResource;
use App\Http\Resources\PreparedQuestionResource;
use App\Models\AiGeneration;
use App\Models\Application;
use App\Models\AssessmentRound;
use App\Models\PreparedQuestion;
use App\Services\Audit\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Phase 10d: the questions a hiring team prepares for one applicant's interview round. They are
 * asked after the round's own questions. An invitation copies the list, so changing it later
 * changes only the next invitation.
 */
class PreparedQuestionController extends Controller
{
    /** Everything the "Prepare interview" page needs. */
    public function index(Application $application, AssessmentRound $round): JsonResponse
    {
        $this->authorizeRound($application, $round);
        $application->loadMissing(['candidate:id,name', 'jobPosting:id,title,organization_id', 'analysis']);
        $pool = $round->questions()->count();
        $latest = $application->attempts()->where('assessment_round_id', $round->id)->reorder('try_number', 'desc')->first();
        $draft = AiGeneration::where('kind', AiGenerationKind::InterviewDraft)
            ->where('application_id', $application->id)
            ->where('assessment_round_id', $round->id)
            ->latest('id')
            ->first();

        return response()->json(['data' => [
            'candidate' => $application->candidate?->name,
            'job' => ['id' => $application->jobPosting->id, 'title' => $application->jobPosting->title],
            'round' => [
                'id' => $round->id,
                'title' => $round->title,
                'duration_minutes' => $round->duration_minutes,
                'common_questions' => $round->drawCount($pool), // asked of everyone, before the prepared ones
            ],
            'latest_attempt' => $latest?->displayStatus(),
            // Drafts start from the application's own frozen analysis.
            'can_draft' => $application->analysis?->status === AnalysisStatus::Completed,
            'max' => PreparedQuestion::MAX,
            'questions' => PreparedQuestionResource::collection($this->list($application, $round)->get()),
            'draft' => $draft ? new AiGenerationResource($draft) : null,
        ]]);
    }

    public function store(QuestionRequest $request, Application $application, AssessmentRound $round, HandleDraft $drafts): JsonResponse
    {
        $this->authorizeRound($application, $round);
        $attributes = $this->written($request);

        $question = DB::transaction(function () use ($request, $application, $round, $drafts, $attributes) {
            Application::whereKey($application->id)->lockForUpdate()->firstOrFail(); // two people adding at once
            if ($this->list($application, $round)->count() >= PreparedQuestion::MAX) {
                throw ValidationException::withMessages(['body' => 'You can prepare up to '.PreparedQuestion::MAX.' questions for an applicant. Remove one first.']);
            }
            $draft = $request->draftReference() === null ? null : $drafts->add(
                ...$request->draftReference(),
                kind: AiGenerationKind::InterviewDraft,
                link: ['application_id' => $application->id, 'assessment_round_id' => $round->id],
            );
            $question = new PreparedQuestion($attributes);
            $question->forceFill([
                'application_id' => $application->id,
                'assessment_round_id' => $round->id,
                'position' => (int) $this->list($application, $round)->max('position') + 1,
                'about' => $draft['about'] ?? null,
                'ai_drafted' => $draft !== null,
                'created_by' => $request->user()->id,
            ])->save();

            return $question;
        });
        $this->record($question, 'added');

        return (new PreparedQuestionResource($question))->response()->setStatusCode(201);
    }

    public function update(QuestionRequest $request, PreparedQuestion $question): PreparedQuestionResource
    {
        Gate::authorize('review', $question->application);
        $question->fill($this->written($request))->save();
        $this->record($question, 'edited');

        return new PreparedQuestionResource($question);
    }

    public function destroy(PreparedQuestion $question): Response
    {
        Gate::authorize('review', $question->application);
        $question->delete();
        $this->record($question, 'removed');

        return response()->noContent();
    }

    public function reorder(Request $request, Application $application, AssessmentRound $round): Response
    {
        $this->authorizeRound($application, $round);
        $ids = array_map('intval', $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer', 'distinct']])['ids']);
        $questions = $this->list($application, $round)->get()->keyBy('id');
        if (count($ids) !== $questions->count() || array_diff($ids, $questions->keys()->all()) !== []) {
            throw ValidationException::withMessages(['ids' => 'The list has changed. Refresh the page and try again.']);
        }
        DB::transaction(function () use ($ids, $questions) {
            foreach ($ids as $i => $id) {
                $questions[$id]->forceFill(['position' => $i + 1])->save();
            }
        });

        return response()->noContent();
    }

    /** The team may review this application, and the round is an interview round of its job. */
    private function authorizeRound(Application $application, AssessmentRound $round): void
    {
        Gate::authorize('review', $application);
        abort_unless($round->job_posting_id === $application->job_posting_id && $round->type === RoundType::Interview, 404);
    }

    private function list(Application $application, AssessmentRound $round)
    {
        return $application->preparedQuestions()->where('assessment_round_id', $round->id);
    }

    /** @return array<string, mixed> */
    private function written(QuestionRequest $request): array
    {
        $attributes = $request->questionAttributes();
        if ($attributes['type']->isChoice()) {
            throw ValidationException::withMessages(['type' => 'Interview questions are answered in writing. Choose a short answer, a long answer or code.']);
        }

        return $attributes;
    }

    private function record(PreparedQuestion $question, string $change): void
    {
        Audit::record(AuditAction::InterviewPrepared, $question, [
            'application_id' => $question->application_id,
            'change' => $change,
            'ai_drafted' => $question->ai_drafted,
        ]);
    }
}
