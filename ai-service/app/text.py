"""Text clean-up shared by the resume and job parsers."""

from __future__ import annotations

import re
import unicodedata

# Bullet glyphs PDFs and editors produce, plus "-", "*" and "o" used as bullets.
BULLET_RE = re.compile(r"^\s*(?:[\u2022\u2023\u2043\u2219\u25aa\u25ab\u25cf\u25e6\u25a0\u25a1\u2756\u27a2\u2794\u2713\u2714\uf0b7\uf0a7\uf076\u00b7*\-\u2013\u2014>]|o(?=\s))\s*")
_CID_RE = re.compile(r"\(cid:\d+\)")
# A glyph the PDF gives no text for, at the very start of a line, is almost always a bullet:
# Helvetica's "•" in many generated PDFs comes out as "(cid:127)", Symbol-font bullets as others.
_LEADING_CID_RE = re.compile(r"^\s*\(cid:\d+\)\s*(?=\S)")
_SPACES_RE = re.compile(r"[ \t\u00a0\u2000-\u200b\u202f\u205f\u3000]+")

_PUNCT_MAP = str.maketrans(
    {
        "\u2018": "'",
        "\u2019": "'",
        "\u201c": '"',
        "\u201d": '"',
        "\u2010": "-",
        "\u2011": "-",
        "\u2012": "-",
        "\u2212": "-",
        "\ufeff": None,
        "\u00ad": None,  # soft hyphen
    }
)


def normalize_line(line: str) -> str:
    """NFKC (splits ligatures like 'ﬁ'), plain quotes/hyphens, no PDF '(cid:n)' junk, single spaces.
    A '(cid:n)' that starts a line becomes a bullet, so the line still starts a new item."""
    line = unicodedata.normalize("NFKC", line).translate(_PUNCT_MAP)
    line = _LEADING_CID_RE.sub("\u2022 ", line, count=1)
    line = _CID_RE.sub(" ", line)
    return _SPACES_RE.sub(" ", line).strip()


def is_bullet(line: str) -> bool:
    return bool(BULLET_RE.match(line)) and len(BULLET_RE.sub("", line, count=1)) > 0


def strip_bullet(line: str) -> str:
    return BULLET_RE.sub("", line, count=1).strip()


def merge_wrapped(lines: list[tuple[str, int]]) -> list[tuple[str, int]]:
    """Join visual lines into items (bullets / sentences). Each line is (text, page).

    A bullet glyph always starts a new item. A line without one continues the previous item when
    that item does not end a sentence and this line starts in lower case, or when the previous
    line was long enough to have been wrapped by the PDF.
    """
    items: list[list] = []
    prev_len = 0
    for raw, page in lines:
        text = raw.strip()
        if not text:
            prev_len = 0
            continue
        bullet = is_bullet(text)
        body = strip_bullet(text) if bullet else text
        if items and not bullet:
            last = items[-1][0]
            open_sentence = not last.rstrip().endswith((".", "!", "?", ":"))
            # Join words split by a hyphen at the end of a line: "develop-" + "ment".
            if last.endswith("-") and body[:1].islower():
                items[-1][0] = last[:-1] + body
                prev_len = len(text)
                continue
            if open_sentence and (body[:1].islower() or body[:1] in "(&" or prev_len >= 70):
                items[-1][0] = f"{last} {body}"
                prev_len = len(text)
                continue
        items.append([body, page])
        prev_len = len(text)
    return [(t, p) for t, p in items]


def snippet(text: str, start: int, end: int, width: int = 220) -> str:
    """The item text around [start, end), at most `width` characters, with ellipses when cut."""
    if len(text) <= width:
        return text
    half = (width - (end - start)) // 2
    lo = max(0, start - half)
    hi = min(len(text), lo + width)
    lo = max(0, hi - width)
    # Prefer cutting at spaces.
    if lo > 0:
        space = text.find(" ", lo)
        lo = space + 1 if 0 <= space < start else lo
    if hi < len(text):
        space = text.rfind(" ", end, hi)
        hi = space if space > end else hi
    return ("…" if lo > 0 else "") + text[lo:hi].strip() + ("…" if hi < len(text) else "")


def looks_like_list(text: str) -> bool:
    """'Python, SQL, Docker' rather than a sentence: mostly short comma/pipe-separated parts."""
    parts = [p.strip() for p in re.split(r"[,|/;•]", text) if p.strip()]
    if len(parts) < 3:
        return False
    return sum(len(p.split()) <= 3 for p in parts) / len(parts) >= 0.75
