"""Resume text -> sections, skills with evidence, education. All content is fictional."""

from conftest import lines_of

from app.parsing import education
from app.parsing.resume import detect_heading, parse_resume_lines
from app.text import merge_wrapped, normalize_line

RESUME = """
Asha Sample
Example City | asha.sample@example.com | github.com/asha-sample
PROFESSIONAL SUMMARY
Backend developer who enjoys building REST APIs in Python.
TECHNICAL SKILLS
Languages: Python, C, C++, SQL
Frameworks: Django, React
Tools: Git, Docker
WORK EXPERIENCE
Software Engineer, Example Logistics (Jan 2024 - Present)
• Built a REST API in Python with FastAPI for an internal inventory tool used by
40 staff.
• Wrote PostgreSQL reports for the finance team.
Tech stack: FastAPI, PostgreSQL, Redis
PROJECTS
Job Board - a demo project
- Deployed a Django app on AWS with GitHub Actions running the tests.
EDUCATION
B.Tech in Computer Engineering, Example Institute, 2019 - 2023
CERTIFICATIONS
AWS Certified Cloud Practitioner
PERSONAL DETAILS
Date of birth: 01/01/2000 | Gender: Female | Marital status: Single
"""


def parsed(taxonomy, text=RESUME):
    return parse_resume_lines(lines_of(text), taxonomy)


def skill(result, name):
    return next((s for s in result.skills if s.name == name), None)


def test_sections_are_detected_in_order(taxonomy):
    r = parsed(taxonomy)
    assert [s.type for s in r.sections] == [
        "header", "summary", "skills", "experience", "projects", "education", "certifications",
    ]


def test_personal_details_are_dropped(taxonomy):
    r = parsed(taxonomy)
    assert "personal_details_removed" in r.warnings
    all_text = " ".join(i.text for s in r.sections for i in s.items)
    assert "Gender" not in all_text and "Date of birth" not in all_text


def test_inline_labels_inside_skills_stay_in_skills(taxonomy):
    skills_section = next(s for s in parsed(taxonomy).sections if s.type == "skills")
    assert len(skills_section.items) == 3


def test_tech_stack_label_under_a_job_stays_with_the_job(taxonomy):
    exp = next(s for s in parsed(taxonomy).sections if s.type == "experience")
    assert any(i.text.startswith("Tech stack:") for i in exp.items)


def test_wrapped_bullet_is_joined(taxonomy):
    exp = next(s for s in parsed(taxonomy).sections if s.type == "experience")
    assert any(i.text.endswith("used by 40 staff.") and i.text.startswith("Built a REST API") for i in exp.items)


def test_strength_depends_on_section(taxonomy):
    r = parsed(taxonomy)
    assert skill(r, "FastAPI").strength == "strong"  # experience
    assert skill(r, "Django").strength == "strong"  # projects
    assert skill(r, "React").strength == "weak"  # skills list only
    assert skill(r, "C").strength == "weak"
    assert skill(r, "C++").strength == "weak"


def test_evidence_has_section_page_and_sentence(taxonomy):
    ev = skill(parsed(taxonomy), "PostgreSQL").evidence[0]
    assert ev.section == "experience" and ev.page == 1
    assert ev.text == "Wrote PostgreSQL reports for the finance team."


def test_header_links_are_not_skills(taxonomy):
    assert skill(parsed(taxonomy), "GitHub") is None


def test_education_and_certifications(taxonomy):
    r = parsed(taxonomy)
    assert r.education_level == "bachelor"
    assert r.certifications == ["AWS Certified Cloud Practitioner"]


def test_resume_without_headings_uses_sentences_as_evidence(taxonomy):
    text = """
    Demo Person
    Python, SQL, Docker, Git
    Built a reporting service in Python that exports SQL data to spreadsheets every night.
    """
    r = parsed(taxonomy, text)
    assert "no_sections" in r.warnings
    assert skill(r, "Python").strength == "strong"
    assert skill(r, "Docker").strength == "weak"


def test_resume_without_headings_still_finds_the_degree(taxonomy):
    text = """
    Demo Person
    Built a reporting service in Python that exports SQL data to spreadsheets every night.
    M.Tech in Artificial Intelligence, Example Institute
    """
    assert parsed(taxonomy, text).education_level == "master"


def test_detect_heading_variants():
    assert detect_heading("TECHNICAL SKILLS")[0] == "skills"
    assert detect_heading("E X P E R I E N C E")[0] == "experience"
    assert detect_heading("2. Projects")[0] == "projects"
    assert detect_heading("Skills & Tools:")[0] == "skills"
    assert detect_heading("Certifications: AWS Certified Developer") == (
        "certifications", "Certifications", "AWS Certified Developer",
    )
    assert detect_heading("Built a REST API for the skills team") is None


def test_merge_wrapped_keeps_separate_sentences_apart():
    items = merge_wrapped([("Fixed bugs in the admin panel.", 1), ("Added tests for billing.", 1)])
    assert [t for t, _ in items] == ["Fixed bugs in the admin panel.", "Added tests for billing."]
    joined = merge_wrapped([("Improved the develop-", 1), ("ment workflow", 1)])
    assert joined == [("Improved the development workflow", 1)]


def test_a_bullet_the_pdf_gives_no_text_for_still_starts_a_new_item():
    # Helvetica's "•" in generated PDFs often comes out of pdfplumber as "(cid:127)". Without this,
    # a long role line ("... (Jun 2025 - Present)") swallowed the first bullet under it.
    lines = [
        normalize_line("Junior Software Developer - Example Systems Pvt Ltd (Jun 2025 - Present)"),
        normalize_line("(cid:127) Built REST API endpoints in FastAPI for an internal tool."),
        normalize_line("(cid:127)Wrote Pytest tests for every endpoint."),
    ]
    assert lines[1] == "• Built REST API endpoints in FastAPI for an internal tool."
    assert [t for t, _ in merge_wrapped([(line, 1) for line in lines])] == [
        "Junior Software Developer - Example Systems Pvt Ltd (Jun 2025 - Present)",
        "Built REST API endpoints in FastAPI for an internal tool.",
        "Wrote Pytest tests for every endpoint.",
    ]
    # Inside a line it is still just removed.
    assert normalize_line("Python (cid:3) Django") == "Python Django"


def test_education_levels():
    assert education.levels_in("B.Tech in Computer Engineering") == ["bachelor"]
    assert education.levels_in("M.Sc. Data Science; B.Sc. Physics") == ["master", "bachelor"]
    assert education.levels_in("PhD in Machine Learning") == ["phd"]
    assert education.levels_in("MS in Computer Science") == ["master"]
    assert education.levels_in("Bachelor's or Master's degree") == ["master", "bachelor"]
    assert education.levels_in("A degree in Computer Science") == ["bachelor"]
    # Ordinary words are not degrees.
    assert education.levels_in("Should be in the office; response in 200 ms in total") == []
