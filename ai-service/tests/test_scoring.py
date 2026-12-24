"""Scoring v1: credit rules, renormalised weights, implied skills, unclear requirements."""

import pytest

from app.matching.scoring import match
from app.schemas import MatchRequest

DISCLAIMER = "This is an estimate to help a person decide. It is never a pass or fail."


def ev(text, section="experience"):
    return {"text": text, "section": section, "page": 1}


def req(*, skills=(), sections=(), education=None, job=None):
    return MatchRequest.model_validate(
        {
            "resume": {"skills": list(skills), "sections": list(sections), "education": education},
            "job": job or {},
        }
    )


def strong(name, text=None):
    return {"name": name, "strength": "strong", "evidence": [ev(text or f"Built things with {name}.")]}


def weak(name):
    return {"name": name, "strength": "weak", "evidence": [ev(f"{name}, Git", "skills")]}


def finding(result, skill):
    return next(f for f in result.findings if f.skill == skill)


def breakdown(result, signal):
    return next(b for b in result.breakdown if b.signal == signal)


def test_weak_credit_and_renormalised_weights(taxonomy):
    r = match(
        req(
            skills=[strong("Python"), weak("SQL")],
            job={"required_skills": ["Python", "SQL"], "preferred_skills": ["Docker"]},
        ),
        taxonomy,
    )
    # required = (1 + 0.5) / 2 = 0.75 at weight 0.5/0.7; preferred = 0 at 0.2/0.7.
    assert r.score == round(100 * 0.75 * 0.5 / 0.7)
    req_b, pref_b = breakdown(r, "required_skills"), breakdown(r, "preferred_skills")
    assert req_b.value == 0.75 and req_b.detail == "1 of 2 shown with evidence, 1 only listed (half credit)"
    assert pref_b.value == 0.0 and pref_b.included
    assert not breakdown(r, "relevant_experience").included
    assert not breakdown(r, "education").included
    assert sum(b.max_points for b in r.breakdown) == pytest.approx(100, abs=0.2)
    assert [f.status for f in r.findings] == ["matched", "weak", "missing"]


def test_score_is_labelled_as_an_estimate(taxonomy):
    r = match(req(skills=[strong("Python")], job={"required_skills": ["Python"]}), taxonomy)
    assert r.score == 100
    assert r.score_label == "estimated match"
    assert r.score_version == "v1"
    assert r.taxonomy_version == taxonomy.version
    assert DISCLAIMER in r.notes


def test_no_signals_gives_no_score(taxonomy):
    r = match(req(skills=[strong("Python")], job={}), taxonomy)
    assert r.score is None
    assert any(n.startswith("Not enough information") for n in r.notes)


def test_implied_skill_counts_with_its_evidence(taxonomy):
    r = match(
        req(skills=[strong("PostgreSQL", "Wrote PostgreSQL reports.")], job={"required_skills": ["SQL"]}),
        taxonomy,
    )
    f = finding(r, "SQL")
    assert (f.status, f.via) == ("matched", "PostgreSQL")
    assert f.evidence[0].text == "Wrote PostgreSQL reports."


def test_relational_databases_shown_through_a_relational_database(taxonomy):
    r = match(req(skills=[strong("MySQL")], job={"required_skills": ["Relational Databases"]}), taxonomy)
    assert (finding(r, "Relational Databases").status, finding(r, "Relational Databases").via) == ("matched", "MySQL")


def test_note_names_where_the_evidence_is(taxonomy):
    cert = {"name": "AWS", "strength": "strong", "evidence": [ev("AWS Certified Developer - Associate", "certifications")]}
    r = match(req(skills=[cert, strong("Python")], job={"required_skills": ["AWS", "Python"]}), taxonomy)
    assert finding(r, "AWS").note == "Shown in a certification."
    assert finding(r, "Python").note == "Shown in work experience."


def test_strong_implied_beats_weak_direct(taxonomy):
    r = match(req(skills=[weak("SQL"), strong("PostgreSQL")], job={"required_skills": ["SQL"]}), taxonomy)
    assert (finding(r, "SQL").status, finding(r, "SQL").via) == ("matched", "PostgreSQL")


def test_candidate_added_skill_counts_as_listed_only(taxonomy):
    added = {"name": "Kubernetes", "strength": "strong", "source": "candidate"}
    r = match(req(skills=[added], job={"required_skills": ["Kubernetes"]}), taxonomy)
    assert finding(r, "Kubernetes").status == "weak"
    assert r.score == 50
    assert any("added during review" in n for n in r.notes)


def test_candidate_added_skills_do_not_imply_others(taxonomy):
    added = {"name": "PostgreSQL", "strength": "strong", "source": "candidate"}
    r = match(req(skills=[added], job={"required_skills": ["SQL"]}), taxonomy)
    assert finding(r, "SQL").status == "missing"


def test_unrecognised_requirement_is_unclear_or_found_literally(taxonomy):
    sections = [{"type": "experience", "text": "Ran forklift safety training for the warehouse team.", "page": 1}]
    r = match(
        req(sections=sections, job={"required_skills": ["Forklift safety", "Underwater welding"]}),
        taxonomy,
    )
    found, unclear = finding(r, "Forklift safety"), finding(r, "Underwater welding")
    assert (found.status, found.recognized) == ("matched", False)
    assert found.evidence[0].section == "experience"
    assert (unclear.status, unclear.recognized, unclear.evidence) == ("unclear", False, [])


def test_duplicates_and_required_over_preferred(taxonomy):
    r = match(
        req(skills=[strong("JavaScript")], job={"required_skills": ["JS", "JavaScript"], "preferred_skills": ["javascript"]}),
        taxonomy,
    )
    assert [(f.skill, f.requirement) for f in r.findings] == [("JavaScript", "required")]
    assert not breakdown(r, "preferred_skills").included


@pytest.mark.parametrize(
    "resume_level, equivalent, expected",
    [("master", False, 1.0), ("bachelor", False, 0.5), (None, True, 0.5), (None, False, 0.0)],
)
def test_education_signal(taxonomy, resume_level, equivalent, expected):
    r = match(
        req(
            education={"highest_level": resume_level, "certifications": []},
            job={"education_requirement": {"level": "master", "equivalent_experience_ok": equivalent}},
        ),
        taxonomy,
    )
    assert breakdown(r, "education").value == expected
    assert r.score == round(100 * expected)


@pytest.mark.parametrize(
    "any_of, value, detail",
    [
        (True, 1.0, "Any one of AWS, Microsoft Azure certification accepted; AWS found"),
        (False, 0.5, "1 of 2 certifications found"),
    ],
)
def test_certification_requirement(taxonomy, any_of, value, detail):
    r = match(
        req(
            education={"highest_level": None, "certifications": ["AWS Certified Cloud Practitioner"]},
            job={"education_requirement": {"certifications": ["AWS", "Microsoft Azure"], "certifications_any_of": any_of}},
        ),
        taxonomy,
    )
    b = breakdown(r, "education")
    assert (b.value, b.detail) == (value, detail)


def test_either_or_requirement_counts_once(taxonomy):
    r = match(
        req(
            skills=[strong("FastAPI"), strong("Python")],
            job={"required_skills": ["Python", "Django", "FastAPI"], "alternatives": [["Django", "FastAPI"]]},
        ),
        taxonomy,
    )
    # Two requirements: Python, and "Django or FastAPI" (met by FastAPI).
    assert r.score == 100
    assert breakdown(r, "required_skills").detail == "2 of 2 shown with evidence; 1 either/or requirement counted once"
    django = finding(r, "Django")
    assert django.status == "missing" and django.alternatives == ["FastAPI"]
    assert django.note == "Not found, but the job accepts FastAPI instead, which the resume shows."


def test_either_or_group_takes_the_best_member(taxonomy):
    r = match(
        req(skills=[weak("Redux")], job={"required_skills": ["Redux", "Zustand"], "alternatives": [["Redux", "Zustand"]]}),
        taxonomy,
    )
    assert r.score == 50  # one requirement, met only by a listed skill


def test_either_or_groups_across_kinds_are_ignored(taxonomy):
    r = match(
        req(
            skills=[strong("Django")],
            job={"required_skills": ["Django"], "preferred_skills": ["FastAPI"], "alternatives": [["Django", "FastAPI"]]},
        ),
        taxonomy,
    )
    assert finding(r, "FastAPI").alternatives == []
    assert breakdown(r, "preferred_skills").value == 0.0


def test_either_or_groups_are_read_from_the_description_when_omitted(taxonomy):
    description = "Requirements:\n- Python\n- Django or FastAPI\n- Celery or RQ\n"
    job = {"required_skills": ["Python", "Django", "FastAPI", "Celery"], "description": description}
    r = match(req(skills=[strong("FastAPI"), strong("Python")], job=job), taxonomy)
    # Django|FastAPI applies; Celery|RQ doesn't, because the job doesn't list RQ.
    assert finding(r, "Django").alternatives == ["FastAPI"]
    assert finding(r, "Celery").alternatives == []
    assert breakdown(r, "required_skills").detail == "2 of 3 shown with evidence; 1 either/or requirement counted once"

    # An explicit empty list means "no groups": the description isn't consulted for them.
    r = match(req(skills=[strong("FastAPI"), strong("Python")], job={**job, "alternatives": []}), taxonomy)
    assert finding(r, "Django").alternatives == []


def test_relevance_prefers_matching_experience(taxonomy):
    responsibilities = ["Design and build REST APIs in Python", "Write efficient SQL queries and reports"]
    related = [{"type": "experience", "text": "Built a REST API in Python for inventory.\nWrote SQL reports for finance.", "page": 1}]
    unrelated = [{"type": "experience", "text": "Planned social media campaigns for a bakery.\nOrganised weekly team events.", "page": 1}]

    good = match(req(sections=related, job={"responsibilities": responsibilities}), taxonomy)
    bad = match(req(sections=unrelated, job={"responsibilities": responsibilities}), taxonomy)
    assert breakdown(good, "relevant_experience").value > 0.8
    assert breakdown(bad, "relevant_experience").value < 0.2
    assert good.relevance_pairs[0].section == "experience"


def test_skills_read_from_description_when_not_listed(taxonomy):
    r = match(
        req(skills=[strong("Python")], job={"description": "Requirements\n- Python\n- Docker\nNice to have\n- Redis"}),
        taxonomy,
    )
    assert [(f.skill, f.requirement) for f in r.findings] == [
        ("Python", "required"), ("Docker", "required"), ("Redis", "preferred"),
    ]
    assert any("read from its description" in n for n in r.notes)
