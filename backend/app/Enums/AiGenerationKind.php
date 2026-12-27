<?php

namespace App\Enums;

enum AiGenerationKind: string
{
    case InterviewQuestions = 'interview_questions';
    case ResumeSuggestions = 'resume_suggestions';
    case RecruiterSummary = 'recruiter_summary';
    case AnswerMarks = 'answer_marks';
    case AssessmentSummary = 'assessment_summary';
    case InterviewDraft = 'interview_draft';
    case QuestionDrafts = 'question_drafts';
    case RoundDraft = 'round_draft';

    /** The AI service endpoint that writes it. */
    public function endpoint(): string
    {
        return match ($this) {
            self::InterviewQuestions => '/internal/v1/llm/interview-questions',
            self::ResumeSuggestions => '/internal/v1/llm/resume-suggestions',
            self::RecruiterSummary => '/internal/v1/llm/recruiter-summary',
            self::AnswerMarks => '/internal/v1/llm/mark-answer', // called once per answer
            self::AssessmentSummary => '/internal/v1/llm/assessment-summary',
            self::InterviewDraft => '/internal/v1/llm/draft-interview',
            self::QuestionDrafts => '/internal/v1/llm/draft-questions',
            self::RoundDraft => '/internal/v1/llm/draft-questions', // once per part; an interview has its own (WriteRoundDraft)
        };
    }

    /** Written for the candidate (theirs to keep or delete), or for the hiring team. */
    public function forCandidate(): bool
    {
        return in_array($this, [self::InterviewQuestions, self::ResumeSuggestions], true);
    }

    /** Questions a person on the hiring team decides about, one by one or as a whole round. */
    public function isDraft(): bool
    {
        return in_array($this, [self::InterviewDraft, self::QuestionDrafts, self::RoundDraft], true);
    }

    /**
     * Whether the model for test questions writes it (AI_GEMINI_API_KEY, docs/ai-service.md). That
     * may be a model outside this server, so nothing that is about a person belongs here.
     */
    public function usesQuestionWriter(): bool
    {
        return in_array($this, [self::QuestionDrafts, self::RoundDraft], true);
    }

    /** Whether two people asking for the same thing each get their own. */
    public function isPersonal(): bool
    {
        return $this->forCandidate() || $this === self::QuestionDrafts;
    }
}
