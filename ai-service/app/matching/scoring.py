"""Scoring v1: deterministic and explainable (PLAN.md §6).

    required  = credit for required skills  / number of required skills   weight 0.50
    preferred = credit for preferred skills / number of preferred skills  weight 0.20
    relevance = top-3 TF-IDF similarity, responsibilities vs experience  weight 0.20
    education = degree level / certifications, only if the job asks       weight 0.10

A skill earns full credit only with evidence from experience, projects or certifications, and half
credit when it is only listed (Skills section, summary) or added by the candidate. An either/or
requirement ("Django or FastAPI") counts once, with the credit of its best skill. Signals that
don't apply (no preferred skills, no education requirement...) are left out and their weight is
spread over the others. The result is an estimate for a person to read, never a pass/fail.
"""

from __future__ import annotations

import re
from dataclasses import dataclass

from app.matching.relevance import relevance
from app.parsing import education as edu
from app.parsing.job import parse_job_text
from app.schemas import (
    BreakdownItem,
    EducationRequirement,
    Evidence,
    Finding,
    MatchRequest,
    MatchResponse,
    RelevancePair,
    ResumeSkill,
)
from app.skills import Taxonomy
from app.text import snippet

STRONG_SECTIONS = {"experience", "projects", "certifications"}


@dataclass(frozen=True)
class ScoringConfig:
    weights: dict[str, float]
    weak_credit: float  # share of credit for a listed-but-not-shown skill
    relevance_full_at: float  # mean cosine similarity that counts as fully relevant


VERSIONS: dict[str, ScoringConfig] = {
    "v1": ScoringConfig(
        weights={"required_skills": 0.5, "preferred_skills": 0.2, "relevant_experience": 0.2, "education": 0.1},
        weak_credit=0.5,
        relevance_full_at=0.45,
    ),
}

_LABELS = {
    "required_skills": "Required skills",
    "preferred_skills": "Preferred skills",
    "relevant_experience": "Relevant experience",
    "education": "Education",
}
_CREDIT = {"matched": 1.0, "missing": 0.0, "unclear": 0.0}


def _plural(n: int, word: str) -> str:
    return f"{n} {word}{'' if n == 1 else 's'}"


class _ResumeView:
    """Lookups over the (possibly candidate-corrected) resume."""

    def __init__(self, req: MatchRequest, taxonomy: Taxonomy):
        self.taxonomy = taxonomy
        self.skills: dict[str, ResumeSkill] = {}
        for s in req.resume.skills:
            canonical = taxonomy.resolve(s.name)
            key = (canonical.name if canonical else s.name).lower()
            current = self.skills.get(key)
            if current is None or (current.strength == "weak" and s.strength == "strong"):
                self.skills[key] = s
        self.lines: list[tuple[str, str, int | None]] = [
            (line.strip(), sec.type, sec.page)
            for sec in req.resume.sections
            for line in sec.text.splitlines()
            if line.strip()
        ]

    def direct(self, canonical: str) -> ResumeSkill | None:
        return self.skills.get(canonical.lower())

    def implied(self, canonical: str) -> ResumeSkill | None:
        best: ResumeSkill | None = None
        for s in self.skills.values():
            if canonical.lower() in self.taxonomy.implied_by(s.name) and s.source == "extracted":
                if best is None or (best.strength == "weak" and s.strength == "strong"):
                    best = s
        return best

    def literal(self, phrase: str) -> tuple[str, Evidence] | None:
        """Search the resume text for an unrecognised requirement, word for word."""
        pattern = re.compile(rf"(?<![\w+#]){re.escape(phrase)}(?![\w+#])", re.I)
        found: tuple[str, Evidence] | None = None
        for text, section, page in self.lines:
            m = pattern.search(text)
            if not m:
                continue
            strength = "strong" if section in STRONG_SECTIONS else "weak"
            ev = Evidence(text=snippet(text, m.start(), m.end()), section=section, page=page)
            if strength == "strong":
                return strength, ev
            found = found or (strength, ev)
        return found


_WHERE = {"experience": "work experience", "projects": "projects", "certifications": "a certification"}


def _shown_in(evidence: list[Evidence]) -> str:
    """'Shown in work experience.' - named after where the best evidence actually is."""
    section = evidence[0].section if evidence else None
    return f"Shown in {_WHERE[section]}." if section in _WHERE else "Shown in a sentence describing work."


def _finding(name: str, kind: str, view: _ResumeView) -> Finding:
    canonical = view.taxonomy.resolve(name)
    if canonical is None:
        hit = view.literal(name.strip())
        if hit:
            strength, ev = hit
            return Finding(
                skill=name, requirement=kind, status="matched" if strength == "strong" else "weak", recognized=False,
                evidence=[ev],
                note="Found word for word in the resume." if strength == "strong" else "Found word for word, but only in a list or summary.",
            )
        return Finding(
            skill=name, requirement=kind, status="unclear", recognized=False, evidence=[],
            note="Not a skill HireSense recognises, and the exact words aren't in the resume. Worth checking by hand.",
        )

    direct = view.direct(canonical.name)
    via = view.implied(canonical.name)
    # "SQL" only listed, but "Wrote PostgreSQL reports" in experience: the stronger evidence wins.
    if direct is not None and direct.strength == "weak" and via is not None and via.strength == "strong":
        direct = None
    if direct is not None:
        if direct.source == "candidate" and not direct.evidence:
            return Finding(
                skill=canonical.name, requirement=kind, status="weak", recognized=True, evidence=[],
                note="Added by the candidate during review; not found in the resume text.",
            )
        strong = direct.strength == "strong"
        return Finding(
            skill=canonical.name, requirement=kind, status="matched" if strong else "weak", recognized=True,
            evidence=direct.evidence[:2],
            note=_shown_in(direct.evidence) if strong else "Listed in the resume, but not shown in experience or projects.",
        )

    if via is not None:
        strong = via.strength == "strong"
        return Finding(
            skill=canonical.name, requirement=kind, status="matched" if strong else "weak", recognized=True,
            via=via.name, evidence=via.evidence[:1],
            note=f"Shown through {via.name}." if strong else f"Implied by {via.name}, which is only listed.",
        )

    return Finding(
        skill=canonical.name, requirement=kind, status="missing", recognized=True, evidence=[],
        note="Not found in the resume.",
    )


def _credit(f: Finding, cfg: ScoringConfig) -> float:
    return cfg.weak_credit if f.status == "weak" else _CREDIT[f.status]


def _apply_alternatives(findings: list[Finding], alternatives: list[list[str]], taxonomy: Taxonomy,
                        cfg: ScoringConfig) -> list[list[Finding]]:
    """Link the findings of each either/or group; returns the groups that apply."""
    by_skill = {f.skill.lower(): f for f in findings}
    used: set[int] = set()
    groups: list[list[Finding]] = []
    for names in alternatives:
        members: list[Finding] = []
        for name in names:
            canonical = taxonomy.resolve(name)
            f = by_skill.get((canonical.name if canonical else " ".join(name.split())).lower())
            if f is not None and id(f) not in used and f not in members:
                members.append(f)
        if len(members) < 2 or len({m.requirement for m in members}) != 1:
            continue
        used.update(id(m) for m in members)
        groups.append(members)
        best = max(members, key=lambda f: _credit(f, cfg))
        for m in members:
            m.alternatives = [o.skill for o in members if o is not m]
            if m.status in ("missing", "unclear") and best.status in ("matched", "weak"):
                shown = "shows" if best.status == "matched" else "lists"
                m.note = f"Not found, but the job accepts {best.skill} instead, which the resume {shown}."
    return groups


def _skill_signal(findings: list[Finding], groups: list[list[Finding]], cfg: ScoringConfig) -> tuple[float, str] | None:
    if not findings:
        return None
    ids = {id(f) for f in findings}
    units: list[Finding] = []  # one finding per requirement: the best of each either/or group
    grouped: set[int] = set()
    choices = 0
    for members in groups:
        if id(members[0]) in ids:
            units.append(max(members, key=lambda f: _credit(f, cfg)))
            grouped.update(id(m) for m in members)
            choices += 1
    units += [f for f in findings if id(f) not in grouped]

    credit = sum(_credit(f, cfg) for f in units)
    matched = sum(f.status == "matched" for f in units)
    weak = sum(f.status == "weak" for f in units)
    detail = f"{matched} of {len(units)} shown with evidence"
    if weak:
        detail += f", {weak} only listed (half credit)"
    if choices:
        detail += f"; {_plural(choices, 'either/or requirement')} counted once"
    return credit / len(units), detail


def _education_signal(req: EducationRequirement | None, view: _ResumeView, resume_level: str | None,
                      certs: list[str]) -> tuple[float, str] | None:
    if req is None or (req.level is None and not req.certifications):
        return None
    parts: list[float] = []
    details: list[str] = []
    if req.level:
        if resume_level and edu.LEVELS[resume_level] >= edu.LEVELS[req.level]:
            parts.append(1.0)
            details.append(f"asks for {req.level}, resume shows {resume_level}")
        elif resume_level:
            parts.append(0.5)
            details.append(f"asks for {req.level}, resume shows {resume_level}")
        else:
            parts.append(0.5 if req.equivalent_experience_ok else 0.0)
            details.append(
                f"asks for {req.level}" + (" or equivalent experience" if req.equivalent_experience_ok else "")
                + "; no degree found in the resume"
            )
    if req.certifications:
        cert_text = "\n".join(certs)
        have = {h.skill.name.lower() for h in view.taxonomy.find(cert_text, technical_context=True)}
        found = [c for c in req.certifications if c.lower() in have]
        if req.certifications_any_of and len(req.certifications) > 1:
            parts.append(1.0 if found else 0.0)
            details.append(
                f"any one of {', '.join(req.certifications)} certification accepted; "
                + (f"{found[0]} found" if found else "none found")
            )
        else:
            parts.append(len(found) / len(req.certifications))
            details.append(f"{len(found)} of {_plural(len(req.certifications), 'certification')} found")
    detail = "; ".join(details)
    return sum(parts) / len(parts), detail[:1].upper() + detail[1:]


def match(req: MatchRequest, taxonomy: Taxonomy, version: str = "v1") -> MatchResponse:
    cfg = VERSIONS[version]
    view = _ResumeView(req, taxonomy)
    job = req.job

    required, preferred = list(job.required_skills), list(job.preferred_skills)
    alternatives = [list(g) for g in job.alternatives] if job.alternatives is not None else None
    responsibilities = job.responsibilities
    education_req = job.education_requirement
    notes: list[str] = []
    needs_parse = responsibilities is None or education_req is None or alternatives is None or not (required or preferred)
    if job.description and needs_parse:
        parsed = parse_job_text(job.description, taxonomy)
        if alternatives is None:
            # Groups naming a skill the job doesn't list are skipped by _apply_alternatives.
            alternatives = parsed.alternatives
        if responsibilities is None:
            responsibilities = parsed.responsibilities
        if education_req is None and parsed.education is not None:
            e = parsed.education
            education_req = EducationRequirement(
                level=e.level, equivalent_experience_ok=e.equivalent_experience_ok,
                certifications=e.certifications, certifications_any_of=e.certifications_any_of, text=e.text,
            )
        if not (required or preferred):
            required = [s.name for s in parsed.required]
            preferred = [s.name for s in parsed.preferred]
            alternatives = parsed.alternatives
            notes.append("The job listed no skills, so they were read from its description.")

    # Required wins if a skill is listed both ways; duplicates (by canonical name) are dropped.
    seen: set[str] = set()
    findings: list[Finding] = []
    for kind, names in (("required", required), ("preferred", preferred)):
        for name in names:
            canonical = taxonomy.resolve(name)
            key = (canonical.name if canonical else " ".join(name.split())).lower()
            if not key or key in seen:
                continue
            seen.add(key)
            findings.append(_finding(name, kind, view))
    groups = _apply_alternatives(findings, alternatives or [], taxonomy, cfg)

    signals: dict[str, tuple[float, str] | None] = {
        "required_skills": _skill_signal([f for f in findings if f.requirement == "required"], groups, cfg),
        "preferred_skills": _skill_signal([f for f in findings if f.requirement == "preferred"], groups, cfg),
    }

    lines = [(t, s) for t, s, _ in view.lines if s in ("experience", "projects")]
    rel = relevance(responsibilities or [], lines, taxonomy)
    pairs: list[RelevancePair] = []
    if rel is None:
        signals["relevant_experience"] = None
    else:
        value = min(1.0, rel.value / cfg.relevance_full_at)
        signals["relevant_experience"] = (value, "How closely experience and project lines match the job's responsibilities")
        pairs = [
            RelevancePair(responsibility=r, resume_line=line, section=sec, similarity=sim)
            for r, line, sec, sim in rel.pairs
        ]

    resume_edu = req.resume.education
    level = resume_edu.highest_level if resume_edu else None
    certs = list(resume_edu.certifications) if resume_edu else []
    if level is None:
        level = edu.highest([lv for t, s, _ in view.lines if s == "education" for lv in edu.levels_in(t)])
    if not certs:
        certs = [t for t, s, _ in view.lines if s == "certifications"]
    signals["education"] = _education_signal(education_req, view, level, certs)

    included = {k: v for k, v in signals.items() if v is not None}
    total_weight = sum(cfg.weights[k] for k in included)
    breakdown: list[BreakdownItem] = []
    score_raw = 0.0
    for key, weight in cfg.weights.items():
        sig = signals.get(key)
        applied = weight / total_weight if sig is not None and total_weight else 0.0
        points = applied * sig[0] * 100 if sig is not None else 0.0
        score_raw += points
        breakdown.append(
            BreakdownItem(
                signal=key, label=_LABELS[key], weight=weight, applied_weight=round(applied, 4),
                included=sig is not None, value=round(sig[0], 4) if sig is not None else None,
                points=round(points, 1), max_points=round(applied * 100, 1),
                detail=sig[1] if sig is not None else _not_applicable(key),
            )
        )

    if not included:
        notes.append("Not enough information to estimate a match: the job has no skills, responsibilities or education requirement.")
    if any(s.source == "candidate" and not s.evidence for s in view.skills.values()):
        notes.append("Skills added during review without evidence in the resume count as listed only.")
    notes.append("This is an estimate to help a person decide. It is never a pass or fail.")

    return MatchResponse(
        score=round(score_raw) if included else None,
        score_label="estimated match",
        score_version=version,
        taxonomy_version=taxonomy.version,
        breakdown=breakdown,
        findings=findings,
        relevance_pairs=pairs,
        notes=notes,
    )


def _not_applicable(key: str) -> str:
    return {
        "required_skills": "The job lists no required skills.",
        "preferred_skills": "The job lists no preferred skills; its weight is shared by the other signals.",
        "relevant_experience": "No responsibilities in the job, or no experience/project lines in the resume.",
        "education": "The job states no education or certification requirement.",
    }[key]
