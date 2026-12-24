"""Request/response models for the language-model endpoints (/internal/v1/llm/*)."""

from __future__ import annotations

from typing import Literal

from pydantic import Field

from app.schemas import Evidence, ResumeEducation, _Model


class LLMStatus(_Model):
    enabled: bool
    provider: str | None
    model: str | None
    ready: bool
    message: str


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
