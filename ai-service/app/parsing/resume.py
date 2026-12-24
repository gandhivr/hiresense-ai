"""Resume text -> sections, skills with evidence, education level.

Pipeline: lines (with page numbers) -> section headings -> items (bullets/sentences)
-> skill mentions -> one entry per skill with its best evidence.
"""

from __future__ import annotations

import re
from dataclasses import dataclass, field

from app.parsing import education
from app.skills import Taxonomy
from app.text import looks_like_list, merge_wrapped, snippet

PARSER_VERSION = "resume-v1"

# Sections whose mentions count as strong evidence: the candidate *did* something with the skill.
STRONG_SECTIONS = {"experience", "projects", "certifications"}

_HEADINGS: dict[str, set[str]] = {
    "summary": {
        "summary", "professional summary", "profile", "professional profile", "about me", "about",
        "objective", "career objective", "career summary", "personal statement", "overview",
    },
    "experience": {
        "experience", "work experience", "professional experience", "employment", "employment history",
        "work history", "internships", "internship", "internship experience", "experience and internships",
        "relevant experience", "industry experience", "career history", "volunteer experience", "work",
    },
    "projects": {
        "projects", "personal projects", "academic projects", "key projects", "selected projects",
        "project experience", "side projects", "open source", "open source contributions", "project work",
    },
    "education": {
        "education", "academic background", "academics", "educational qualifications", "education and training",
        "qualifications", "academic qualifications", "academic details", "educational background",
    },
    "skills": {
        "skills", "technical skills", "core skills", "key skills", "skills and tools", "tools and technologies",
        "technologies", "tech stack", "technical proficiencies", "core competencies", "competencies", "skill set",
        "skillset", "areas of expertise", "expertise", "programming languages", "languages and frameworks",
        "tools", "software skills", "it skills", "computer skills", "technical expertise", "skills summary",
        "technical skills and tools", "frameworks", "tools and platforms",
    },
    "certifications": {
        "certifications", "certification", "certificates", "licenses and certifications", "courses",
        "courses and certifications", "certifications and courses", "training", "trainings", "online courses",
    },
    "achievements": {
        "achievements", "awards", "honors", "honours", "awards and achievements", "accomplishments",
        "achievements and awards", "hackathons", "awards and honors",
    },
    # Personal details (date of birth, gender, marital status, nationality...) are dropped entirely.
    "personal": {"personal details", "personal information", "personal profile", "personal data", "personal info"},
    "other": {
        "languages", "languages known", "spoken languages", "interests", "hobbies", "hobbies and interests",
        "extracurricular activities", "extra-curricular activities", "extracurriculars", "volunteering",
        "publications", "references", "declaration", "positions of responsibility", "leadership", "activities",
    },
}
_HEADING_OF = {key: kind for kind, keys in _HEADINGS.items() for key in keys}
# Labels like "Tech stack: React, Node.js" inside a job or project describe that job, not a new section.
_SUBLABELS = {"tools", "technologies", "tech stack", "frameworks", "tools and technologies", "tools and platforms", "skills"}
_INLINE_HEADING = re.compile(r"^([A-Za-z][A-Za-z &/-]{1,40}?)\s*(?::|\||\s[\u2013\u2014-]\s)\s*(.+)$")
_SPACED_CAPS = re.compile(r"^(?:[A-Z] ){2,}[A-Z]$")


def _heading_key(text: str) -> str:
    t = text.strip()
    if _SPACED_CAPS.match(t):
        t = t.replace(" ", "")
    t = re.sub(r"^[\d.ivx)]+\s+", "", t, flags=re.I)  # "1. Skills", "II) Projects"
    t = t.strip(" :-|_*#=~\u2013\u2014\u25a0\u25cf\u2022").lower().replace("&", " and ")
    return " ".join(t.split())


def detect_heading(line: str) -> tuple[str, str, str] | None:
    """(section type, heading text, rest of the line) when the line starts a section."""
    if len(line) <= 48:
        kind = _HEADING_OF.get(_heading_key(line))
        if kind:
            return kind, line.strip(" :"), ""
    m = _INLINE_HEADING.match(line)
    if m and len(m.group(1).split()) <= 4:
        kind = _HEADING_OF.get(_heading_key(m.group(1)))
        if kind:
            return kind, m.group(1).strip(), m.group(2).strip()
    return None


@dataclass
class Item:
    text: str
    page: int


@dataclass
class Section:
    type: str
    heading: str | None
    page: int
    items: list[Item] = field(default_factory=list)


@dataclass
class Evidence:
    text: str
    section: str
    page: int


@dataclass
class FoundSkill:
    name: str
    category: str
    strength: str  # strong | weak
    mentions: int
    evidence: list[Evidence]


@dataclass
class ParsedResume:
    sections: list[Section]
    skills: list[FoundSkill]
    education_level: str | None
    certifications: list[str]
    warnings: list[str]


def split_sections(lines: list[tuple[str, int]]) -> tuple[list[Section], bool]:
    """Group lines under headings. Returns (sections, whether any heading was recognised)."""
    raw: list[tuple[str, str | None, int, list[tuple[str, int]]]] = [("header", None, lines[0][1] if lines else 1, [])]
    found = False
    for text, page in lines:
        h = detect_heading(text)
        if h and h[2]:  # "Label: content" on one line
            current = raw[-1][0]
            if h[0] == "skills" and current in ("experience", "projects") and _heading_key(h[1]) in _SUBLABELS:
                h = None  # "Tech stack: ..." under a job stays with that job
            elif current == "skills" and h[0] in ("skills", "other"):
                h = None  # "Languages: Python, C++" / "Tools: Git" inside a skills block
        if h:
            found = True
            kind, heading, rest = h
            raw.append((kind, heading, page, [(rest, page)] if rest else []))
        else:
            raw[-1][3].append((text, page))

    sections = [
        Section(kind, heading, page, [Item(t, p) for t, p in merge_wrapped(body)])
        for kind, heading, page, body in raw
        if body or kind != "header"
    ]
    return sections, found


def _strength(section: str, item_text: str, sectioned: bool) -> str:
    if sectioned:
        return "strong" if section in STRONG_SECTIONS else "weak"
    # No headings at all: a full sentence describes work done; a bare list is just a claim.
    return "weak" if looks_like_list(item_text) or len(item_text.split()) < 6 else "strong"


def parse_resume_lines(lines: list[tuple[str, int]], taxonomy: Taxonomy) -> ParsedResume:
    sections, sectioned = split_sections(lines)
    warnings: list[str] = []
    if not sectioned:
        warnings.append("no_sections")
    if any(s.type == "personal" for s in sections):
        warnings.append("personal_details_removed")
    sections = [s for s in sections if s.type != "personal"]

    # skill name -> list of (strength, section, page, item text, start, end)
    mentions: dict[str, list[tuple[str, str, int, str, int, int]]] = {}
    for section in sections:
        for item in section.items:
            hits = taxonomy.find(item.text, technical_context=section.type == "skills")
            strength = _strength(section.type, item.text, sectioned)
            for hit in hits:
                mentions.setdefault(hit.skill.name, []).append(
                    (strength, section.type, item.page, item.text, hit.start, hit.end)
                )

    skills: list[FoundSkill] = []
    for name, occ in mentions.items():
        # Best evidence first: strong over weak, then a full sentence over a bare list, then earlier pages.
        occ.sort(key=lambda o: (o[0] != "strong", looks_like_list(o[3]), o[2]))
        evidence: list[Evidence] = []
        seen: set[str] = set()
        for strength, section, page, text, start, end in occ:
            if text in seen:
                continue
            seen.add(text)
            evidence.append(Evidence(snippet(text, start, end), section, page))
            if len(evidence) == 3:
                break
        skill = taxonomy.skills[name.lower()]
        skills.append(
            FoundSkill(
                name=name,
                category=skill.category,
                strength="strong" if occ[0][0] == "strong" else "weak",
                mentions=len(occ),
                evidence=evidence,
            )
        )
    skills.sort(key=lambda s: (s.strength != "strong", -s.mentions, s.name.lower()))

    edu_items = [i.text for s in sections if s.type == "education" for i in s.items]
    if not edu_items:
        # No Education heading: look for degree words anywhere except the name/contact header
        # (in a resume without any headings, the "header" is the whole resume).
        edu_items = [i.text for s in sections if s.type != "header" or not sectioned for i in s.items]
    level = education.highest([lv for t in edu_items for lv in education.levels_in(t)])

    certs = [i.text[:160] for s in sections if s.type == "certifications" for i in s.items][:15]
    return ParsedResume(sections, skills, level, certs, warnings)
