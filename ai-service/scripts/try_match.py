"""Try the running AI service with your own files and read the result as a report.

    cd ai-service
    .venv\\Scripts\\python scripts\\try_match.py RESUME JOB

RESUME  a resume .pdf, or a .txt (it is turned into a PDF first, e.g. eval\\resumes\\r1_backend_python.txt)
JOB     a .txt file with a job description (e.g. eval\\jobs\\j1_backend_python.txt)

The service must be running (uvicorn app.main:app --port 8001). The token is read from
AI_INTERNAL_TOKEN in the environment or ai-service/.env and is never printed. Nothing leaves
this computer: the only network call is to the local service.
"""

from __future__ import annotations

import argparse
import os
import sys
import textwrap
from pathlib import Path

import httpx

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT))
sys.stdout.reconfigure(errors="replace")  # some consoles can't print every character in a resume

MARK = {"matched": "[ok]  ", "weak": "[weak]", "missing": "[gap] ", "unclear": "[?]   "}


def read_token() -> str:
    token = os.environ.get("AI_INTERNAL_TOKEN")
    env = ROOT / ".env"
    if not token and env.exists():
        for line in env.read_text(encoding="utf-8").splitlines():
            if line.startswith("AI_INTERNAL_TOKEN="):
                token = line.split("=", 1)[1].strip().strip('"')
    if not token:
        sys.exit("No token: set AI_INTERNAL_TOKEN or create ai-service/.env (see .env.example).")
    return token


def resume_bytes(path: Path) -> bytes:
    if path.suffix.lower() == ".pdf":
        return path.read_bytes()
    from eval.run_eval import render_pdf  # reportlab, from requirements-dev.txt

    return render_pdf(path.read_text(encoding="utf-8"))


def wrap(text: str, indent: int = 14) -> str:
    return textwrap.fill(text, width=100, initial_indent=" " * indent, subsequent_indent=" " * indent)


def main() -> None:
    parser = argparse.ArgumentParser(description="Match a resume against a job description using the running AI service.")
    parser.add_argument("resume", type=Path)
    parser.add_argument("job", type=Path)
    parser.add_argument("--url", default="http://127.0.0.1:8001")
    args = parser.parse_args()

    headers = {"X-Internal-Token": read_token(), "X-Correlation-ID": "try-match"}
    try:
        httpx.get(f"{args.url}/health", timeout=3)
    except httpx.HTTPError:
        sys.exit(f"The AI service isn't answering at {args.url}. Start it with: "
                 ".venv\\Scripts\\python -m uvicorn app.main:app --host 127.0.0.1 --port 8001")

    with httpx.Client(base_url=args.url, headers=headers, timeout=30) as client:
        r = client.post("/internal/v1/parse-resume",
                        files={"file": (args.resume.with_suffix(".pdf").name, resume_bytes(args.resume), "application/pdf")})
        if r.status_code != 200:
            sys.exit(f"Resume refused ({r.status_code}): {r.json().get('detail')}")
        resume = r.json()

        r = client.post("/internal/v1/parse-job", json={"description": args.job.read_text(encoding="utf-8")})
        if r.status_code != 200:
            sys.exit(f"Job description refused ({r.status_code}): {r.json().get('detail')}")
        job = r.json()

        r = client.post("/internal/v1/match", json={
            "resume": {
                "skills": resume["skills"],
                "sections": [{"type": s["type"], "text": s["text"], "page": s["page"]} for s in resume["sections"]],
                "education": resume["education"],
            },
            "job": {
                "required_skills": [s["name"] for s in job["required_skills"]],
                "preferred_skills": [s["name"] for s in job["preferred_skills"]],
                "alternatives": job["alternatives"],
                "responsibilities": job["responsibilities"],
                "education_requirement": job["education_requirement"],
            },
        })
        r.raise_for_status()
        result = r.json()

    print(f"\nRESUME  {args.resume.name}  ({resume['page_count']} page(s))")
    print("  Sections:", ", ".join(f"{s['type']}" + (f" ({s['heading']})" if s["heading"] else "") for s in resume["sections"]))
    strong = [s["name"] for s in resume["skills"] if s["strength"] == "strong"]
    weak = [s["name"] for s in resume["skills"] if s["strength"] == "weak"]
    print(wrap(f"Shown in work/projects ({len(strong)}): " + ", ".join(strong), 2))
    print(wrap(f"Only listed ({len(weak)}): " + ", ".join(weak), 2))
    print(f"  Education: {resume['education']['highest_level'] or 'not found'}")
    if resume["warnings"]:
        print("  Warnings:", ", ".join(resume["warnings"]))

    print(f"\nJOB  {job['title'] or args.job.name}")
    print(wrap("Required: " + ", ".join(s["name"] for s in job["required_skills"]), 2))
    print(wrap("Preferred: " + ", ".join(s["name"] for s in job["preferred_skills"]), 2))
    if job["alternatives"]:
        print(wrap("Either/or: " + "; ".join(" or ".join(g) for g in job["alternatives"]), 2))
    print(f"  Years of experience: {job['experience_min_years'] if job['experience_min_years'] is not None else 'not stated'}")

    print(f"\nESTIMATED MATCH  {result['score'] if result['score'] is not None else '-'} / 100   (scoring {result['score_version']})")
    for b in result["breakdown"]:
        pts = f"{b['points']:4.1f} / {b['max_points']:4.1f}" if b["included"] else "  not used  "
        print(f"  {b['label']:20} {pts}   {b['detail']}")

    for kind in ("required", "preferred"):
        rows = [f for f in result["findings"] if f["requirement"] == kind]
        if not rows:
            continue
        print(f"\n{kind.upper()} SKILLS")
        for f in rows:
            print(f"  {MARK[f['status']]} {f['skill']:24} {f['note']}")
            if f["evidence"]:
                print(wrap(f"\"{f['evidence'][0]['text']}\"  ({f['evidence'][0]['section']}, page {f['evidence'][0]['page']})"))

    if result["relevance_pairs"]:
        print("\nCLOSEST EXPERIENCE TO THE JOB'S RESPONSIBILITIES")
        for p in result["relevance_pairs"]:
            print(f"  {p['similarity']:.2f}  {p['responsibility']}")
            print(wrap(f"<-> {p['resume_line']}", 8))
    print()
    for note in result["notes"]:
        print(f"Note: {note}")


if __name__ == "__main__":
    main()
