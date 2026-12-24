"""Skill taxonomy + free-text skill matcher.

Rules (see data/skills.json):
- `aliases` and the canonical name match case-insensitively.
- `exact` forms match only with the same capitalisation. They are used for names that are also
  ordinary words ("Go", "Spring", "Swift", "React", "Excel") or single letters ("C", "R").
- Boundaries understand tech spellings: "C" does not match inside "C++", "C#" or "C-level";
  "JS" does not match inside "Node.js"; ".NET" does not match inside "ASP.NET".
- Where two forms overlap, the longest wins ("React Native" over "React", "PL/SQL" over "SQL").
- Exact forms that are also ordinary words only count when the text around them is clearly
  technical: a skills section, another skill on the same line, or a word like "with"/"using"/"in"
  right before them ("documented the build with Maven"), unless a number follows ("Spring 2023").
  Single letters (C, R) also need list punctuation next to them ("C, C++" or "C/C++"), or "or"/"and"
  joining them to another skill ("Python or R"), so "Grade C" or "R&D" never count.
- Items in brackets right after a skill are also tried with that skill's name in front:
  "AWS (EC2, IAM, Lambda)" finds AWS IAM and AWS Lambda.
"""

from __future__ import annotations

import json
import re
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path

DATA_DIR = Path(__file__).resolve().parent.parent / "data"

# A form may not touch these characters on the left/right (they would make it part of a bigger token).
_LEFT_STOP = r"A-Za-z0-9_+#.\-"
_RIGHT_STOP = r"A-Za-z0-9_+#"

# URLs and e-mail addresses are blanked out before matching, so "github.com/user" is not "GitHub".
# (".io" is left out of the bare-domain list because of "Socket.IO"; GitHub Pages is handled on its own.)
_MASK = re.compile(
    r"(?:https?://|www\.)\S+"
    r"|[\w.+-]+@[\w-]+(?:\.[\w-]+)+"
    r"|\b[\w-]+\.github\.io\b(?:/\S*)?"
    r"|\b[a-z0-9-]+\.(?:com|dev|me|in|co|org|app|ai)\b(?:/\S*)?",
    re.IGNORECASE,
)

_BRACKETED = re.compile(r"\s*\(([^()]{1,160})\)")
_LIST_ITEM = re.compile(r"[^,/|;]+")
_TOOL_PREP = re.compile(r"\b(?:with|using|via|in|into)\s+$", re.IGNORECASE)
_NAME_LIKE = {"Julia", "Ruby"}  # also first names: "worked with Julia" is a person
_JOINED = re.compile(r"\s+(?:or|and)\s+")


@dataclass(frozen=True)
class Skill:
    name: str
    category: str


@dataclass(frozen=True)
class SkillHit:
    skill: Skill
    start: int
    end: int
    text: str  # the exact text that matched


def _form_pattern(form: str) -> str:
    # Escape, then let any run of whitespace stand for a single space in multi-word forms.
    return r"\s+".join(re.escape(part) for part in form.split())


class Taxonomy:
    def __init__(self, data: dict, implies: dict[str, list[str]] | None = None):
        self.version: str = data["version"]
        self.skills: dict[str, Skill] = {}
        self._by_form: dict[str, Skill] = {}  # lowercase form -> skill (loose + exact)
        self._exact_by_form: dict[str, Skill] = {}  # exact form as written -> skill
        self._ambiguous: set[str] = set()  # exact forms that need technical context

        loose_forms: list[str] = []
        exact_forms: list[str] = []
        for entry in data["skills"]:
            skill = Skill(entry["name"], entry["category"])
            self.skills[skill.name.lower()] = skill
            exact = list(entry.get("exact", []))
            forms = list(entry["aliases"])
            if entry["name"] not in exact:
                forms.append(entry["name"])
            for f in forms:
                self._by_form[f.lower()] = skill
                loose_forms.append(f)
            for f in exact:
                self._by_form[f.lower()] = skill
                self._exact_by_form[f] = skill
                exact_forms.append(f)
                # All-caps acronyms (REST, ML, RAG, SOLID) are not ordinary words. Everything else is.
                if not (f.isupper() and len(f) >= 2):
                    self._ambiguous.add(f)

        def compile_forms(forms: list[str], flags: int) -> re.Pattern[str]:
            alts = "|".join(_form_pattern(f) for f in sorted(set(forms), key=len, reverse=True))
            return re.compile(rf"(?<![{_LEFT_STOP}])(?:{alts})(?![{_RIGHT_STOP}])", flags)

        self._loose_re = compile_forms(loose_forms, re.IGNORECASE)
        self._exact_re = compile_forms(exact_forms, 0)

        # Transitive closure of "evidence for A also shows B".
        self.implies: dict[str, set[str]] = {}
        for src, targets in (implies or {}).items():
            self.implies.setdefault(src.lower(), set()).update(t.lower() for t in targets)
        changed = True
        while changed:
            changed = False
            for src, targets in self.implies.items():
                extra = set().union(*(self.implies.get(t, set()) for t in targets)) - targets - {src}
                if extra:
                    targets |= extra
                    changed = True

    # ------------------------------------------------------------------ lookup

    def resolve(self, text: str) -> Skill | None:
        """Canonical skill for a name typed by a person ("JS", "postgres"), or None."""
        key = " ".join(text.split()).lower()
        if not key:
            return None
        return self._by_form.get(key)

    def implied_by(self, skill_name: str) -> set[str]:
        """Lowercase names of skills that evidence for `skill_name` also shows."""
        return self.implies.get(skill_name.lower(), set())

    # ------------------------------------------------------------------ matching

    def find(self, text: str, *, technical_context: bool = False) -> list[SkillHit]:
        """All skill mentions in one line or bullet of text, longest-match-wins, left to right.

        `technical_context=True` (e.g. the line is in a Skills section) lets ambiguous exact
        forms count without another skill on the same line.
        """
        masked = _MASK.sub(lambda m: " " * len(m.group()), text)
        candidates: list[tuple[int, int, str, Skill]] = []
        for m in self._loose_re.finditer(masked):
            candidates.append((m.start(), m.end(), m.group(), self._by_form[" ".join(m.group().split()).lower()]))
        for m in self._exact_re.finditer(masked):
            candidates.append((m.start(), m.end(), m.group(), self._exact_by_form[" ".join(m.group().split())]))

        # Longest match wins; ties go to the earlier one.
        candidates.sort(key=lambda c: (c[0], -(c[1] - c[0])))
        chosen: list[tuple[int, int, str, Skill]] = []
        last_end = -1
        for c in candidates:
            if c[0] >= last_end:
                chosen.append(c)
                last_end = c[1]
        chosen = self._expand_bracketed(masked, chosen)

        firm = [(c[0], c[1]) for c in chosen if c[2] not in self._ambiguous]
        hits: list[SkillHit] = []
        for start, end, matched, skill in chosen:
            if matched in self._ambiguous and not self._accept_ambiguous(
                masked, start, end, matched, technical_context or bool(firm), firm
            ):
                continue
            hits.append(SkillHit(skill, start, end, text[start:end]))
        return hits

    def _expand_bracketed(
        self, text: str, chosen: list[tuple[int, int, str, Skill]]
    ) -> list[tuple[int, int, str, Skill]]:
        """'AWS (EC2, IAM, Lambda)': try each bracketed item with the skill's name in front."""
        out = list(chosen)
        for _, end, matched, skill in chosen:
            m = _BRACKETED.match(text, end)
            if not m:
                continue
            for part in _LIST_ITEM.finditer(m.group(1)):
                item = part.group().strip()
                if not item or len(item) > 40:
                    continue
                qualified = self.resolve(f"{matched} {item}") or self.resolve(f"{skill.name} {item}")
                if qualified is None or qualified == skill:
                    continue
                a = m.start(1) + part.start() + (len(part.group()) - len(part.group().lstrip()))
                b = a + len(item)
                out = [c for c in out if not (a <= c[0] and c[1] <= b)]  # "Azure (DevOps)" beats "DevOps"
                out.append((a, b, text[a:b], qualified))
        return sorted(out, key=lambda c: c[0])

    @staticmethod
    def _accept_ambiguous(
        text: str, start: int, end: int, form: str, technical: bool, firm: list[tuple[int, int]]
    ) -> bool:
        after = text[end : end + 2]
        # "Go-to-market", "C-level", "Spring-time": a hyphen joining another word.
        if len(after) == 2 and after[0] == "-" and after[1].isalpha():
            return False
        if len(form) == 1:
            if not technical:
                return False
            # Single letters: never "R&D", "C's", "A.C.", and they need list punctuation on one side...
            nxt = text[end : end + 1]
            if nxt in {"&", "'", "\u2019"} or (nxt == "." and text[end + 1 : end + 2].isalpha()):
                return False
            left = text[:start].rstrip()[-1:]
            right = text[end:].lstrip()[:1]
            listy = set(",/|;:()[]•")
            if (left == "" or left in listy) or (right == "" or right in listy):
                return True
            # ...or "or"/"and" joining them to another skill: "Python or R", "C and C++".
            return any(_JOINED.fullmatch(text[e:start]) or _JOINED.fullmatch(text[end:s]) for s, e in firm)
        if technical:
            return True
        # In prose, a tool name right after "with", "using", "in"...: "documented the build with Maven".
        # Not before a number ("in Spring 2023"), and not names that are also people's first names.
        return (
            form not in _NAME_LIKE
            and bool(_TOOL_PREP.search(text[:start]))
            and not re.match(r"\s*\d", text[end:])
        )


def _load_json(name: str) -> dict:
    return json.loads((DATA_DIR / name).read_text(encoding="utf-8"))


@lru_cache
def get_taxonomy() -> Taxonomy:
    return Taxonomy(_load_json("skills.json"), _load_json("implied_skills.json")["implies"])
