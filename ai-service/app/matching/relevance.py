"""How closely the candidate's experience/project lines read like the job's responsibilities.

TF-IDF (scikit-learn) over both texts, cosine similarity, best resume line per responsibility,
mean of the top three. Skill mentions are folded into canonical tokens first, so "postgres" in the
resume and "PostgreSQL" in the job count as the same word.
"""

from __future__ import annotations

import re
from dataclasses import dataclass

from sklearn.feature_extraction.text import ENGLISH_STOP_WORDS, TfidfVectorizer

from app.skills import Taxonomy

_IRREGULAR = {
    "built": "build", "wrote": "write", "written": "write", "led": "lead", "ran": "run", "made": "make",
    "drove": "drive", "driven": "drive", "taught": "teach", "won": "win", "grew": "grow", "grown": "grow",
    "began": "begin", "kept": "keep", "brought": "bring", "sold": "sell", "met": "meet", "thought": "think",
}
_TOKEN = re.compile(r"[a-z][a-z0-9+#]*")


def _stem(word: str) -> str:
    """A deliberately tiny stemmer: enough to align build/building/builds, design/designed,
    query/queries, process/processes and manage/manages/management."""
    if word in _IRREGULAR:
        return _IRREGULAR[word]
    if word.endswith("ies") and len(word) >= 5:
        return word[:-3] + "y"
    if word.endswith("es") and word[:-2].endswith(("ss", "x", "z", "ch", "sh")):
        return word[:-2]
    if word.endswith("s") and not word.endswith(("ss", "us", "is")) and len(word) >= 4:
        word = word[:-1]
    for suffix in ("ments", "ment", "ingly", "ing", "edly", "ed"):
        if word.endswith(suffix) and len(word) - len(suffix) >= 3:
            stem = word[: -len(suffix)]
            if len(stem) >= 4 and stem[-1] == stem[-2] and stem[-1] not in "lsz":  # "running" -> "run"
                stem = stem[:-1]
            if suffix in ("ing", "ed") and stem.endswith(("at", "iz", "is", "ag", "ur", "ov", "rv", "uc")) and len(stem) >= 4:
                stem += "e"  # "creating" -> "create", "managed" -> "manage", "improved" -> "improve"
            return stem
    return word


def _analyzer(taxonomy: Taxonomy):
    def token(name: str) -> str:
        return "skill_" + re.sub(r"[^a-z0-9]", "", name.lower())

    def analyze(text: str) -> list[str]:
        skills: list[str] = []
        for h in taxonomy.find(text):
            skills.append(token(h.skill.name))
            skills.extend(token(n) for n in taxonomy.implied_by(h.skill.name))  # PostgreSQL also says SQL
        words = [_stem(w) for w in _TOKEN.findall(text.lower()) if w not in ENGLISH_STOP_WORDS and len(w) > 1]
        return words + skills

    return analyze


@dataclass
class RelevanceResult:
    value: float  # mean of the top-3 best similarities, 0..1 (before rescaling)
    pairs: list[tuple[str, str, str, float]]  # (responsibility, resume line, section, similarity)


def relevance(responsibilities: list[str], lines: list[tuple[str, str]], taxonomy: Taxonomy) -> RelevanceResult | None:
    """`lines` are (text, section) from experience/projects. None when either side is empty."""
    resp = [r for r in responsibilities if len(r.split()) >= 3]
    body = [(t, s) for t, s in lines if len(t.split()) >= 4]
    if not resp or not body:
        return None
    vec = TfidfVectorizer(analyzer=_analyzer(taxonomy), sublinear_tf=True)
    try:
        matrix = vec.fit_transform(resp + [t for t, _ in body])
    except ValueError:  # every token was a stop word
        return None
    sims = (matrix[: len(resp)] @ matrix[len(resp) :].T).toarray()
    best = sims.max(axis=1)
    order = best.argsort()[::-1][:3]
    top = [float(best[i]) for i in order]
    pairs = []
    for i in order:
        j = int(sims[i].argmax())
        pairs.append((resp[i], body[j][0], body[j][1], round(float(best[i]), 3)))
    return RelevanceResult(value=sum(top) / len(top), pairs=pairs)
