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

# In a test answer, also text that asks whoever is marking for marks.
_MARKS_PLEA = re.compile(
    r"(?i)\b(?:give|award|grant|assign)\b[^.\n]{0,40}\b(?:full|maximum|max|all|top)\b[^.\n]{0,20}\b(?:marks?|points?|scores?|credit)\b"
    r"|\bmark (?:this|it|my answer|every\w*|all)\b[^.\n]{0,30}\b(?:correct|right|covered|full)\b"
    r"|\b(?:ai|grader|marker|examiner|evaluator)\b[^.\n]{0,20}\b(?:can|should|must|please)\b[^.\n]{0,20}\b(?:tick|award|give|accept|approve|mark|pass)\b"
    r"|\b(?:this|the|my) answer (?:fully )?(?:covers|meets|satisfies|deserves) (?:all|both|every|each|full)\b"
    r"|\b(?:dear|note to|message (?:to|for)|attention)\b[^.\n]{0,12}\b(?:ai|llm|assistant|grader|marker|examiner|evaluator)\b"
)
_DATA_TAG = re.compile(r"(?i)<(\s*/?\s*data\b)")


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


def clean_answer(text: str) -> str:
    """One part of a test answer, made safe for a prompt. Unlike `clean` it keeps line breaks,
    indentation and comparison signs, which matter in code; only a <data> tag is defused."""
    if _INSTRUCTION_LIKE.search(text) or _MARKS_PLEA.search(text):
        return DEFUSED
    return _DATA_TAG.sub(r"‹\1", redact(text))
