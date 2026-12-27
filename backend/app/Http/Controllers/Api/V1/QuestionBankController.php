<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ai\HandleDraft;
use App\Enums\AiGenerationKind;
use App\Enums\AuditAction;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assessments\QuestionRequest;
use App\Http\Resources\AssessmentQuestionResource;
use App\Models\AssessmentQuestion;
use App\Models\Organization;
use App\Services\Audit\Audit;
use App\Support\SampleQuestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The organization's question bank (Phase 10). Changing or deleting a question never changes
 * an attempt: attempts keep their own copy of the questions they served.
 */
class QuestionBankController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $org = $this->organization($request);
        $validated = $request->validate([
            'type' => ['nullable', Rule::enum(QuestionType::class)],
            'topic' => ['nullable', 'string', 'max:80'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $questions = $org->questions()
            ->withCount('rounds')
            ->when($validated['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($validated['topic'] ?? null, fn ($q, $topic) => $q->where('topic', $topic))
            ->when($validated['q'] ?? null, fn ($q, $term) => $q->where('body', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderBy('topic')
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 25)
            ->withQueryString();

        return AssessmentQuestionResource::collection($questions)->additional(['meta' => [
            'topics' => $org->questions()->whereNotNull('topic')->distinct()->orderBy('topic')->pluck('topic'),
            'bank_size' => $org->questions()->count(),
        ]]);
    }

    public function store(QuestionRequest $request, HandleDraft $drafts): JsonResponse
    {
        $org = $this->organization($request);
        $draft = $request->draftReference();
        $question = DB::transaction(function () use ($request, $org, $draft, $drafts) {
            if ($draft !== null) {
                $drafts->add(...$draft, kind: AiGenerationKind::QuestionDrafts, link: ['organization_id' => $org->id, 'user_id' => $request->user()->id]);
            }

            return $this->create($org, $request->questionAttributes(), $request->user()->id);
        });
        Audit::record(AuditAction::QuestionSaved, $question, ['type' => $question->type->value, 'new' => true, 'ai_drafted' => $draft !== null]);

        return (new AssessmentQuestionResource($question->loadCount('rounds')))->response()->setStatusCode(201);
    }

    public function update(QuestionRequest $request, AssessmentQuestion $question): AssessmentQuestionResource
    {
        Gate::authorize('manage', $question);
        $question->fill($request->questionAttributes())->save();
        Audit::record(AuditAction::QuestionSaved, $question, ['type' => $question->type->value, 'new' => false]);

        return new AssessmentQuestionResource($question->loadCount('rounds'));
    }

    /** Removes it from the bank and from the rounds that draw from it. Attempts keep their copy. */
    public function destroy(AssessmentQuestion $question): Response
    {
        Gate::authorize('manage', $question);
        $rounds = $question->rounds()->count();
        $question->delete();
        Audit::record(AuditAction::QuestionDeleted, $question, ['type' => $question->type->value, 'rounds' => $rounds]);

        return response()->noContent();
    }

    /** Adds the starter questions to an empty bank, so a team can try assessments straight away. */
    public function samples(Request $request): JsonResponse
    {
        $org = $this->organization($request);
        if ($org->questions()->exists()) {
            throw ValidationException::withMessages(['samples' => 'Sample questions can only be added to an empty question bank.']);
        }

        $userId = $request->user()->id;
        $created = DB::transaction(fn () => collect(SampleQuestions::all())
            ->map(fn (array $sample) => $this->create($org, QuestionRequest::validateInput($sample), $userId)));
        Audit::record(AuditAction::QuestionSaved, null, ['samples' => $created->count()]);

        return response()->json(['data' => ['added' => $created->count()]], 201);
    }

    /** @param array<string, mixed> $attributes */
    private function create(Organization $org, array $attributes, int $userId): AssessmentQuestion
    {
        $question = new AssessmentQuestion($attributes);
        $question->organization_id = $org->id;
        $question->created_by = $userId;
        $question->save();

        return $question;
    }

    private function organization(Request $request): Organization
    {
        $org = $request->user()->organization();
        abort_if($org === null, 403, 'Join an organization to build a question bank.');

        return $org;
    }
}
