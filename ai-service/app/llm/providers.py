"""One interface for the language model, whichever runs it: Ollama on this computer, the Claude API, or
(for test questions only) Gemini, in gemini.py.

A provider takes a system prompt, one user message and a JSON schema, and returns the model's JSON
text. Checking that text is the caller's job (tasks.py). Errors become LLMError with a code:
  unavailable  the model can't be reached or isn't set up (Laravel retries later)
  malformed    the answer wasn't usable (cut off, not JSON, failed the checks)
  refused      the model declined the request
  too_long     the request doesn't fit the local model's context window (AI_OLLAMA_NUM_CTX)
"""

from __future__ import annotations

import logging
import time
from collections.abc import Callable
from dataclasses import dataclass
from typing import Annotated, Protocol

import httpx
from fastapi import Depends

from app.config import Settings, get_settings

logger = logging.getLogger("hiresense.ai.llm")


class LLMError(Exception):
    def __init__(self, code: str, message: str):
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass(frozen=True)
class ProviderStatus:
    provider: str
    model: str
    ready: bool
    message: str


class LLMProvider(Protocol):
    name: str
    model: str

    def complete_json(self, *, system: str, user: str, schema: dict, max_output_tokens: int, steady: bool = False) -> str:
        """`steady` asks for no randomness, so the same request gets the same answer as far as the model allows."""
        ...

    def status(self) -> ProviderStatus: ...


class OllamaProvider:
    """A model served by Ollama (https://ollama.com) on this computer."""

    name = "ollama"

    def __init__(self, url: str, model: str, timeout: float, keep_alive: str, num_ctx: int = 8192):
        self.url = url.rstrip("/")
        self.model = model
        self.timeout = timeout
        self.keep_alive = keep_alive
        self.num_ctx = num_ctx

    def complete_json(self, *, system: str, user: str, schema: dict, max_output_tokens: int, steady: bool = False) -> str:
        # Ollama silently cuts a prompt that doesn't fit its context window, which could drop the
        # instructions or the facts. Refuse instead. About 3 characters a token over-estimates for English.
        estimate = (len(system) + len(user)) // 3 + max_output_tokens
        if estimate > self.num_ctx:
            logger.warning("ollama request too long: ~%d tokens for a %d-token context", estimate, self.num_ctx)
            raise LLMError(
                "too_long",
                "This is too long for the local AI model's settings. Ask the administrator to raise AI_OLLAMA_NUM_CTX.",
            )
        started = time.monotonic()
        try:
            r = httpx.post(
                f"{self.url}/api/chat",
                json={
                    "model": self.model,
                    "stream": False,
                    "format": schema,  # Ollama constrains the output to this JSON schema
                    "keep_alive": self.keep_alive,
                    "options": {"temperature": 0 if steady else 0.3, "num_ctx": self.num_ctx, "num_predict": max_output_tokens},
                    "messages": [{"role": "system", "content": system}, {"role": "user", "content": user}],
                },
                timeout=httpx.Timeout(self.timeout, connect=3.0),
            )
        except httpx.TimeoutException as e:
            raise LLMError("unavailable", "The local AI model took too long to answer.") from e
        except httpx.HTTPError as e:
            raise LLMError("unavailable", "The local AI model isn't running. Start Ollama and try again.") from e

        if r.status_code == 404:
            raise LLMError("unavailable", f"The model {self.model} isn't installed. Run: ollama pull {self.model}")
        if r.status_code != 200:
            logger.warning("ollama answered %s", r.status_code)
            raise LLMError("unavailable", "The local AI model returned an error.")
        body = r.json()
        # Sizes and timings only: never the prompt or the answer, which quote the resume.
        logger.info(
            "ollama %s: %s prompt + %s output tokens (context %d), load %.1fs, total %.1fs",
            self.model,
            body.get("prompt_eval_count"),
            body.get("eval_count"),
            self.num_ctx,
            (body.get("load_duration") or 0) / 1e9,
            time.monotonic() - started,
        )
        if body.get("done_reason") == "length":
            raise LLMError("malformed", "The answer was cut off.")
        return str((body.get("message") or {}).get("content") or "")

    def status(self) -> ProviderStatus:
        try:
            r = httpx.get(f"{self.url}/api/tags", timeout=3.0)
            r.raise_for_status()
            names = {m.get("name", "") for m in r.json().get("models", [])}
        except (httpx.HTTPError, ValueError):
            return ProviderStatus(self.name, self.model, False, "The local AI model isn't running. Start Ollama.")
        wanted = self.model if ":" in self.model else f"{self.model}:latest"
        if self.model not in names and wanted not in names:
            return ProviderStatus(self.name, self.model, False, f"Run `ollama pull {self.model}` to install the model.")
        return ProviderStatus(self.name, self.model, True, "Ready")


# Models that take the server-side refusal fallback (`fallbacks: "default"`). Others are called without it.
_FALLBACK_MODELS = {"claude-opus-5-5", "claude-opus-5", "claude-sonnet-5-5", "claude-fable-5-2", "claude-fable-5-1"}


class AnthropicProvider:
    """The Claude API, through the official `anthropic` SDK. Resume text leaves this computer, so it is
    sent redacted (no email, phone or links) and without the resume header."""

    name = "anthropic"

    def __init__(self, model: str, effort: str, timeout: float, api_key: str | None = None):
        import anthropic  # imported here so the service runs without it when this provider isn't used

        self._anthropic = anthropic
        # No key passed: the SDK uses ANTHROPIC_API_KEY or an `ant auth login` profile.
        kwargs = {"timeout": timeout, "max_retries": 2}
        self._client = anthropic.Anthropic(api_key=api_key, **kwargs) if api_key else anthropic.Anthropic(**kwargs)
        self.model = model
        self.effort = effort
        self._status: tuple[float, ProviderStatus] | None = None

    def complete_json(self, *, system: str, user: str, schema: dict, max_output_tokens: int, steady: bool = False) -> str:
        # `steady` has nothing to set here: current Claude models don't take a temperature.
        a = self._anthropic
        output_config: dict = {"format": {"type": "json_schema", "schema": schema}}
        if self.effort:
            output_config["effort"] = self.effort
        params = {
            "model": self.model,
            # Thinking shares this limit, so leave room beyond the expected answer.
            "max_tokens": 16000,
            "system": system,
            "messages": [{"role": "user", "content": user}],
            "output_config": output_config,
        }
        try:
            if self.model in _FALLBACK_MODELS:
                # If a safety check declines the request, the API retries it on a fallback model.
                response = self._client.beta.messages.create(
                    **params, betas=["server-side-fallback-2026-07-01"], fallbacks="default"
                )
            else:
                response = self._client.messages.create(**params)
        except (a.AuthenticationError, a.PermissionDeniedError) as e:
            raise LLMError("unavailable", "The Claude API credentials are missing or not accepted.") from e
        except a.NotFoundError as e:
            raise LLMError("unavailable", f"The Claude model {self.model} wasn't found.") from e
        except a.RateLimitError as e:
            raise LLMError("unavailable", "The Claude API is busy. Try again in a minute.") from e
        except a.BadRequestError as e:
            logger.error("Claude API rejected the request: %s", e.message)
            raise LLMError("unavailable", "The Claude API rejected the request.") from e
        except a.APIStatusError as e:
            raise LLMError("unavailable", f"The Claude API answered {e.status_code}.") from e
        except a.APIConnectionError as e:  # includes timeouts
            raise LLMError("unavailable", "The Claude API couldn't be reached.") from e

        logger.info("claude %s stop=%s request_id=%s", response.model, response.stop_reason, response._request_id)
        if response.stop_reason == "refusal":
            raise LLMError("refused", "The AI model declined this request.")
        if response.stop_reason == "max_tokens":
            raise LLMError("malformed", "The answer was cut off.")
        return next((b.text for b in response.content if b.type == "text"), "")

    def status(self) -> ProviderStatus:
        # Checking costs nothing (no tokens) but takes a round trip, so remember the answer for a minute.
        if self._status and time.monotonic() - self._status[0] < 60:
            return self._status[1]
        a = self._anthropic
        try:
            self._client.with_options(timeout=5.0, max_retries=0).models.retrieve(self.model)
            result = ProviderStatus(self.name, self.model, True, "Ready")
        except (a.AuthenticationError, a.PermissionDeniedError):
            result = ProviderStatus(self.name, self.model, False, "Claude API credentials are missing or not accepted.")
        except a.NotFoundError:
            result = ProviderStatus(self.name, self.model, False, f"The Claude model {self.model} wasn't found.")
        except (a.APIStatusError, a.APIConnectionError):
            result = ProviderStatus(self.name, self.model, False, "The Claude API couldn't be reached.")
        self._status = (time.monotonic(), result)
        return result


def build_provider(settings: Settings) -> LLMProvider | None:
    if settings.llm_provider == "ollama":
        return OllamaProvider(
            settings.ollama_url, settings.ollama_model, settings.llm_timeout, settings.ollama_keep_alive, settings.ollama_num_ctx
        )
    if settings.llm_provider == "anthropic":
        key = settings.anthropic_api_key.get_secret_value() if settings.anthropic_api_key else None
        return AnthropicProvider(settings.anthropic_model, settings.anthropic_effort, settings.llm_timeout, key)
    return None


def _build_question_writer(settings: Settings) -> LLMProvider | None:
    key = settings.gemini_api_key.get_secret_value().strip() if settings.gemini_api_key else ""
    if not key:
        return None
    from app.llm.gemini import GeminiProvider  # it imports this module

    return GeminiProvider(key, settings.gemini_model, settings.gemini_thinking, min(settings.llm_timeout, 90.0),
                          backup=settings.gemini_backup_model.strip())


_remembered: dict[Callable, tuple[Settings, LLMProvider | None]] = {}


def _once(build: Callable[[Settings], LLMProvider | None]) -> LLMProvider | None:
    """What `build` makes of the current settings, made once. The settings object is kept and compared itself:
    its id() can belong to a new object after the old one is gone."""
    settings = get_settings()
    known = _remembered.get(build)
    if known is None or known[0] is not settings:
        known = _remembered[build] = (settings, build(settings))
    return known[1]


def get_provider() -> LLMProvider | None:
    """The configured provider, or None when language-model features are switched off.
    (A FastAPI dependency: tests override it with a fake.)"""
    return _once(build_provider)


def get_question_writer(provider: Annotated[LLMProvider | None, Depends(get_provider)]) -> LLMProvider | None:
    """Who writes test questions: Gemini when it has a key, otherwise the configured provider.

    Only for requests that hold no resume, no answer and nobody's name, because Gemini runs at Google."""
    return _once(_build_question_writer) or provider
