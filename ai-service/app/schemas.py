"""Request/response models for the internal API. Laravel is the only client."""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, ConfigDict, Field

Level = Literal["diploma", "bachelor", "master", "phd"]
Strength = Literal["strong", "weak"]


class _Model(BaseModel):
    model_config = ConfigDict(extra="ignore")


class ErrorBody(_Model):
    code: str
    message: str


# ---------------------------------------------------------------------------------- resume


class Evidence(_Model):
    text: str = Field(max_length=1000)
    section: str = Field(max_length=30)
    page: int | None = None


class ResumeSkill(_Model):
    name: str = Field(min_length=1, max_length=100)
    category: str | None = None
    strength: Strength
    mentions: int = 1
    # "candidate": added by the candidate while reviewing; there may be no evidence in the text.
    source: Literal["extracted", "candidate"] = "extracted"
    evidence: list[Evidence] = Field(default_factory=list, max_length=10)


class ResumeItem(_Model):
    text: str
    page: int


class ResumeSection(_Model):
    type: str
    heading: str | None
    page: int
    text: str  # items joined by newlines; what Laravel stores in resume_sections.extracted_text
    items: list[ResumeItem]


class ResumeEducation(_Model):
    highest_level: Level | None = None
    certifications: list[str] = Field(default_factory=list, max_length=30)


class ParseResumeResponse(_Model):
    parser_version: str
    taxonomy_version: str
    page_count: int
    sections: list[ResumeSection]
    skills: list[ResumeSkill]
    education: ResumeEducation
    warnings: list[str]


# ---------------------------------------------------------------------------------- job


class ParseJobRequest(_Model):
    title: str | None = Field(default=None, max_length=160)
    description: str = Field(min_length=1, max_length=20000)


class JobSkillOut(_Model):
    name: str
    source: str  # the sentence it came from


class EducationRequirement(_Model):
    level: Level | None = None
    equivalent_experience_ok: bool = False
    certifications: list[str] = Field(default_factory=list, max_length=20)
    # True: any one of the certifications is enough ("a CKA or AWS certification").
    certifications_any_of: bool = True
    text: str | None = Field(default=None, max_length=500)


class ParseJobResponse(_Model):
    parser_version: str
    taxonomy_version: str
    title: str | None
    required_skills: list[JobSkillOut]
    preferred_skills: list[JobSkillOut]
    # Either/or groups of skill names ("Django or FastAPI"); each group counts as one requirement.
    alternatives: list[list[str]]
    experience_min_years: int | None
    responsibilities: list[str]
    education_requirement: EducationRequirement | None


# ---------------------------------------------------------------------------------- match


class MatchSection(_Model):
    type: str = Field(max_length=30)
    text: str = Field(max_length=60000)
    page: int | None = None


class MatchResume(_Model):
    skills: list[ResumeSkill] = Field(default_factory=list, max_length=500)
    sections: list[MatchSection] = Field(default_factory=list, max_length=60)
    education: ResumeEducation | None = None


class MatchJob(_Model):
    required_skills: list[str] = Field(default_factory=list, max_length=60)
    preferred_skills: list[str] = Field(default_factory=list, max_length=60)
    # Either/or groups among the skills above, e.g. [["Django", "FastAPI"]]: the best one counts, once.
    # Omit to have them read from `description`; only groups whose skills are all listed above apply.
    alternatives: list[list[str]] | None = Field(default=None, max_length=30)
    # Omit to have them read from `description`.
    responsibilities: list[str] | None = Field(default=None, max_length=60)
    education_requirement: EducationRequirement | None = None
    description: str | None = Field(default=None, max_length=20000)


class MatchRequest(_Model):
    resume: MatchResume
    job: MatchJob


class Finding(_Model):
    skill: str
    requirement: Literal["required", "preferred"]
    status: Literal["matched", "weak", "missing", "unclear"]
    recognized: bool
    via: str | None = None  # "Shown through PostgreSQL" for implied skills
    alternatives: list[str] = Field(default_factory=list)  # the other skills of an either/or requirement
    evidence: list[Evidence]
    note: str


class BreakdownItem(_Model):
    signal: Literal["required_skills", "preferred_skills", "relevant_experience", "education"]
    label: str
    weight: float  # nominal weight from the scoring version
    applied_weight: float  # after spreading the weight of signals that don't apply
    included: bool
    value: float | None  # 0..1
    points: float  # contribution to the 0..100 score
    max_points: float
    detail: str


class RelevancePair(_Model):
    responsibility: str
    resume_line: str
    section: str
    similarity: float


class MatchResponse(_Model):
    score: int | None
    score_label: str
    score_version: str
    taxonomy_version: str
    breakdown: list[BreakdownItem]
    findings: list[Finding]
    relevance_pairs: list[RelevancePair]
    notes: list[str]
