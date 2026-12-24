"""The internal HTTP API Laravel calls. PDFs are generated on the fly with fictional text."""

from conftest import make_pdf

RESUME_PAGES = [
    [
        "Demo Candidate",
        "SKILLS",
        "Python, Django, SQL, Git, Docker",
        "EXPERIENCE",
        "Built a REST API with Django REST Framework for a demo inventory app.",
        "Wrote SQL reports for the finance team every month.",
    ],
    [
        "PROJECTS",
        "Analysed sample sales data with Pandas and Matplotlib.",
        "EDUCATION",
        "B.Tech Computer Engineering",
    ],
]


def upload(client, auth, data, name="resume.pdf"):
    return client.post("/internal/v1/parse-resume", headers=auth, files={"file": (name, data, "application/pdf")})


def test_parse_resume(client, auth):
    r = upload(client, auth, make_pdf(RESUME_PAGES))
    assert r.status_code == 200, r.text
    body = r.json()
    assert body["page_count"] == 2
    assert body["parser_version"] == "resume-v1"
    assert [s["type"] for s in body["sections"]] == ["header", "skills", "experience", "projects", "education"]
    by_name = {s["name"]: s for s in body["skills"]}
    # Longest match: the experience line names "Django REST Framework" (which implies Django when matching).
    assert by_name["Django REST Framework"]["strength"] == "strong"
    assert by_name["Django"]["strength"] == "weak"
    assert by_name["Docker"]["strength"] == "weak"
    assert by_name["Pandas"]["evidence"][0]["page"] == 2
    assert body["education"]["highest_level"] == "bachelor"


def test_parse_resume_requires_token(client):
    r = client.post("/internal/v1/parse-resume", files={"file": ("r.pdf", make_pdf(RESUME_PAGES), "application/pdf")})
    assert r.status_code == 401


def test_not_a_pdf(client, auth):
    r = upload(client, auth, b"hello, this is plain text pretending to be a resume", "resume.pdf")
    assert r.status_code == 422
    assert r.json()["detail"]["code"] == "not_pdf"


def test_too_many_pages(client, auth):
    r = upload(client, auth, make_pdf([["Page text that is long enough to count as content."]] * 6))
    assert r.status_code == 422
    assert r.json()["detail"]["code"] == "too_many_pages"


def test_pdf_without_text(client, auth):
    r = upload(client, auth, make_pdf([[]]))
    assert r.status_code == 422
    assert r.json()["detail"]["code"] == "no_text"


def test_broken_pdf(client, auth):
    r = upload(client, auth, b"%PDF-1.7\n" + b"\x00garbage" * 50)
    assert r.status_code == 422
    assert r.json()["detail"]["code"] == "unreadable"


def test_upload_too_large(client, auth, monkeypatch):
    monkeypatch.setenv("AI_MAX_UPLOAD_BYTES", "2000")
    from app.config import get_settings

    get_settings.cache_clear()
    r = upload(client, auth, make_pdf(RESUME_PAGES) + b" " * 70_000)
    assert r.status_code == 413
    assert r.json()["detail"]["code"] == "too_large"


def test_json_body_too_large(client, auth):
    r = client.post(
        "/internal/v1/parse-job",
        headers={**auth, "Content-Type": "application/json"},
        content=b'{"description": "' + b"a" * (1024 * 1024 + 10) + b'"}',
    )
    assert r.status_code == 413
    assert "X-Correlation-ID" in r.headers


def test_parse_job(client, auth):
    r = client.post(
        "/internal/v1/parse-job",
        headers=auth,
        json={"title": "Data Analyst", "description": "Requirements\n- SQL and Excel\n- 1+ years of experience\nNice to have\n- Power BI"},
    )
    assert r.status_code == 200, r.text
    body = r.json()
    assert body["title"] == "Data Analyst"
    assert [s["name"] for s in body["required_skills"]] == ["SQL", "Microsoft Excel"]
    assert [s["name"] for s in body["preferred_skills"]] == ["Power BI"]
    assert body["experience_min_years"] == 1


def test_parse_job_validates_input(client, auth):
    assert client.post("/internal/v1/parse-job", headers=auth, json={"description": ""}).status_code == 422


def test_match(client, auth):
    payload = {
        "resume": {
            "skills": [
                {"name": "Python", "strength": "strong", "evidence": [{"text": "Built a REST API in Python.", "section": "experience", "page": 1}]},
                {"name": "SQL", "strength": "weak"},
            ],
            "sections": [{"type": "experience", "text": "Built a REST API in Python.", "page": 1}],
        },
        "job": {"required_skills": ["Python", "SQL", "Docker"], "responsibilities": ["Build REST APIs in Python"]},
    }
    r = client.post("/internal/v1/match", headers={**auth, "X-Correlation-ID": "run-42"}, json=payload)
    assert r.status_code == 200, r.text
    assert r.headers["X-Correlation-ID"] == "run-42"
    body = r.json()
    assert body["score_label"] == "estimated match"
    assert 0 <= body["score"] <= 100
    assert [f["status"] for f in body["findings"]] == ["matched", "weak", "missing"]
    assert {b["signal"] for b in body["breakdown"]} == {
        "required_skills", "preferred_skills", "relevant_experience", "education",
    }
