"""Job description -> required / preferred skills, years, responsibilities, education."""

from app.parsing.job import parse_job_text

JD = """Backend Developer (Python)
About us
We are a growing logistics startup. We love React and Go for internal tools.
Responsibilities
- Design and build REST APIs in Python
- Write efficient SQL queries and reports
- Containerise services and maintain CI/CD pipelines
Requirements
- 2+ years of experience with Python and Django or FastAPI
- Strong SQL skills (PostgreSQL preferred)
- Experience with Docker and Kubernetes
- Bachelor's degree in Computer Science or equivalent experience
Nice to have
- AWS, Redis
- Familiarity with React is a plus
"""


def names(skills):
    return [s.name for s in skills]


def test_required_and_preferred(taxonomy):
    job = parse_job_text(JD, taxonomy)
    assert set(names(job.required)) == {"REST API", "Python", "SQL", "CI/CD", "Django", "FastAPI", "Docker", "Kubernetes"}
    assert set(names(job.preferred)) == {"PostgreSQL", "AWS", "Redis", "React"}


def test_about_us_is_ignored(taxonomy):
    job = parse_job_text(JD, taxonomy)
    assert "Go" not in names(job.required) + names(job.preferred)


def test_title_years_education_responsibilities(taxonomy):
    job = parse_job_text(JD, taxonomy)
    assert job.title == "Backend Developer (Python)"
    assert job.experience_min_years == 2
    assert job.education.level == "bachelor"
    assert job.education.equivalent_experience_ok is True
    assert job.responsibilities == [
        "Design and build REST APIs in Python",
        "Write efficient SQL queries and reports",
        "Containerise services and maintain CI/CD pipelines",
    ]


def test_explicit_title_wins(taxonomy):
    assert parse_job_text(JD, taxonomy, title="Python Engineer").title == "Python Engineer"


def test_cues_without_headings(taxonomy):
    text = "You must know Java and Spring Boot. Kafka is a plus. Experience with Docker is required."
    job = parse_job_text(text, taxonomy)
    assert set(names(job.required)) == {"Java", "Spring Boot", "Docker"}
    assert names(job.preferred) == ["Apache Kafka"]


def test_preferred_after_skill_in_brackets(taxonomy):
    job = parse_job_text("Requirements\n- MySQL, Redis (preferred)", taxonomy)
    assert names(job.required) == ["MySQL"]
    assert names(job.preferred) == ["Redis"]


def test_required_wins_when_listed_both_ways(taxonomy):
    text = "Requirements\n- Python\nNice to have\n- Python, Docker"
    job = parse_job_text(text, taxonomy)
    assert names(job.required) == ["Python"]
    assert names(job.preferred) == ["Docker"]


def test_preferred_cue_overrides_requirements_heading(taxonomy):
    job = parse_job_text("Requirements\n- SQL\n- Docker is a big plus", taxonomy)
    assert names(job.required) == ["SQL"]
    assert names(job.preferred) == ["Docker"]


def test_years_in_words_and_ranges(taxonomy):
    assert parse_job_text("Requirements\n- Three years of experience in Python", taxonomy).experience_min_years == 3
    assert parse_job_text("Requirements\n- 3-5 years experience with Java", taxonomy).experience_min_years == 3
    assert parse_job_text("Freshers welcome. Python required.", taxonomy).experience_min_years == 0
    # A number of years that isn't about experience is not a requirement.
    assert parse_job_text("We have been in business for 10 years. Python required.", taxonomy).experience_min_years is None


def test_master_or_phd_takes_the_lower_level(taxonomy):
    job = parse_job_text("Requirements\n- Master's degree or PhD in Statistics", taxonomy)
    assert job.education.level == "master"
    assert job.education.equivalent_experience_ok is False


def test_certification_only_requirement(taxonomy):
    job = parse_job_text("Requirements\n- Must hold an AWS certification\n- Linux", taxonomy)
    assert job.education is not None
    assert job.education.level is None
    assert job.education.certifications == ["AWS"]


def test_trailing_ideally_only_covers_what_follows(taxonomy):
    job = parse_job_text("Requirements\n- Solid understanding of relational databases, ideally PostgreSQL", taxonomy)
    assert names(job.required) == ["Relational Databases"]
    assert names(job.preferred) == ["PostgreSQL"]


def test_either_or_groups(taxonomy):
    text = (
        "Requirements\n- Strong experience with Django or FastAPI\n- Docker and Kubernetes\n- HTML/CSS\n"
        "Nice to have\n- Celery, Redis or RabbitMQ\n- AWS, GCP"
    )
    job = parse_job_text(text, taxonomy)
    assert job.alternatives == [["Django", "FastAPI"], ["Celery", "Redis", "RabbitMQ"]]


def test_either_or_group_dropped_when_a_member_is_required_alone(taxonomy):
    text = "Requirements\n- Python\n- Python or Go for scripting"
    job = parse_job_text(text, taxonomy)
    assert job.alternatives == []
    assert set(names(job.required)) == {"Python", "Go"}


def test_certifications_any_of_or_all(taxonomy):
    any_of = parse_job_text("Requirements\n- Must hold a Certified Kubernetes Administrator or AWS certification", taxonomy)
    assert any_of.education.certifications == ["AWS", "Kubernetes"] and any_of.education.certifications_any_of
    all_of = parse_job_text("Requirements\n- Must hold AWS and Microsoft Azure certifications", taxonomy)
    assert not all_of.education.certifications_any_of


def test_years_inside_a_requirements_list(taxonomy):
    assert parse_job_text("Qualifications\n- 4+ years in DevOps or SRE roles", taxonomy).experience_min_years == 4
    assert parse_job_text("Qualifications\n- A 4 year degree in Computing", taxonomy).experience_min_years is None


def test_responsibilities_fallback_without_heading(taxonomy):
    text = "Data Analyst\nYou will build dashboards for the sales team every week.\nSQL, Excel, Power BI required."
    job = parse_job_text(text, taxonomy)
    assert job.responsibilities == ["You will build dashboards for the sales team every week."]
