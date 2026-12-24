"""Degree levels mentioned in text ("B.Tech", "Master's", "PhD"). Shared by resume and job parsing.

Only the level is used. Institutions, grades and years are never read: graduation years can reveal
age, and institution names are not evidence of skill.
"""

from __future__ import annotations

import re

LEVELS = {"diploma": 1, "bachelor": 2, "master": 3, "phd": 4}

_PATTERNS: dict[str, list[re.Pattern[str]]] = {
    "phd": [re.compile(r"\b(?:ph\.?\s?d\.?|doctorate|doctor of philosophy)(?![a-z])", re.I)],
    "master": [
        re.compile(
            r"\b(?:masters?|master's|m\.\s?tech|mtech|m\.\s?e\.|m\.\s?sc|msc|mca|mba|m\.\s?com|m\.\s?s\.|"
            r"pgdm|post\s?-?graduate|postgraduate)(?![a-z])",
            re.I,
        ),
        re.compile(r"\bMS\s+(?:in\b|\()"),  # upper case only: "ms in" is also milliseconds
    ],
    "bachelor": [
        re.compile(
            r"\b(?:bachelors?|bachelor's|b\.\s?tech|btech|b\.\s?e\.|b\.\s?e(?=[\s,/]|$)|b\.\s?sc|bsc|bca|"
            r"b\.\s?com|bcom|b\.\s?s\.|b\.\s?a\.|bba|undergraduate)(?![a-z])",
            re.I,
        ),
        re.compile(r"\b(?:BE|BS)\s+(?:in\b|\()|\bBE/"),  # upper case only: "be in" is a verb
    ],
    "diploma": [re.compile(r"\b(?:diploma|polytechnic)(?![a-z])", re.I)],
}
# "A degree in Computer Science" with no level named counts as a bachelor's degree.
_GENERIC = re.compile(r"\b(?:degree|graduate|graduation)\b", re.I)


def levels_in(text: str) -> list[str]:
    """Every degree level mentioned in `text`, highest first."""
    found = [level for level, patterns in _PATTERNS.items() if any(p.search(text) for p in patterns)]
    if not found and _GENERIC.search(text):
        found = ["bachelor"]
    return sorted(found, key=lambda lv: LEVELS[lv], reverse=True)


def highest(levels: list[str]) -> str | None:
    return max(levels, key=lambda lv: LEVELS[lv]) if levels else None


def lowest(levels: list[str]) -> str | None:
    return min(levels, key=lambda lv: LEVELS[lv]) if levels else None
