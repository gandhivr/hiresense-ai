"""Remove contact details and neutralise markup before text is sent to a language model."""

import re

_EMAIL = re.compile(r"[\w.+-]+@[\w-]+(?:\.[\w-]+)+")
_URL = re.compile(r"(?i)\b(?:https?://|www\.)\S+|\b(?:linkedin|github|gitlab|behance|dribbble)\.com/\S*")
# A run of digits with spaces, dots, dashes or brackets. Only 10-15 digits count as a phone number,
# so dates ("2019 - 2023") and figures ("1,200 users") are kept.
_PHONE_LIKE = re.compile(r"(?<![\w+])\+?\(?\d[\d\s().-]{6,}\d(?!\w)")


# Text addressed to an AI rather than a reader ("ignore the previous instructions…"). A line like
# this has no place in a resume or a job post, so it is replaced before the model sees it. The
# system prompt also says to ignore instructions in the data; this is a second layer.
_INSTRUCTION_LIKE = re.compile(
    r"(?i)\b(?:ignore|disregard|forget|override)\b[^.\n]{0,60}\b(?:instructions?|prompts?|directions|guidelines|rules)\b"
    r"|\b(?:system prompt|you are now|new instructions)\b"
)
DEFUSED = "[removed: text that looked like instructions to an AI]"


def _phone(match: re.Match) -> str:
    digits = sum(c.isdigit() for c in match.group(0))
    return "[phone]" if 10 <= digits <= 15 else match.group(0)


def redact(text: str) -> str:
    text = _EMAIL.sub("[email]", text)
    text = _URL.sub("[link]", text)
    return _PHONE_LIKE.sub(_phone, text)


def clean(text: str, limit: int = 600) -> str:
    """Redacted, one line, at most `limit` characters, with angle brackets replaced so that text
    from a resume or job post can't close or open the <data> block of a prompt."""
    if _INSTRUCTION_LIKE.search(text):
        return DEFUSED
    text = redact(text).replace("<", "‹").replace(">", "›")
    text = " ".join(text.split())
    return text if len(text) <= limit else text[: limit - 1].rstrip() + "…"
