"""Job description text -> required / preferred skills, years of experience, responsibilities,
education requirement.

Each line inherits a kind from the heading above it (Requirements, Nice to have, Responsibilities,
About us...). Cue phrases inside a clause override it: "Docker is a plus" is preferred even under
Requirements, and "must know SQL" is required even with no heading at all.
"""

from __future__ import annotations

import re
from dataclasses import dataclass, field

from app.parsing import education
from app.skills import Taxonomy
from app.text import looks_like_list, merge_wrapped, normalize_line

PARSER_VERSION = "job-v1"

_HEADINGS: dict[str, set[str]] = {
    "required": {
        "requirements", "required skills", "qualifications", "minimum qualifications", "basic qualifications",
        "must have", "must haves", "must have skills", "must-have skills", "what you'll need", "what you will need",
        "what we're looking for", "what we are looking for", "who you are", "you have", "skills required",
        "skills", "technical skills", "key skills", "required qualifications", "eligibility", "eligibility criteria",
        "desired profile", "candidate profile", "skills and qualifications", "your profile", "experience required",
        "required experience", "requirements and qualifications", "skills and experience", "job requirements",
        "what you bring", "you should have", "key requirements", "mandatory skills", "required",
    },
    "preferred": {
        "nice to have", "nice to haves", "nice-to-have", "preferred", "preferred qualifications", "preferred skills",
        "good to have", "good-to-have", "bonus", "bonus points", "bonus skills", "pluses", "plus", "desirable",
        "desired skills", "additional skills", "extra credit", "it would be great if", "preferred experience",
        "nice to have skills", "good to have skills", "added advantage",
    },
    "responsibility": {
        "responsibilities", "key responsibilities", "job responsibilities", "roles and responsibilities",
        "role and responsibilities", "what you'll do", "what you will do", "the role", "your role", "duties",
        "day to day", "day-to-day", "your responsibilities", "what you will be doing", "what you'll be doing",
        "in this role you will", "role overview", "job duties", "about the role", "responsibilities include",
        "key result areas", "kras",
    },
    "other": {
        "about us", "about the company", "who we are", "benefits", "perks", "perks and benefits", "what we offer",
        "compensation", "salary", "location", "how to apply", "equal opportunity", "about the team", "why join us",
        "company overview", "our values", "culture", "job type", "work location", "schedule",
    },
}
_HEADING_OF = {k: kind for kind, keys in _HEADINGS.items() for k in keys}
_INLINE = re.compile(r"^([A-Za-z][A-Za-z '&/-]{1,40}?)\s*(?::|\||\s[\u2013\u2014-]\s)\s*(.+)$")

_PREFERRED_CUE = re.compile(
    r"\b(?:nice[- ]to[- ]have|preferred|preferably|(?:is|are|would be) a (?:big |huge )?plus|a plus|bonus|"
    r"good[- ]to[- ]have|desirable|advantageous|(?:an|added) advantage|optional|ideally|familiarity with|exposure to)\b",
    re.I,
)
_STRICT_REQUIRED_CUE = re.compile(r"\b(?:must|required|mandatory|need to have|essential|minimum)\b", re.I)
_AFTER_SKILL_PREFERRED = re.compile(r"^\s*\((?:preferred|nice to have|a plus|optional|good to have|bonus)\)", re.I)
_CLAUSE_SPLIT = re.compile(r";\s+|(?<=[.!?])\s+(?=[A-Z])")
_PARENS = re.compile(r"\([^()]{1,120}\)")
_OR_JOINT = re.compile(r"\s*,?\s*(?:or|and/or)\s+", re.I)
_COMMA_JOINT = re.compile(r"\s*,\s*")
# "relational databases, ideally PostgreSQL": the cue only covers what comes after it.
_TRAILING_SOFT = re.compile(r",\s*(?:and\s+)?(?:ideally|preferably|preferred|bonus if|plus if)\b.*$", re.I)

_WORD_NUM = {"one": 1, "two": 2, "three": 3, "four": 4, "five": 5, "six": 6, "seven": 7, "eight": 8, "nine": 9, "ten": 10}
_YEARS = re.compile(
    r"\b(\d{1,2}|one|two|three|four|five|six|seven|eight|nine|ten)\s*(?:\+|plus)?\s*"
    r"(?:(?:-|–|to)\s*(\d{1,2})\s*)?\+?\s*(?:years?|yrs?)\b",
    re.I,
)
_FRESHER = re.compile(r"\bfreshers?\b|\bentry[- ]level\b|\bno (?:prior )?experience (?:is )?required\b", re.I)
_EQUIVALENT = re.compile(r"\bor equivalent\b|\bequivalent (?:practical |work )?experience\b|\bor related experience\b", re.I)


@dataclass
class JobSkill:
    name: str
    kind: str  # required | preferred
    source: str  # the clause it came from (for explanations)


@dataclass
class EducationRequirement:
    level: str | None
    equivalent_experience_ok: bool
    certifications: list[str]
    text: str
    certifications_any_of: bool = True  # any one listed certification is enough


@dataclass
class ParsedJob:
    title: str | None
    required: list[JobSkill] = field(default_factory=list)
    preferred: list[JobSkill] = field(default_factory=list)
    # Either/or groups ("Django or FastAPI"): each counts as one requirement when matching.
    alternatives: list[list[str]] = field(default_factory=list)
    experience_min_years: int | None = None
    responsibilities: list[str] = field(default_factory=list)
    education: EducationRequirement | None = None


def _heading(line: str) -> tuple[str, str] | None:
    """(kind, rest of line) when the line is a JD section heading."""
    key = " ".join(line.strip(" :-|*#\u2022\u2013\u2014").lower().replace("&", "and").split())
    if len(line) <= 60 and key in _HEADING_OF:
        return _HEADING_OF[key], ""
    m = _INLINE.match(line)
    if m:
        k = " ".join(m.group(1).lower().replace("&", "and").split())
        if k in _HEADING_OF:
            return _HEADING_OF[k], m.group(2).strip()
    return None


def _years(text: str, *, in_requirements: bool = False) -> int | None:
    """Minimum years of experience. Outside a requirements list the sentence must say "experience"
    ("in business for 10 years" is not a requirement); inside one, "4+ years in DevOps roles" is."""
    for m in _YEARS.finditer(text):
        tail = text[m.end() : m.end() + 60].lower()
        head = text[max(0, m.start() - 40) : m.start()].lower()
        if re.match(r"\s*(?:degree|course|program|diploma|bachelor)", tail):  # "a 4 year degree"
            continue
        if in_requirements or "experience" in tail or "experience" in head or "exp" in tail.split()[:3]:
            raw = m.group(1).lower()
            n = _WORD_NUM.get(raw, None) if not raw.isdigit() else int(raw)
            if n is not None and 0 <= n <= 40:
                return n
    return None


def parse_job_text(description: str, taxonomy: Taxonomy, title: str | None = None) -> ParsedJob:
    lines = [(normalize_line(line), 1) for line in description.splitlines()]
    lines = [(t, p) for t, p in lines if t]

    if not title and lines and len(lines[0][0]) <= 80 and not _heading(lines[0][0]):
        title = lines[0][0]

    # Group lines by heading kind, merging wrapped lines into items.
    blocks: list[tuple[str, list[tuple[str, int]]]] = [("none", [])]
    for text, page in lines:
        h = _heading(text)
        if h:
            kind, rest = h
            blocks.append((kind, [(rest, page)] if rest else []))
        else:
            blocks[-1][1].append((text, page))

    job = ParsedJob(title=title)
    kinds: dict[str, JobSkill] = {}
    years_required: int | None = None
    years_any: int | None = None
    edu_clauses: list[str] = []
    groups: list[list[str]] = []  # either/or candidates, in order
    standalone: set[str] = set()  # skills also asked for on their own somewhere

    for kind, body in blocks:
        for item, _ in merge_wrapped(body):
            if kind == "responsibility" and len(item.split()) >= 3:
                job.responsibilities.append(item[:300])
            for clause in _CLAUSE_SPLIT.split(item):
                clause = clause.strip()
                if not clause:
                    continue
                # "Strong SQL skills (PostgreSQL preferred)": the cue in brackets only covers what's in the brackets.
                soft = [m.span() for m in _PARENS.finditer(clause) if _PREFERRED_CUE.search(m.group())]
                soft += [m.span() for m in _TRAILING_SOFT.finditer(clause)]
                outer = clause
                for a, b in soft:
                    outer = outer[:a] + " " * (b - a) + outer[b:]
                if _PREFERRED_CUE.search(outer):
                    clause_kind = "preferred"
                elif _STRICT_REQUIRED_CUE.search(outer):
                    clause_kind = "required"
                elif kind in ("none", "responsibility", "required"):
                    clause_kind = "required"
                elif kind == "preferred":
                    clause_kind = "preferred"
                else:
                    continue  # About us, Benefits...

                y = _years(clause, in_requirements=kind in ("required", "preferred"))
                if y is not None:
                    years_any = y if years_any is None else years_any
                    if clause_kind == "required" and kind != "responsibility" and years_required is None:
                        years_required = y
                if clause_kind == "required" and kind != "responsibility" and education.levels_in(clause):
                    edu_clauses.append(clause)

                hits = taxonomy.find(clause, technical_context=kind in ("required", "preferred"))
                hit_kinds: list[str] = []
                for hit in hits:
                    k = clause_kind
                    if _AFTER_SKILL_PREFERRED.match(clause[hit.end :]) or any(a <= hit.start < b for a, b in soft):
                        k = "preferred"
                    hit_kinds.append(k)
                    existing = kinds.get(hit.skill.name)
                    # Required wins over preferred if a skill is listed both ways.
                    if existing is None or (existing.kind == "preferred" and k == "required"):
                        kinds[hit.skill.name] = JobSkill(hit.skill.name, k, clause[:240])

                grouped: set[int] = set()
                for run in _either_or_runs(clause, hits):
                    names = list(dict.fromkeys(hits[i].skill.name for i in run))
                    if len(names) >= 2 and len({hit_kinds[i] for i in run}) == 1:
                        groups.append(names)
                        grouped.update(run)
                standalone.update(h.skill.name for i, h in enumerate(hits) if i not in grouped)

    # No Responsibilities heading: fall back to sentence-like bullets outside requirement lists.
    if not job.responsibilities:
        for kind, body in blocks:
            if kind in ("none", "responsibility"):
                for item, _ in merge_wrapped(body):
                    if (
                        len(item.split()) >= 5
                        and not _YEARS.search(item)
                        and not education.levels_in(item)
                        and not _PREFERRED_CUE.search(item)
                        and not _STRICT_REQUIRED_CUE.search(item)
                        and not looks_like_list(item)
                        and item != title
                    ):
                        job.responsibilities.append(item[:300])
    job.responsibilities = job.responsibilities[:30]

    ordered = list(kinds.values())
    job.required = [s for s in ordered if s.kind == "required"]
    job.preferred = [s for s in ordered if s.kind == "preferred"]

    # Keep an either/or group only if none of its skills is also asked for on its own, it doesn't
    # overlap an earlier group, and all its skills ended up the same kind (required/preferred).
    in_group: set[str] = set()
    for names in groups:
        if set(names) & (standalone | in_group) or len({kinds[n].kind for n in names}) != 1:
            continue
        job.alternatives.append(names)
        in_group.update(names)
    job.experience_min_years = years_required if years_required is not None else years_any
    if job.experience_min_years is None and _FRESHER.search(description):
        job.experience_min_years = 0

    if edu_clauses:
        levels = [lv for c in edu_clauses for lv in education.levels_in(c)]
        cert_clauses = [c for c in edu_clauses if "certif" in c.lower()]
        certs = sorted({h.skill.name for c in cert_clauses for h in taxonomy.find(c, technical_context=True)})
        job.education = EducationRequirement(
            level=education.lowest(levels),
            equivalent_experience_ok=any(_EQUIVALENT.search(c) for c in edu_clauses),
            certifications=certs,
            text=edu_clauses[0][:240],
            certifications_any_of=_any_of(cert_clauses),
        )
    else:
        cert_clauses = [
            line
            for line, _ in lines
            if "certif" in line.lower() and not _PREFERRED_CUE.search(line) and _STRICT_REQUIRED_CUE.search(line)
        ]
        certs = sorted({h.skill.name for c in cert_clauses for h in taxonomy.find(c, technical_context=True)})
        if certs:
            job.education = EducationRequirement(None, False, certs, cert_clauses[0][:240], _any_of(cert_clauses))
    return job


def _any_of(cert_clauses: list[str]) -> bool:
    """'a CKA or AWS certification' -> any one is enough; 'AWS and Azure certifications' -> all."""
    text = " ".join(cert_clauses)
    return not (re.search(r"\band\b", text, re.I) and not re.search(r"\bor\b", text, re.I))


def _either_or_runs(clause: str, hits: list) -> list[list[int]]:
    """Indexes of skills joined into an either/or list: 'Django or FastAPI', 'Celery, Redis or RabbitMQ'.

    A run is skills separated only by commas or "or"; it counts as alternatives when its last
    joint is "or". "Docker and Kubernetes" or "HTML/CSS" are not alternatives.
    """
    runs: list[list[int]] = []
    run: list[int] = [0] if hits else []
    joints: list[str] = []

    def close() -> None:
        if len(run) >= 2 and joints and joints[-1] == "or":
            runs.append(list(run))

    for i in range(1, len(hits)):
        between = clause[hits[i - 1].end : hits[i].start]
        if _OR_JOINT.fullmatch(between):
            run.append(i)
            joints.append("or")
        elif _COMMA_JOINT.fullmatch(between) and not (joints and joints[-1] == "or"):
            run.append(i)
            joints.append(",")
        else:  # anything else ends the run ("A or B, C" ends after B)
            close()
            run, joints = [i], []
    close()
    return runs
