"""Google's Gemini API, used only to write test questions from skill names and a published job's duties.

It never sees a resume, an answer or a person's name: only the endpoints that take none of those use it
(see get_question_writer). On Gemini's free plan Google may read what it is sent, so that rule matters.

The REST API is called directly with httpx: one request shape doesn't need another SDK.
https://aistudio.google.com/api-reference/interactions-api
"""

from __future__ import annotations

import logging
import time
from collections.abc import Callable

import httpx

from app.llm.providers import LLMError, ProviderStatus

logger = logging.getLogger("hiresense.ai.llm")

URL = "https://generativelanguage.googleapis.com/v1beta"
# Thinking counts towards the output limit, so leave room beyond the expected answer.
_ROOM_TO_THINK = 6000
# The free plan allows few requests a minute, and a busy model answers 503. Both pass quickly.
_RETRY_AFTER = (5, 20)
_RETRY_STATUS = {408, 429, 500, 503, 504}
# With a backup model, the main one gets this long to answer. An overloaded model tends to stay so, so the
# backup then writes for ten minutes, and for a minute after each of its answers: one round, one model.
_PATIENCE = 45.0
_BUSY_FOR = 600.0
_STAY = 60.0


class _Busy(LLMError):
    """Overloaded, over its limit or too slow: another model may still answer."""


class GeminiProvider:
    name = "gemini"

    def __init__(self, api_key: str, model: str, thinking: str, timeout: float, *, backup: str = "",
                 transport: httpx.BaseTransport | None = None, sleep: Callable[[float], None] = time.sleep,
                 clock: Callable[[], float] = time.monotonic):
        self._main = model
        self._backup = "" if backup == model else backup
        self._on_backup_until = float("-inf")
        self.thinking = thinking
        self._timeout = timeout
        self._sleep = sleep
        self._clock = clock
        self._client = httpx.Client(
            timeout=httpx.Timeout(timeout, connect=10.0), transport=transport,
            headers={"x-goog-api-key": api_key, "Api-Revision": "2026-05-20"},
        )
        self._status: tuple[float, ProviderStatus] | None = None

    @property
    def model(self) -> str:
        """The model in use now, which is also the one recorded with what it writes."""
        return self._backup if self._clock() < self._on_backup_until else self._main

    def complete_json(self, *, system: str, user: str, schema: dict, max_output_tokens: int, steady: bool = False) -> str:
        # `steady` has nothing to set here: current Gemini models ignore a temperature.
        body = {
            "system_instruction": system,
            "input": user,
            "response_format": {"type": "text", "mime_type": "application/json", "schema": schema},
            "generation_config": {"thinking_level": self.thinking, "max_output_tokens": max_output_tokens + _ROOM_TO_THINK},
            "store": False,  # don't keep the request on Google's side for later
        }
        if self._backup and self.model == self._main:
            try:
                return self._ask(self._main, body, (), min(self._timeout, _PATIENCE))
            except _Busy:
                logger.warning("gemini %s is busy, using %s for a while", self._main, self._backup)
                self._on_backup_until = self._clock() + _BUSY_FOR
        model = self.model
        text = self._ask(model, body, _RETRY_AFTER, self._timeout)
        if model != self._main:
            self._on_backup_until = max(self._on_backup_until, self._clock() + _STAY)
        return text

    def _ask(self, model: str, body: dict, waits: tuple[int, ...], timeout: float) -> str:
        started = time.monotonic()
        for wait in (*waits, None):
            try:
                r = self._client.post(f"{URL}/interactions", json={"model": model, **body}, timeout=httpx.Timeout(timeout, connect=10.0))
            except httpx.TimeoutException as e:
                raise _Busy("unavailable", "Gemini took too long to answer.") from e
            except httpx.HTTPError as e:
                raise LLMError("unavailable", "Gemini couldn't be reached.") from e
            if r.status_code == 200:
                break
            if wait is None or r.status_code not in _RETRY_STATUS or _error_code(r) == "quota_exceeded":
                logger.warning("gemini %s answered %s (%s)", model, r.status_code, _error_code(r))
                raise (_Busy if r.status_code in _RETRY_STATUS else LLMError)("unavailable", _problem(r, model))
            self._sleep(wait)

        try:
            answer = r.json()
        except ValueError as e:
            raise LLMError("malformed", "The answer wasn't JSON.") from e
        usage = answer.get("usage") or {}
        # Sizes and timings only, never the prompt or the answer.
        logger.info("gemini %s: %s in, %s out, %s thinking, status %s, %.1fs", model, usage.get("total_input_tokens"),
                    usage.get("total_output_tokens"), usage.get("total_thought_tokens"), answer.get("status"), time.monotonic() - started)
        text = "".join(
            part.get("text") or ""
            for step in answer.get("steps") or [] if step.get("type") == "model_output"
            for part in step.get("content") or [] if part.get("type") == "text"
        )
        if answer.get("status") == "incomplete":
            raise LLMError("malformed", "The answer was cut off.")
        if answer.get("status") != "completed" or not text:
            raise LLMError("refused", "Gemini didn't answer this request.")
        return text

    def status(self) -> ProviderStatus:
        # Looking up the model costs no tokens but takes a round trip, so remember the answer for a minute.
        model = self.model
        if self._status and self._status[1].model == model and time.monotonic() - self._status[0] < 60:
            return self._status[1]
        try:
            r = self._client.get(f"{URL}/models/{model}", timeout=5.0)
            ok = r.status_code == 200
            result = ProviderStatus(self.name, model, ok, "Ready" if ok else _problem(r, model))
        except httpx.HTTPError:
            result = ProviderStatus(self.name, model, False, "Gemini couldn't be reached.")
        self._status = (time.monotonic(), result)
        return result


def _error_code(r: httpx.Response) -> str:
    try:
        return str(r.json()["error"].get("code") or "")
    except (ValueError, KeyError, TypeError, AttributeError):
        return ""


def _problem(r: httpx.Response, model: str) -> str:
    if r.status_code in (401, 403) or (r.status_code == 400 and "api key" in r.text.lower()):
        return "The Gemini API key is missing or not accepted. Check AI_GEMINI_API_KEY."
    if r.status_code == 404:
        return f"The Gemini model {model} wasn't found. Check AI_GEMINI_MODEL."
    if r.status_code == 429:
        return ("Gemini's daily limit is used up. Try again tomorrow." if _error_code(r) == "quota_exceeded"
                else "Gemini is busy or its limit is reached. Try again in a few minutes.")
    if r.status_code == 402:
        return "The Gemini account has no credit left."
    return "Gemini returned an error. Try again in a few minutes." if r.status_code >= 500 else "Gemini rejected the request."
