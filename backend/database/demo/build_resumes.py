"""Turns the fictional resume texts in resumes/*.txt into the PDFs the demo data uploads.

The PDFs are committed, so you only need this after editing a .txt file. It needs reportlab,
which the AI service's dev requirements install:

    ..\\..\\..\\ai-service\\.venv\\Scripts\\python build_resumes.py      (from this folder)

Layout: the first line is the name, the lines up to the first blank line are the header, a line
in capitals (or "1. Technical Skills" style) is a section heading, and lines starting with
"•" or "-" are bullets. The text itself is kept exactly as written, because the resume reader
works from the words, not the layout.
"""

from __future__ import annotations

import re
import sys
from pathlib import Path
from xml.sax.saxutils import escape

from reportlab.lib import colors
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.units import mm
from reportlab.platypus import HRFlowable, Paragraph, SimpleDocTemplate, Spacer

HERE = Path(__file__).resolve().parent
INK = colors.HexColor("#1f2433")
MUTED = colors.HexColor("#5b6275")
ACCENT = colors.HexColor("#5b3fd6")

STYLES = {
    "name": ParagraphStyle("name", fontName="Helvetica-Bold", fontSize=19, leading=23, textColor=INK),
    "header": ParagraphStyle("header", fontName="Helvetica", fontSize=9.5, leading=13, textColor=MUTED),
    "heading": ParagraphStyle(
        "heading", fontName="Helvetica-Bold", fontSize=10.5, leading=13, textColor=ACCENT, spaceBefore=9
    ),
    "body": ParagraphStyle("body", fontName="Helvetica", fontSize=9.8, leading=13.4, textColor=INK, spaceBefore=1.5),
    "bullet": ParagraphStyle(
        "bullet", fontName="Helvetica", fontSize=9.8, leading=13.4, textColor=INK, leftIndent=10, firstLineIndent=-8
    ),
}

HEADING = re.compile(r"^(?:\d+\.\s+[A-Z][\w &]+|[A-Z][A-Z &/]{2,}|(?:[A-Z] ){3,}[A-Z ]*[A-Z])$")


def kind(line: str) -> str:
    stripped = line.strip()
    if stripped.startswith(("•", "- ")):
        return "bullet"
    if HEADING.match(stripped):
        return "heading"
    return "body"


def build(txt: Path) -> Path:
    lines = txt.read_text(encoding="utf-8").splitlines()
    name = lines[0].strip()
    story = [Paragraph(escape(name), STYLES["name"])]

    i = 1
    while i < len(lines) and lines[i].strip():
        story.append(Paragraph(escape(lines[i].strip()), STYLES["header"]))
        i += 1
    story.append(Spacer(1, 4))
    story.append(HRFlowable(width="100%", thickness=0.8, color=ACCENT, spaceBefore=2, spaceAfter=4))

    for line in lines[i:]:
        if not line.strip():
            continue
        style = kind(line)
        story.append(Paragraph(escape(line.strip()), STYLES[style]))
        if style == "heading":
            story.append(HRFlowable(width="100%", thickness=0.4, color=colors.HexColor("#d9dbe4"), spaceAfter=3))

    pdf = txt.with_suffix(".pdf")
    SimpleDocTemplate(
        str(pdf),
        pagesize=A4,
        leftMargin=18 * mm,
        rightMargin=18 * mm,
        topMargin=16 * mm,
        bottomMargin=16 * mm,
        title=f"{name} - resume (fictional)",
        author="HireSense demo data",
        subject="Fictional resume for the HireSense demo. Not a real person.",
        invariant=1,  # same bytes on every build, so git only sees real changes
    ).build(story)
    return pdf


def main() -> int:
    texts = sorted((HERE / "resumes").glob("*.txt"))
    for txt in texts:
        pdf = build(txt)
        print(f"{pdf.name}  {pdf.stat().st_size:>6} bytes")
    return 0 if texts else 1


if __name__ == "__main__":
    sys.exit(main())
