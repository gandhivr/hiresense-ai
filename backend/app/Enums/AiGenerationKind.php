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
        };
    }

    /** Written for the candidate (theirs to keep or delete), or for the hiring team. */
    public function forCandidate(): bool
    {
        return in_array($this, [self::InterviewQuestions, self::ResumeSuggestions], true);
    }

    /** Questions for a person on the hiring team to add or dismiss, one by one. */
    public function isDraft(): bool
    {
        return in_array($this, [self::InterviewDraft, self::QuestionDrafts], true);
    }

    /** Whether two people asking for the same thing each get their own. */
    public function isPersonal(): bool
    {
        return $this->forCandidate() || $this === self::QuestionDrafts;
    }
}
