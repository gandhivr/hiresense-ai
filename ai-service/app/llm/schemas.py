"""Request/response models for the language-model endpoints (/internal/v1/llm/*)."""

from __future__ import annotations

from typing import Literal

from pydantic import Field

from app.schemas import Evidence, ResumeEducation, _Model


class WriterStatus(_Model):
    enabled: bool
    provider: str | None
    model: str | None
    ready: bool
    message: str


class LLMStatus(WriterStatus):
    # Who writes test questions. The same model, unless Gemini has a key.
    question_writer: WriterStatus
    source_check: bool  # drafted answers are compared with official documentation


class LLMMeta(_Model):
    provider: str
    model: str
    prompt_version: str
    generated_at: str  # ISO 8601, UTC
    dropped: int = 0  # items the model returned that failed the fact checks and were left out


class LLMJob(_Model):
    title: str | None = Field(default=None, max_length=160)
    required_skills: list[str] = Field(default_factory=list, max_length=60)
    preferred_skills: list[str] = Field(default_factory=list, max_length=60)
    # Omit to have them read from `description`.
    responsibilities: list[str] | None = Field(default=None, max_length=40)
    description: str | None = Field(default=None, max_length=20000)


# ------------------------------------------------------------------------- interview questions


class SkillGap(_Model):
    skill: str = Field(max_length=100)
    status: Literal["missing", "weak", "unclear"]


class InterviewQuestionsRequest(_Model):
    job: LLMJob
    evidenced_skills: list[str] = Field(default_factory=list, max_length=60)
    gaps: list[SkillGap] = Field(default_factory=list, max_length=60)


class InterviewQuestion(_Model):
    category: Literal["technical", "behavioural", "scenario"]
    focus_type: Literal["skill", "responsibility", "general"]
    focus: str | None  # the skill name or the responsibility text
    question: str
    why: str
    strong_answer: list[str]


class InterviewQuestionsResponse(_Model):
    meta: LLMMeta
    questions: list[InterviewQuestion]


# ------------------------------------------------------------------------- resume suggestions


class ResumeLine(_Model):
    text: str = Field(min_length=1, max_length=600)
    section: str = Field(max_length=30)


class ResumeSuggestionsRequest(_Model):
    job: LLMJob
    # Experience, project and summary lines. The resume header (name, contacts) is never sent.
    lines: list[ResumeLine] = Field(max_length=60)
    listed_only: list[str] = Field(default_factory=list, max_length=60)


class Suggestion(_Model):
    original: str
    section: str
    rewrite: str
    why: str


class ResumeSuggestionsResponse(_Model):
    meta: LLMMeta
    suggestions: list[Suggestion]


# ------------------------------------------------------------------------- recruiter summary


class SummaryFinding(_Model):
    skill: str = Field(max_length=100)
    requirement: Literal["required", "preferred"]
    status: Literal["matched", "weak", "missing", "unclear"]
    evidence: list[Evidence] = Field(default_factory=list, max_length=5)


class RecruiterSummaryRequest(_Model):
    job: LLMJob
    findings: list[SummaryFinding] = Field(max_length=120)
    education: ResumeEducation | None = None


class SummaryStrength(_Model):
    skill: str
    point: str
    evidence: Evidence  # one of the quotes that was passed in, never text the model wrote


class SummaryGap(_Model):
    skill: str
    status: Literal["missing", "weak", "unclear"]
    point: str


class RecruiterSummaryResponse(_Model):
    meta: LLMMeta
    summary: str
    strengths: list[SummaryStrength]
    gaps: list[SummaryGap]
    to_check: list[str]  # what the evidence can't settle; worth asking in an interview


# ------------------------------------------------------------------- suggested marks for one answer


class MarkingPoint(_Model):
    text: str = Field(min_length=1, max_length=300)
    marks: float = Field(gt=0, le=100)


class MarkAnswerRequest(_Model):
    question: str = Field(min_length=1, max_length=5000)
    type: Literal["short_text", "long_text", "code"]
    code_language: str | None = Field(default=None, max_length=40)
    key_points: list[MarkingPoint] = Field(min_length=1, max_length=10)
    answer: str = Field(max_length=20000)


class MarkedPoint(_Model):
    text: str
    max: float
    marks: float  # worked out by code from the verdict, in halves
    # unclear: the model said it is covered but showed nothing for it, or contradicted itself
    verdict: Literal["covered", "partly", "not_covered", "unclear"]
    quote: str | None  # a part of the candidate's answer, never text the model wrote
    note: str


class MarkAnswerResponse(_Model):
    meta: LLMMeta
    points: list[MarkedPoint]
    marks: float  # the points' marks added up by code: a suggestion for a person to accept or change
    hidden_parts: int = 0  # parts of the answer that looked like instructions to an AI, so the model didn't see them


# ----------------------------------------------------------------------------- notes on an attempt


class SummaryQuestion(_Model):
    number: int = Field(ge=1, le=99)
    type: Literal["single_choice", "multiple_choice", "short_text", "long_text", "code"]
    topic: str | None = Field(default=None, max_length=80)
    body: str = Field(min_length=1, max_length=5000)
    marks: float = Field(gt=0, le=100)
    awarded: float = Field(ge=0, le=100)
    # The key points, or the right options' text.
    expected: list[str] = Field(default_factory=list, max_length=10)
    answer: str = Field(default="", max_length=20000)  # what they wrote, or the chosen options' text
    # Key points the answer missed, when the hiring team's mark agrees with a suggestion that named them.
    not_covered: list[str] = Field(default_factory=list, max_length=10)
    partly: list[str] = Field(default_factory=list, max_length=10)


class AssessmentSummaryRequest(_Model):
    job_title: str | None = Field(default=None, max_length=160)
    round_title: str = Field(max_length=160)
    questions: list[SummaryQuestion] = Field(min_length=1, max_length=60)


class AssessmentNote(_Model):
    number: int  # the question it is about
    point: str


class AssessmentSummaryResponse(_Model):
    meta: LLMMeta
    overview: str  # written by code from the marks
    went_well: list[AssessmentNote]
    missed: list[AssessmentNote]  # every question without full marks, written by code
    to_ask: list[str]


# -------------------------------------------------------- drafted questions, for a person to approve


class InterviewDraftRequest(_Model):
    job: LLMJob
    # Experience, project, summary and achievement lines. The resume header (name, contacts) is never sent.
    lines: list[ResumeLine] = Field(default_factory=list, max_length=60)
    evidenced_skills: list[str] = Field(default_factory=list, max_length=60)
    gaps: list[SkillGap] = Field(default_factory=list, max_length=60)
    avoid: list[str] = Field(default_factory=list, max_length=60)  # questions this applicant already gets
    used: list[str] = Field(default_factory=list, max_length=60)  # what those are about (DraftBasis.text), so new ones are about something else
    count: int = Field(default=5, ge=1, le=8)


class DraftBasis(_Model):
    """What a question is about: chosen by code, never written by the model."""

    kind: Literal["resume", "gap", "responsibility", "skill"]  # skill: one the job asks for, with no resume involved
    text: str  # the resume line, the skill or the duty, as it was passed in


class DraftedInterviewQuestion(_Model):
    type: Literal["long_text"]
    topic: str
    body: str
    key_points: list[MarkingPoint]  # a mark each
    about: DraftBasis


class InterviewDraftResponse(_Model):
    meta: LLMMeta
    questions: list[DraftedInterviewQuestion]


class JobInterviewRequest(_Model):
    """Interview questions for everyone who applies. There is no field for a resume, on purpose."""

    job: LLMJob
    avoid: list[str] = Field(default_factory=list, max_length=60)
    used: list[str] = Field(default_factory=list, max_length=60)  # duties and skills already asked about
    count: int = Field(default=5, ge=1, le=8)


class QuestionDraftsRequest(_Model):
    topic: str = Field(min_length=2, max_length=80)
    type: Literal["single_choice", "short_text", "long_text", "code"]
    level: Literal["basic", "intermediate", "advanced"] = "intermediate"
    code_language: str | None = Field(default=None, max_length=30)
    avoid: list[str] = Field(default_factory=list, max_length=60)  # questions already in the bank
    count: int = Field(default=3, ge=1, le=5)
    # Leave out answers that fail a check, compare the rest with documentation, and write replacements once.
    verify: bool = False


class SourceCheck(_Model):
    """What official documentation says about an answer. `quote` is in the page: code looked for it."""

    # no_documentation: no page is listed for the topic, or it is a code task. not_checked: the check itself failed.
    result: Literal["supported", "contradicted", "not_found", "no_documentation", "not_checked"]
    source: str | None = None
    title: str | None = None
    url: str | None = None
    quote: str | None = None


class DraftedQuestion(_Model):
    type: Literal["single_choice", "short_text", "long_text", "code"]
    topic: str
    body: str
    marks: int
    options: list[str] | None = None  # choice only, already shuffled
    correct_option: int | None = None  # index into options
    key_points: list[MarkingPoint] | None = None  # written and code only
    code_language: str | None = None
    reason: str | None = None  # why the model says the right option is right, for the person checking it
    # Choice only: whether the model picked the same option when it answered without the key. Not proof.
    checked: Literal["agreed", "disagreed", "not_checked"] | None = None
    source: SourceCheck | None = None  # only when the request asked to verify


class QuestionDraftsResponse(_Model):
    meta: LLMMeta
    questions: list[DraftedQuestion]
