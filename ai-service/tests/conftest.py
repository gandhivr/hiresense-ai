import io

import pytest
from fastapi.testclient import TestClient
from reportlab.lib.pagesizes import A4
from reportlab.pdfgen import canvas

from app.config import Settings, get_settings
from app.main import app
from app.skills import get_taxonomy

TOKEN = "t" * 40

# No test reads ai-service/.env: a test that needs a setting sets it, so results are the same here and in CI.
Settings.model_config["env_file"] = None


@pytest.fixture(scope="session")
def taxonomy():
    return get_taxonomy()


@pytest.fixture
def client(monkeypatch):
    monkeypatch.setenv("AI_INTERNAL_TOKEN", TOKEN)
    # Whatever .env says, tests never call a real model; test_llm.py installs a fake one.
    monkeypatch.setenv("AI_LLM_PROVIDER", "none")
    monkeypatch.setenv("AI_GEMINI_API_KEY", "")
    monkeypatch.setenv("AI_SOURCE_CHECK", "false")  # it would read documentation pages
    get_settings.cache_clear()
    yield TestClient(app)
    get_settings.cache_clear()


@pytest.fixture
def auth():
    return {"X-Internal-Token": TOKEN}


def make_pdf(pages: list[list[str]]) -> bytes:
    """A text PDF with one list of lines per page (fictional content only)."""
    buf = io.BytesIO()
    c = canvas.Canvas(buf, pagesize=A4)
    for lines in pages:
        y = 800
        for line in lines:
            c.drawString(50, y, line)
            y -= 16
        c.showPage()
    c.save()
    return buf.getvalue()


def lines_of(text: str, page: int = 1) -> list[tuple[str, int]]:
    return [(line.strip(), page) for line in text.strip().splitlines() if line.strip()]
