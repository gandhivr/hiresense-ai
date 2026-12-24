"""Integrity checks for data/skills.json, the shared skill taxonomy (also seeded into Laravel)."""

import json
from pathlib import Path

import pytest

TAXONOMY_PATH = Path(__file__).resolve().parent.parent / "data" / "skills.json"
CATEGORIES = {"language", "frontend", "backend", "database", "cloud", "devops", "data", "ml", "mobile", "testing", "tools", "practice"}


@pytest.fixture(scope="module")
def taxonomy() -> dict:
    return json.loads(TAXONOMY_PATH.read_text(encoding="utf-8"))


def forms(skill: dict) -> tuple[set[str], set[str]]:
    """(case-insensitive forms lowercased, exact forms as written) for one skill."""
    exact = set(skill.get("exact", []))
    loose = {a.strip().lower() for a in skill["aliases"]}
    if skill["name"] not in exact:
        loose.add(skill["name"].lower())
    return loose, exact


def test_has_version_and_skills(taxonomy):
    assert taxonomy["version"]
    assert len(taxonomy["skills"]) >= 150


def test_every_skill_is_well_formed(taxonomy):
    for s in taxonomy["skills"]:
        assert set(s) <= {"name", "category", "aliases", "exact"}, s
        assert s["name"].strip() == s["name"] and s["name"], s
        assert s["category"] in CATEGORIES, s
        assert isinstance(s["aliases"], list), s
        for a in s["aliases"]:
            assert a == a.strip().lower() and a, f"alias must be trimmed lowercase: {a!r} in {s['name']}"
        for e in s.get("exact", []):
            assert e.strip() == e and e, s


def test_names_are_unique(taxonomy):
    names = [s["name"].lower() for s in taxonomy["skills"]]
    dupes = {n for n in names if names.count(n) > 1}
    assert not dupes, dupes


def test_no_form_points_to_two_skills(taxonomy):
    """Every alias/exact form must resolve to exactly one skill, case-insensitively."""
    owner: dict[str, str] = {}
    clashes = []
    for s in taxonomy["skills"]:
        loose, exact = forms(s)
        for f in loose | {e.lower() for e in exact}:
            if f in owner and owner[f] != s["name"]:
                clashes.append((f, owner[f], s["name"]))
            owner[f] = s["name"]
    assert not clashes, clashes


def test_implications_use_canonical_names(taxonomy):
    implied = json.loads((TAXONOMY_PATH.parent / "implied_skills.json").read_text(encoding="utf-8"))["implies"]
    names = {s["name"] for s in taxonomy["skills"]}
    for src, targets in implied.items():
        assert src in names, f"unknown skill on the left: {src}"
        assert targets and src not in targets, src
        for t in targets:
            assert t in names, f"unknown skill {t} implied by {src}"
