"""Phase 11: who writes test questions (Gemini, without ever seeing a resume), and how their answers are checked
against documentation. No test here reaches the internet."""

import json

import httpx
import pytest

from app.config import get_settings
from app.llm import sources
from app.llm.drafts import job_plan
from app.llm.gemini import GeminiProvider
from app.llm.providers import LLMError, ProviderStatus, _once, get_provider, get_question_writer
from app.llm.schemas import DraftedQuestion, JobInterviewRequest
from app.llm.sources import Page, Passage, check_answers, closest, pages_for, passages_in, read_pages
from app.main import app
from tests.test_llm import FakeProvider

BANK = "/internal/v1/llm/draft-questions"
JOB_INTERVIEW = "/internal/v1/llm/draft-job-interview"
SCHEMA = {"type": "object", "properties": {"a": {"type": "string"}}, "required": ["a"], "additionalProperties": False}


# --------------------------------------------------------------------------------------- Gemini


def gemini(*responses, sent=None, waits=None, **options):
    left = list(responses)

    def handle(request: httpx.Request) -> httpx.Response:
        if sent is not None:
            sent.append(request)
        answer = left.pop(0)
        if isinstance(answer, Exception):
            raise answer
        return answer

    return GeminiProvider("test-key", "gemini-test", "low", 30, transport=httpx.MockTransport(handle),
                          sleep=(waits if waits is not None else []).append, **options)


def answered(text, status="completed"):
    return httpx.Response(200, json={"status": status, "steps": [
        {"type": "thought", "content": [{"type": "text", "text": "not the answer"}]},
        {"type": "model_output", "content": [{"type": "text", "text": text}]},
    ], "usage": {"total_input_tokens": 5}})


def failed(status, code="x", message="no"):
    return httpx.Response(status, json={"error": {"code": code, "message": message}})


def ask(provider):
    return provider.complete_json(system="Be brief.", user="Say a.", schema=SCHEMA, max_output_tokens=500)


def test_gemini_is_asked_for_json_and_told_not_to_keep_it():
    sent = []
    assert ask(gemini(answered('{"a": "yes"}'), sent=sent)) == '{"a": "yes"}'
    body = json.loads(sent[0].content)
    assert body["store"] is False
    assert body["response_format"]["schema"] == SCHEMA and body["system_instruction"] == "Be brief."
    assert body["generation_config"]["max_output_tokens"] > 500  # room to think
    assert sent[0].headers["x-goog-api-key"] == "test-key" and "test-key" not in str(sent[0].url)


def test_a_short_limit_is_waited_out_and_a_daily_one_is_not():
    waits = []
    assert ask(gemini(failed(429, "rate_limit_exceeded"), failed(503), answered('{"a": "b"}'), waits=waits)) == '{"a": "b"}'
    assert waits == [5, 20]
    with pytest.raises(LLMError, match="daily limit") as e:
        ask(gemini(failed(429, "quota_exceeded")))
    assert e.value.code == "unavailable"


@pytest.mark.parametrize("response,code,words", [
    (failed(401), "unavailable", "API key"),
    (failed(400, message="API key not valid"), "unavailable", "API key"),
    (failed(404), "unavailable", "wasn't found"),
    (answered('{"a": "b', status="incomplete"), "malformed", "cut off"),
    (answered("", status="failed"), "refused", "didn't answer"),
])
def test_gemini_errors_are_said_plainly(response, code, words):
    with pytest.raises(LLMError, match=words) as e:
        ask(gemini(response))
    assert e.value.code == code


@pytest.mark.parametrize("trouble", [failed(503), failed(429, "quota_exceeded"), httpx.ReadTimeout("slow")])
def test_a_busy_model_hands_over_to_the_backup(trouble):
    sent, waits, now = [], [], [0.0]
    ok = answered('{"a": "b"}')
    p = gemini(trouble, ok, ok, ok, ok, sent=sent, waits=waits, backup="gemini-small", clock=lambda: now[0])
    assert p.model == "gemini-test"
    assert ask(p) == '{"a": "b"}' and p.model == "gemini-small"  # named as the writer of this answer
    assert waits == []  # nobody waits for the busy one
    now[0] = 599
    ask(p)
    now[0] = 630  # over ten minutes, but its last answer is fresh: still the same writer
    assert p.model == "gemini-small"
    ask(p)
    now[0] = 700
    assert p.model == "gemini-test"
    ask(p)
    assert [json.loads(r.content)["model"] for r in sent] == ["gemini-test", "gemini-small", "gemini-small", "gemini-small", "gemini-test"]


def test_the_backup_does_not_hide_a_wrong_key_or_its_own_trouble():
    with pytest.raises(LLMError, match="API key"):
        ask(gemini(failed(401), backup="gemini-small"))
    waits = []
    with pytest.raises(LLMError, match="Try again in a few minutes"):
        ask(gemini(failed(503), failed(503), failed(503), failed(503), waits=waits, backup="gemini-small"))
    assert waits == [5, 20]


def test_gemini_status_is_remembered():
    sent = []
    p = gemini(httpx.Response(200, json={"name": "models/gemini-test"}), sent=sent)
    assert p.status().ready and p.status().ready
    assert len(sent) == 1 and sent[0].method == "GET"


# ------------------------------------------------------------------------- who is asked to write what


@pytest.fixture
def writers(client):
    """A model on this computer, and a separate one for test questions named like Gemini."""
    def install(local=(), questions=()):
        main, writer = FakeProvider(*local), FakeProvider(*questions)
        main.name, writer.name = "ollama", "gemini"
        app.dependency_overrides[get_provider] = lambda: main
        app.dependency_overrides[get_question_writer] = lambda: writer
        return main, writer
    yield install
    app.dependency_overrides.pop(get_provider, None)
    app.dependency_overrides.pop(get_question_writer, None)


def test_a_gemini_key_alone_chooses_the_question_writer(client, auth, monkeypatch):
    monkeypatch.setattr(GeminiProvider, "status", lambda self: ProviderStatus(self.name, self.model, True, "Ready"))
    monkeypatch.setenv("AI_GEMINI_API_KEY", "test-key")
    get_settings.cache_clear()
    body = client.get("/internal/v1/llm/status", headers=auth).json()
    assert body["enabled"] is False  # nothing that reads a resume is switched on by it
    assert body["question_writer"] == {"enabled": True, "provider": "gemini", "model": "gemini-3.8-flash", "ready": True, "message": "Ready"}


def test_a_model_is_built_once_for_each_settings_object(client):
    def build(settings):
        return []  # stands in for a provider

    seen = []
    for _ in range(50):  # an old settings object's address is soon used again
        get_settings.cache_clear()
        built = _once(build)
        assert _once(build) is built and not any(built is old for old in seen)
        seen.append(built)


CHOICE = {
    "Q1": {"question": "Which command creates a new branch and switches to it?", "reason": "-c creates it.", "right": "git switch -c work",
           "wrong": ["git branch -d work", "git merge work", "git fetch work"]},
}


def test_the_team_s_own_questions_are_not_sent_to_gemini(client, auth, writers):
    _, writer = writers(questions=[CHOICE, {"Q1": {"thinking": "", "answer": "A"}}])
    mine = "Which secret question did our team write about Git?"
    r = client.post(BANK, headers=auth, json={"topic": "Git", "type": "single_choice", "count": 1, "avoid": [mine]})
    assert r.status_code == 200, r.text
    assert all(mine not in call["user"] for call in writer.calls)


def test_a_draft_about_a_resume_never_goes_to_the_question_writer(client, auth, writers):
    points = ["Explains the choice", "Names a problem", "Says how it was checked"]
    main, writer = writers(local=[{"Q1": {"question": "How did you decide what to test first in the billing service?", "key_points": points}}])
    r = client.post("/internal/v1/llm/draft-interview", headers=auth, json={
        "job": {"title": "Tester", "required_skills": []}, "count": 1,
        "lines": [{"text": "Wrote unit tests for the billing service at a fictional shop", "section": "experience"}],
    })
    assert r.status_code == 200, r.text
    assert len(main.calls) == 1 and writer.calls == []


# ------------------------------------------------------------------- an interview for everyone who applies

JOB = {
    "title": "Backend Engineer", "required_skills": ["Python", "Docker"],
    "description": "Responsibilities:\n- Build and maintain booking APIs\n- Review code from other developers\n\nRequirements:\n- Python and Docker\nCall Asha on +91 98765 43210",
}


def test_the_job_s_duties_come_first_then_its_skills(taxonomy):
    chosen = job_plan(JobInterviewRequest(job=JOB, count=3), taxonomy)
    assert [(a.kind, a.text) for a in chosen] == [
        ("responsibility", "Build and maintain booking APIs"), ("responsibility", "Review code from other developers"), ("skill", "Python"),
    ]
    again = job_plan(JobInterviewRequest(job=JOB, count=3, used=["Build and maintain booking APIs", "python"]), taxonomy)
    assert [a.text for a in again] == ["Review code from other developers", "Docker"]


def test_a_job_interview_uses_the_job_alone(client, auth, writers):
    points = ["Asks what changed first", "Reads the logs", "Checks the fix with a test"]
    _, writer = writers(questions=[{
        "Q1": {"question": "A booking API starts to answer slowly after a release. What would you do?", "key_points": points},
        "Q2": {"question": "A colleague's change has no tests and is needed today. What would you write in your review?", "key_points": points},
        "Q3": {"question": "A Python script uses more and more memory as it runs. How would you find out why?", "key_points": points},
    }])
    r = client.post(JOB_INTERVIEW, headers=auth, json={"job": JOB, "count": 3})
    assert r.status_code == 200, r.text
    assert [q["about"]["kind"] for q in r.json()["questions"]] == ["responsibility", "responsibility", "skill"]
    assert r.json()["meta"]["prompt_version"] == "job-1"
    assert "98765" not in writer.calls[0]["user"] and "resume" not in writer.calls[0]["user"].lower()


def test_a_question_that_has_nothing_to_do_with_its_duty_is_left_out(client, auth, writers):
    points = ["Asks what changed first", "Says what they would do next", "Tells the team early"]
    writers(questions=[{
        "Q1": {"question": "You're working on a new feature and it's taking longer than expected. What would you do?", "key_points": points},
        "Q2": {"question": "A colleague asks you to review a change that has no tests. What would you do?", "key_points": points},
    }])
    r = client.post(JOB_INTERVIEW, headers=auth, json={"job": JOB, "count": 2})
    assert r.status_code == 200, r.text
    assert [q["about"]["text"] for q in r.json()["questions"]] == ["Review code from other developers"]
    assert r.json()["meta"]["dropped"] == 1


@pytest.mark.parametrize("opener", ["Python is a preferred skill for this job.", "The job requires knowledge of Python.", "We use Python here."])
def test_an_opener_about_the_job_is_cut_from_a_skill_question(client, auth, writers, opener):
    asked = "How would you find out why a Python script gets slower as it runs?"
    writers(questions=[{"Q1": {"question": f"{opener} {asked}", "key_points": []}}])
    job = {"title": "Backend Engineer", "required_skills": ["Python"]}
    r = client.post(JOB_INTERVIEW, headers=auth, json={"job": job, "count": 1})
    assert r.status_code == 200, r.text
    assert [q["body"] for q in r.json()["questions"]] == [asked]


def test_a_resume_can_t_be_sent_with_a_job_interview():
    assert not {"lines", "resume", "gaps", "evidenced_skills"} & set(JobInterviewRequest.model_fields)


# ------------------------------------------------------------------------------- the documentation

DOCS = Page("Git documentation", "Branches", "https://git-scm.com/docs/example")
TEXT = "The -c option of git switch creates a new branch and then switches to it in one step."
PASSAGES = [Passage(DOCS, "A commit records changes to the repository together with a message."), Passage(DOCS, TEXT),
            Passage(DOCS, "To delete a branch that is no longer needed, use git branch with the -d option.")]


def question(**changes):
    return DraftedQuestion(**{
        "type": "single_choice", "topic": "Git", "body": "Which command creates a branch and switches to it?", "marks": 1,
        "options": ["git merge", "git switch -c", "git fetch", "git tag"], "correct_option": 1, "checked": "agreed", **changes,
    })


def verdict(verdict="supports", quote=TEXT, passage="P1"):
    return {"Q1": {"thinking": "The page says so.", "verdict": verdict, "passage": passage, "quote": quote}}


def checked(answer, q=None, topic="Git"):
    return check_answers([q or question()], topic, FakeProvider(answer), read=lambda pages: PASSAGES)[0]


def test_a_quote_from_the_page_backs_the_answer():
    result = checked(verdict())
    assert (result.result, result.url, result.quote) == ("supported", DOCS.url, TEXT)


@pytest.mark.parametrize("answer", [
    verdict(quote="Git switch -c is the recommended way to create branches."),  # not in the page
    verdict(quote=PASSAGES[0].text),  # in the page, but says nothing about the answer
    verdict(quote="git switch"),  # too short to mean anything
    verdict("not_stated", quote=""),
])
def test_a_claim_the_page_does_not_back_is_not_found(answer):
    assert checked(answer).result == "not_found"


def test_a_page_that_says_otherwise_is_named():
    wrong = question(options=["git merge", "git switch -c", "git fetch", "git tag"], correct_option=0)
    assert checked(verdict("contradicts"), wrong).result == "contradicted"


def test_a_contradiction_the_quote_does_not_show_is_ignored():
    assert checked(verdict("contradicts")).result == "not_found"  # the quote says exactly what the answer says


def test_a_quote_about_something_else_backs_nothing():
    """Real claims of a small model: each quote is on the page and shares a word with the answer."""
    table = question(
        body="What is the purpose of the `CREATE TABLE` statement?", correct_option=0,
        options=["to define the structure of a table", "to create a view", "to create a function", "to delete a table"],
    )
    text = "In some cases it is useful to define table functions that can return different column sets."
    result = check_answers([table], "PostgreSQL", FakeProvider(verdict(quote=text)), read=lambda pages: [Passage(DOCS, text)])
    assert result[0].result == "not_found"

    status = question(body="What does `git status` do?", options=["shows the state of the repository", "merges", "deletes", "clones"], correct_option=0)
    text = "The reflog can tell you what was the current state of the repository yesterday, and shows old revisions."
    result = check_answers([status], "Git", FakeProvider(verdict(quote=text)), read=lambda pages: [Passage(DOCS, text)])
    assert result[0].result == "not_found"  # the words fit, but the passage isn't about git status


def test_word_endings_do_not_matter():
    image = question(body="What does `docker build` do?", options=["creates an image", "starts a network", "stops a volume", "logs in"], correct_option=0)
    text = "Run docker build when creating images from a Dockerfile and a context."
    assert check_answers([image], "Docker", FakeProvider(verdict(quote=text)), read=lambda pages: [Passage(DOCS, text)])[0].result == "supported"


def test_what_is_not_looked_up_says_so():
    nobody = FakeProvider()
    assert check_answers([question()], "Teamwork", nobody, read=lambda p: PASSAGES)[0].result == "no_documentation"
    assert check_answers([question(type="code")], "Git", nobody, read=lambda p: PASSAGES)[0].result == "no_documentation"
    assert check_answers([question()], "Git", nobody, read=lambda p: [])[0].result == "no_documentation"
    assert nobody.calls == []
    assert checked(LLMError("unavailable", "gone")).result == "not_checked"


def test_the_closest_passage_comes_first():
    assert closest("Which command creates a branch and switches to it?", "git switch -c", PASSAGES)[0].text == TEXT
    assert closest("What is a mutex?", "A lock", PASSAGES) == []


def test_pages_are_found_by_the_skill_in_a_topic():
    assert pages_for("PostgreSQL joins") == pages_for("postgresql") != ()
    assert pages_for("JavaScript closures") == pages_for("JavaScript") != pages_for("Java")
    assert pages_for("Negotiation") == ()


def test_menus_and_scripts_are_not_read():
    html = f"<nav><p>Home, and a long menu that nobody wants to read as if it were text</p></nav><script>var x = 'a long script text';</script><p>{TEXT}</p>"
    assert passages_in(html) == [TEXT]


def test_a_page_is_read_once_and_only_from_its_own_site(monkeypatch):
    monkeypatch.setattr(sources, "_cache", {})
    asked = []

    def handle(request):
        asked.append(str(request.url))
        if request.url.path == "/away":
            return httpx.Response(302, headers={"location": "http://169.254.169.254/latest"})
        return httpx.Response(200, html=f"<p>{TEXT}</p>")

    pages = (DOCS, Page("Git documentation", "Moved", "https://git-scm.com/away"))
    first = read_pages(pages, transport=httpx.MockTransport(handle))
    assert [p.text for p in first] == [TEXT]
    read_pages((DOCS,), transport=httpx.MockTransport(handle))
    assert sorted(asked) == ["https://git-scm.com/away", DOCS.url]


def test_every_listed_page_belongs_to_a_known_skill(taxonomy):
    data = json.loads(sources._FILE.read_text(encoding="utf-8"))["sources"]
    known = {s["name"] for s in json.loads((sources._FILE.parent / "skills.json").read_text(encoding="utf-8"))["skills"]}
    assert {skill for s in data for skill in s["skills"]} <= known
    urls = [p["url"] for s in data for p in s["pages"]]
    assert len(urls) == len(set(urls)) and all(u.startswith("https://") for u in urls)


# ---------------------------------------------------------------------------------- a verified round

OTHER = {"Q1": {"question": "Which command shows what changed but isn't committed yet?", "reason": "diff compares.", "right": "git diff HEAD",
                "wrong": ["git log", "git push", "git clone"]}}


def own(q, right=True):
    """The model's second look at its own question: the letter of the right option, or a wrong one."""
    from app.llm.drafts import _shuffled
    options, index = _shuffled(q["Q1"]["right"], q["Q1"]["wrong"], q["Q1"]["question"])
    return {"Q1": {"thinking": "", "answer": "ABCD"[index if right else (index + 1) % len(options)]}}


@pytest.fixture
def docs(monkeypatch):
    """Switches the documentation check on, with a verdict per call instead of the internet."""
    def install(*results):
        left = list(results)
        monkeypatch.setenv("AI_SOURCE_CHECK", "true")
        get_settings.cache_clear()
        monkeypatch.setattr(sources, "check_answers", lambda qs, topic, provider: [sources.SourceCheck(result=left.pop(0)) for _ in qs])
    return install


def verified(client, auth, **changes):
    r = client.post(BANK, headers=auth, json={"topic": "Git", "type": "single_choice", "count": 1, "verify": True, **changes})
    assert r.status_code == 200, r.text
    return r.json()


def test_an_answer_the_documentation_contradicts_is_replaced(client, auth, writers, docs):
    _, writer = writers(questions=[CHOICE, own(CHOICE), OTHER, own(OTHER)])
    docs("contradicted", "supported")
    body = verified(client, auth)
    assert [q["body"] for q in body["questions"]] == [OTHER["Q1"]["question"]]
    assert body["meta"]["dropped"] == 1 and body["questions"][0]["source"]["result"] == "supported"
    assert CHOICE["Q1"]["question"] in writer.calls[2]["user"]  # it is told what it just wrote


def test_a_doubtful_answer_stays_only_if_the_documentation_backs_it(client, auth, writers, docs):
    writers(questions=[CHOICE, own(CHOICE, right=False)])
    docs("supported")
    assert len(verified(client, auth)["questions"]) == 1

    writers(questions=[CHOICE, own(CHOICE, right=False), OTHER, own(OTHER, right=False)])
    docs("not_found", "not_found")
    body = verified(client, auth)
    assert body["questions"] == [] and body["meta"]["dropped"] == 2


def test_what_the_first_try_kept_survives_a_useless_second_one(client, auth, writers, docs):
    two = {"Q1": CHOICE["Q1"], "Q2": OTHER["Q1"]}
    looks = {"Q1": own(CHOICE)["Q1"], "Q2": own(OTHER, right=False)["Q1"]}
    writers(questions=[two, looks, "not json", "still not json"])
    docs("supported", "not_found")
    assert [q["body"] for q in verified(client, auth, count=2)["questions"]] == [CHOICE["Q1"]["question"]]
