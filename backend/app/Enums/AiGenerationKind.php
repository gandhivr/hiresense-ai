<?php

namespace App\Enums;

enum AiGenerationKind: string
{
    case InterviewQuestions = 'interview_questions';
    case ResumeSuggestions = 'resume_suggestions';
    case RecruiterSummary = 'recruiter_summary';
    case AnswerMarks = 'answer_marks';
    case AssessmentSummary = 'assessment_summary';

    /** The AI service endpoint that writes it. */
    public function endpoint(): string
    {
        return match ($this) {
            self::InterviewQuestions => '/internal/v1/llm/interview-questions',
            self::ResumeSuggestions => '/internal/v1/llm/resume-suggestions',
            self::RecruiterSummary => '/internal/v1/llm/recruiter-summary',
            self::AnswerMarks => '/internal/v1/llm/mark-answer', // called once per answer
            self::AssessmentSummary => '/internal/v1/llm/assessment-summary',
        };
    }

    /** Written for the candidate (theirs to keep or delete), or for the hiring team. */
    public function forCandidate(): bool
    {
        return in_array($this, [self::InterviewQuestions, self::ResumeSuggestions], true);
    }
}
