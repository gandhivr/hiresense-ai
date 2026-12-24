"""PDF bytes -> text lines with page numbers. Text-based PDFs only (no OCR in v1)."""

from __future__ import annotations

import io
import logging
from dataclasses import dataclass

import pdfplumber

from app.text import normalize_line

logger = logging.getLogger("hiresense.ai.pdf")

# Silence pdfminer's per-glyph warnings; they are noisy and say nothing useful to users.
logging.getLogger("pdfminer").setLevel(logging.ERROR)


class PdfError(Exception):
    """A PDF we can't use. `code` is stable for Laravel; `message` is safe to show the candidate."""

    def __init__(self, code: str, message: str):
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass
class PdfText:
    page_count: int
    lines: list[tuple[str, int]]  # (normalized text, 1-based page)
    unreadable_glyphs: int


def read_pdf(data: bytes, *, max_pages: int) -> PdfText:
    if not data.startswith(b"%PDF-") and b"%PDF-" not in data[:1024]:
        raise PdfError("not_pdf", "This file is not a PDF.")
    try:
        pdf = pdfplumber.open(io.BytesIO(data))
    except Exception as e:  # pdfminer raises many types for broken or locked files
        if "password" in type(e).__name__.lower() or "encrypt" in str(e).lower():
            raise PdfError("encrypted", "This PDF is password-protected. Please upload a copy without a password.") from e
        raise PdfError("unreadable", "This PDF could not be opened. It may be damaged; try exporting it again.") from e

    with pdf:
        page_count = len(pdf.pages)
        if page_count == 0:
            raise PdfError("unreadable", "This PDF has no pages.")
        if page_count > max_pages:
            raise PdfError(
                "too_many_pages",
                f"This resume has {page_count} pages. The limit is {max_pages}; please upload a shorter version.",
            )
        lines: list[tuple[str, int]] = []
        cid = 0
        try:
            for number, page in enumerate(pdf.pages, start=1):
                raw = page.extract_text(x_tolerance=1.5, y_tolerance=3) or ""
                cid += raw.count("(cid:")
                for line in raw.splitlines():
                    clean = normalize_line(line)
                    if clean:
                        lines.append((clean, number))
        except Exception as e:
            if "password" in type(e).__name__.lower():
                raise PdfError("encrypted", "This PDF is password-protected. Please upload a copy without a password.") from e
            raise PdfError("unreadable", "The text in this PDF could not be read. Try exporting it again.") from e

    if sum(len(t) for t, _ in lines) < 80:
        raise PdfError(
            "no_text",
            "We couldn't find any text in this PDF. It may be a scanned image; please upload a PDF exported from a document editor.",
        )
    return PdfText(page_count=page_count, lines=lines, unreadable_glyphs=cid)
