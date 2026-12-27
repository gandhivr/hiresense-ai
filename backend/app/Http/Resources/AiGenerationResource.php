<?php

namespace App\Http\Resources;

use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Models\AiGeneration;
use App\Models\InterviewQuestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AiGeneration */
class AiGenerationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $done = $this->status === AnalysisStatus::Completed;
        $content = $this->content ?? [];
        $dismissed = $this->dismissed ?? [];

        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'job_title' => $this->job_title,
            'analysis_id' => $this->analysis_run_id,
            'application_id' => $this->application_id,
            'assessment_id' => $this->assessment_attempt_id,
            'job_id' => $this->job_posting_id,
            // Who wrote it, shown next to the text: AI-written content is always labelled.
            'model' => $done ? [
                'provider' => $this->provider,
                'name' => $this->model,
                'prompt_version' => $this->prompt_version,
                'runs_locally' => $this->provider === 'ollama',
            ] : null,
            'error_message' => $this->error_message,
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'questions_count' => $this->whenCounted('questions'),
            'practiced_count' => $this->whenCounted('practiced'),
            'questions' => $this->whenLoaded('questions', fn () => $this->questions->map(fn (InterviewQuestion $q) => [
                'id' => $q->id,
                'category' => $q->category,
                'focus_type' => $q->focus_type,
                'focus' => $q->focus,
                'question' => $q->question,
                'why' => $q->why,
                'strong_answer' => $q->strong_answer ?? [],
                'practiced' => $q->practiced_at !== null,
            ])->values()),
            'suggestions' => $this->when(
                $done && $this->kind === AiGenerationKind::ResumeSuggestions,
                fn () => collect($content['suggestions'] ?? [])->map(fn ($s, $i) => $s + [
                    'index' => $i,
                    'dismissed' => in_array($i, $dismissed, true),
                ])->values(),
            ),
            'summary' => $this->when(
                $done && $this->kind === AiGenerationKind::RecruiterSummary,
                fn () => [
                    'text' => $content['summary'] ?? '',
                    'strengths' => $content['strengths'] ?? [],
                    'gaps' => $content['gaps'] ?? [],
                    'to_check' => $content['to_check'] ?? [],
                ],
            ),
            // While it runs too: suggestions arrive one answer at a time.
            'mark_suggestions' => $this->when($this->kind === AiGenerationKind::AnswerMarks, fn () => [
                'total' => count($content['positions'] ?? []),
                'items' => $content['items'] ?? [],
            ]),
            'assessment_summary' => $this->when($done && $this->kind === AiGenerationKind::AssessmentSummary, fn () => [
                'overview' => $content['overview'] ?? '',
                'went_well' => $content['went_well'] ?? [],
                'missed' => $content['missed'] ?? [],
                'to_ask' => $content['to_ask'] ?? [],
                'marks_awarded' => $content['marks_awarded'] ?? null,
            ]),
            // Questions to review, in the shape the question form takes. None is used until a person adds it.
            'drafts' => $this->when($this->kind->isDraft(), fn () => [
                'request' => $content['request'] ?? null,
                'questions' => collect($content['questions'] ?? [])->map(fn ($q, $i) => [
                    ...$q,
                    // Always lists: a written question has no options, and a choice question no key points.
                    'options' => $q['options'] ?? [],
                    'correct' => $q['correct'] ?? [],
                    'key_points' => $q['key_points'] ?? [],
                    'source' => $q['source'] ?? null,
                    'question_id' => $q['question_id'] ?? null, // already in the bank
                    'edited' => $q['edited'] ?? false,
                    'index' => $i,
                    'state' => match (true) {
                        in_array($i, $content['added'] ?? [], true) => 'added',
                        in_array($i, $dismissed, true) => 'dismissed',
                        default => 'new',
                    },
                ])->values(),
            ]),
            // How far a drafted round is; its questions arrive in parts.
            'round' => $this->when($this->kind === AiGenerationKind::RoundDraft, fn () => [
                'type' => $content['request']['type'],
                'wanted' => $content['request']['count'],
                'parts_done' => $content['done'],
                'parts' => count($content['steps']),
            ]),
            // Items the model wrote that failed the fact checks and were left out.
            'dropped' => $this->when($done && ! in_array($this->kind, [AiGenerationKind::InterviewQuestions, AiGenerationKind::AnswerMarks], true), fn () => (int) ($content['dropped'] ?? 0)),
        ];
    }
}
