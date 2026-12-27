from functools import lru_cache
from typing import Literal

from pydantic import Field, SecretStr
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    """Service settings, read from environment variables or ai-service/.env."""

    model_config = SettingsConfigDict(env_file=".env", env_prefix="AI_", extra="ignore")

    # Shared secret Laravel sends in the X-Internal-Token header.
    internal_token: str = Field(min_length=32)
    max_upload_bytes: int = 5 * 1024 * 1024
    max_pdf_pages: int = 5
    # JSON bodies (parse-job, match) are small; anything bigger is refused before it is read.
    max_json_bytes: int = 1024 * 1024
    # Scoring formula version; see app/matching/scoring.py VERSIONS. Stored with every analysis.
    score_version: str = "v1"

    # Language-model features (Phase 6). Scoring never uses them; with "none" they are switched off.
    llm_provider: Literal["none", "ollama", "anthropic"] = "none"
    llm_timeout: float = 180.0  # seconds for one model call; a local model's first call also loads it
    # Ollama: a model running on this computer. Resume text never leaves the machine.
    ollama_url: str = "http://127.0.0.1:11434"
    ollama_model: str = "llama3.2"
    ollama_keep_alive: str = "30m"  # keep the model loaded between requests
    # Context window in tokens. Smaller uses less graphics memory, so more of the model fits on the
    # GPU and it answers faster; too small and long resumes are refused (never silently cut).
    ollama_num_ctx: int = Field(8192, ge=2048, le=131072)
    # Claude API. Credentials: AI_ANTHROPIC_API_KEY here, or ANTHROPIC_API_KEY / `ant auth login` for the SDK.
    anthropic_model: str = "claude-opus-5-5"
    anthropic_effort: Literal["", "low", "medium", "high"] = "low"  # "" leaves the model's default
    anthropic_api_key: SecretStr | None = None

    # Test questions (Phase 11). With a Gemini key, Gemini writes them from skill names and a job's duties;
    # without one, the model above does. Resumes, answers and names never go to Gemini.
    gemini_api_key: SecretStr | None = None
    gemini_model: str = "gemini-3.8-flash"
    gemini_backup_model: str = "gemini-3.5-flash-lite"  # writes while the main one is overloaded; "" for none
    gemini_thinking: Literal["low", "medium", "high"] = "low"
    # Compare drafted answers with the official documentation pages in data/doc_sources.json.
    source_check: bool = True


@lru_cache
def get_settings() -> Settings:
    return Settings()
