"""Evaluate skill extraction and matching on the hand-labelled fictional sample set.

    .venv\\Scripts\\python.exe eval\\run_eval.py            # summary
    .venv\\Scripts\\python.exe eval\\run_eval.py --details  # plus every miss and false hit

Each resume .txt is rendered to a real PDF first, so the whole pipeline is measured:
PDF text extraction -> sections -> skills. Labels and the labelling policy are in labels.json.
"""

from __future__ import annotations

import io
import json
import sys
from dataclasses import dataclass, field
from pathlib import Path

ROOT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT.parent))

from reportlab.lib.pagesizes import A4  # noqa: E402
from reportlab.lib.utils import simpleSplit  # noqa: E402
from reportlab.pdfgen import canvas  # noqa: E402

from app.matching.relevance import relevance  # noqa: E402
from app.matching.scoring import VERSIONS, match  # noqa: E402
from app.parsing.job import ParsedJob, parse_job_text  # noqa: E402
from app.parsing.pdf import read_pdf  # noqa: E402
from app.parsing.resume import ParsedResume, parse_resume_lines  # noqa: E402
from app.schemas import MatchRequest  # noqa: E402
from app.skills import Taxonomy, get_taxonomy  # noqa: E402

FONT, SIZE, LEADING, MARGIN = "Helvetica", 10, 14, 50


def render_pdf(text: str) -> bytes:
    """Lay the text out on A4 pages, wrapping long lines the way an editor would."""
    buf = io.BytesIO()
    c = canvas.Canvas(buf, pagesize=A4)
    width, height = A4
    y = height - MARGIN
    c.setFont(FONT, SIZE)
    for raw in text.splitlines():
        for line in simpleSplit(raw, FONT, SIZE, width - 2 * MARGIN) or [""]:
            if y < MARGIN:
                c.showPage()
                c.setFont(FONT, SIZE)
                y = height - MARGIN
            c.drawString(MARGIN, y, line)
            y -= LEADING
    c.save()
    return buf.getvalue()


@dataclass
class Counts:
    tp: int = 0
    fp: int = 0
    fn: int = 0

    def add(self, predicted: set[str], expected: set[str]) -> None:
        self.tp += len(predicted & expected)
        self.fp += len(predicted - expected)
        self.fn += len(expected - predicted)

    @property
    def precision(self) -> float:
        return self.tp / (self.tp + self.fp) if self.tp + self.fp else 1.0

    @property
    def recall(self) -> float:
        return self.tp / (self.tp + self.fn) if self.tp + self.fn else 1.0

    @property
    def f1(self) -> float:
        p, r = self.precision, self.recall
        return 2 * p * r / (p + r) if p + r else 0.0


@dataclass
class Report:
    resume_skills: Counts = field(default_factory=Counts)
    strength_right: int = 0
    strength_total: int = 0
    resume_education_right: int = 0
    job_required: Counts = field(default_factory=Counts)
    job_preferred: Counts = field(default_factory=Counts)
    job_any: Counts = field(default_factory=Counts)
    job_alternatives: Counts = field(default_factory=Counts)
    job_years_right: int = 0
    job_education_right: int = 0
    best_fit_right: int = 0
    details: list[str] = field(default_factory=list)
    scores: dict[str, dict[str, int | None]] = field(default_factory=dict)
    relevance_raw: dict[str, dict[str, float | None]] = field(default_factory=dict)
    n_resumes: int = 0
    n_jobs: int = 0

    def as_dict(self) -> dict:
        return {
            "resume_skill_precision": round(self.resume_skills.precision, 3),
            "resume_skill_recall": round(self.resume_skills.recall, 3),
            "resume_skill_f1": round(self.resume_skills.f1, 3),
            "resume_strength_accuracy": round(self.strength_right / max(1, self.strength_total), 3),
            "resume_education_accuracy": round(self.resume_education_right / max(1, self.n_resumes), 3),
            "job_required_precision": round(self.job_required.precision, 3),
            "job_required_recall": round(self.job_required.recall, 3),
            "job_preferred_precision": round(self.job_preferred.precision, 3),
            "job_preferred_recall": round(self.job_preferred.recall, 3),
            "job_any_precision": round(self.job_any.precision, 3),
            "job_any_recall": round(self.job_any.recall, 3),
            "job_either_or_precision": round(self.job_alternatives.precision, 3),
            "job_either_or_recall": round(self.job_alternatives.recall, 3),
            "job_years_accuracy": round(self.job_years_right / max(1, self.n_jobs), 3),
            "job_education_accuracy": round(self.job_education_right / max(1, self.n_jobs), 3),
            "best_fit_ranked_first": f"{self.best_fit_right}/{self.n_jobs}",
        }


def _check_labels(labels: dict, taxonomy: Taxonomy) -> None:
    names: set[str] = set()
    for r in labels["resumes"].values():
        names |= set(r["strong"]) | set(r["weak"])
        overlap = set(r["strong"]) & set(r["weak"])
        assert not overlap, f"labelled both strong and weak: {overlap}"
    for j in labels["jobs"].values():
        names |= set(j["required"]) | set(j["preferred"]) | set(j.get("certifications", []))
        for group in j.get("alternatives", []):
            names |= set(group)
            assert set(group) <= set(j["required"]) or set(group) <= set(j["preferred"]), f"mixed group {group}"
    unknown = sorted(n for n in names if n.lower() not in taxonomy.skills or taxonomy.skills[n.lower()].name != n)
    assert not unknown, f"labels use names that aren't canonical taxonomy skills: {unknown}"


def _match_request(resume: ParsedResume, job: ParsedJob, description: str) -> MatchRequest:
    """The same payload Laravel will send: parsed resume + parsed job."""
    return MatchRequest.model_validate(
        {
            "resume": {
                "skills": [
                    {"name": s.name, "strength": s.strength, "mentions": s.mentions,
                     "evidence": [{"text": e.text, "section": e.section, "page": e.page} for e in s.evidence]}
                    for s in resume.skills
                ],
                "sections": [
                    {"type": s.type, "text": "\n".join(i.text for i in s.items), "page": s.page} for s in resume.sections
                ],
                "education": {"highest_level": resume.education_level, "certifications": resume.certifications},
            },
            "job": {
                "required_skills": [s.name for s in job.required],
                "preferred_skills": [s.name for s in job.preferred],
                "alternatives": job.alternatives,
                "responsibilities": job.responsibilities,
                "education_requirement": (
                    {"level": job.education.level, "equivalent_experience_ok": job.education.equivalent_experience_ok,
                     "certifications": job.education.certifications,
                     "certifications_any_of": job.education.certifications_any_of, "text": job.education.text}
                    if job.education else None
                ),
                "description": description,
            },
        }
    )


def evaluate(version: str = "v1") -> Report:
    taxonomy = get_taxonomy()
    labels = json.loads((ROOT / "labels.json").read_text(encoding="utf-8"))
    _check_labels(labels, taxonomy)
    rep = Report()

    parsed_resumes: dict[str, ParsedResume] = {}
    for rid, lab in labels["resumes"].items():
        text = (ROOT / "resumes" / f"{rid}.txt").read_text(encoding="utf-8")
        pdf = read_pdf(render_pdf(text), max_pages=5)
        parsed = parse_resume_lines(pdf.lines, taxonomy)
        parsed_resumes[rid] = parsed
        rep.n_resumes += 1

        predicted = {s.name: s.strength for s in parsed.skills}
        expected = {n: "strong" for n in lab["strong"]} | {n: "weak" for n in lab["weak"]}
        rep.resume_skills.add(set(predicted), set(expected))
        for name in set(predicted) & set(expected):
            rep.strength_total += 1
            if predicted[name] == expected[name]:
                rep.strength_right += 1
            else:
                rep.details.append(f"{rid}: {name} is {predicted[name]}, labelled {expected[name]}")
        for name in sorted(set(predicted) - set(expected)):
            rep.details.append(f"{rid}: false hit {name}  <- {parsed.skills[[s.name for s in parsed.skills].index(name)].evidence[0].text[:90]!r}")
        for name in sorted(set(expected) - set(predicted)):
            rep.details.append(f"{rid}: missed {name}")
        if parsed.education_level == lab["education"]:
            rep.resume_education_right += 1
        else:
            rep.details.append(f"{rid}: education {parsed.education_level}, labelled {lab['education']}")

    for jid, lab in labels["jobs"].items():
        description = (ROOT / "jobs" / f"{jid}.txt").read_text(encoding="utf-8")
        job = parse_job_text(description, taxonomy)
        rep.n_jobs += 1

        req, pref = {s.name for s in job.required}, {s.name for s in job.preferred}
        rep.job_required.add(req, set(lab["required"]))
        rep.job_preferred.add(pref, set(lab["preferred"]))
        rep.job_any.add(req | pref, set(lab["required"]) | set(lab["preferred"]))
        for kind, got, want in (("required", req, set(lab["required"])), ("preferred", pref, set(lab["preferred"]))):
            for name in sorted(got - want):
                rep.details.append(f"{jid}: {name} parsed as {kind}, not labelled {kind}")
            for name in sorted(want - got):
                rep.details.append(f"{jid}: {name} labelled {kind}, not parsed as {kind}")
        got_groups = {frozenset(g) for g in job.alternatives}
        want_groups = {frozenset(g) for g in lab.get("alternatives", [])}
        rep.job_alternatives.add(got_groups, want_groups)
        for g in sorted(got_groups - want_groups, key=sorted):
            rep.details.append(f"{jid}: either/or group {sorted(g)} not labelled")
        for g in sorted(want_groups - got_groups, key=sorted):
            rep.details.append(f"{jid}: labelled either/or group {sorted(g)} not found")
        if job.experience_min_years == lab["years"]:
            rep.job_years_right += 1
        else:
            rep.details.append(f"{jid}: years {job.experience_min_years}, labelled {lab['years']}")
        level = job.education.level if job.education else None
        certs = sorted(job.education.certifications) if job.education else []
        if level == lab["education"] and certs == sorted(lab.get("certifications", [])):
            rep.job_education_right += 1
        else:
            rep.details.append(f"{jid}: education {level} {certs}, labelled {lab['education']} {lab.get('certifications', [])}")

        rep.scores[jid] = {}
        rep.relevance_raw[jid] = {}
        for rid, resume in parsed_resumes.items():
            result = match(_match_request(resume, job, description), taxonomy, version)
            rep.scores[jid][rid] = result.score
            lines = [(i.text, s.type) for s in resume.sections if s.type in ("experience", "projects") for i in s.items]
            if not lines:  # resume without headings: everything sits in the header section
                lines = [(i.text, s.type) for s in resume.sections for i in s.items]
            rel = relevance(job.responsibilities, lines, taxonomy)
            rep.relevance_raw[jid][rid] = round(rel.value, 3) if rel else None
        ranked = sorted(rep.scores[jid].items(), key=lambda kv: -(kv[1] or 0))
        if ranked[0][0] == lab["best_fit"] and (len(ranked) < 2 or (ranked[0][1] or 0) > (ranked[1][1] or 0)):
            rep.best_fit_right += 1
        else:
            rep.details.append(f"{jid}: best fit {lab['best_fit']} not ranked first: {ranked[:3]}")
    return rep


def main() -> None:
    details = "--details" in sys.argv
    rep = evaluate()
    m = rep.as_dict()
    cfg = VERSIONS["v1"]
    print(f"HireSense eval - {rep.n_resumes} resumes, {rep.n_jobs} jobs, taxonomy {get_taxonomy().version}\n")
    rs = rep.resume_skills
    print("Resume skill extraction (PDF -> skills)")
    print(f"  precision {m['resume_skill_precision']:.3f}   recall {m['resume_skill_recall']:.3f}   F1 {m['resume_skill_f1']:.3f}"
          f"   (tp {rs.tp}, fp {rs.fp}, fn {rs.fn})")
    print(f"  strong/weak right {m['resume_strength_accuracy']:.3f}   education level right {m['resume_education_accuracy']:.3f}\n")
    print("Job description parsing")
    print(f"  required   precision {m['job_required_precision']:.3f}   recall {m['job_required_recall']:.3f}")
    print(f"  preferred  precision {m['job_preferred_precision']:.3f}   recall {m['job_preferred_recall']:.3f}")
    print(f"  any kind   precision {m['job_any_precision']:.3f}   recall {m['job_any_recall']:.3f}")
    print(f"  either/or  precision {m['job_either_or_precision']:.3f}   recall {m['job_either_or_recall']:.3f}")
    print(f"  years right {m['job_years_accuracy']:.3f}   education right {m['job_education_accuracy']:.3f}\n")

    rids = list(next(iter(rep.scores.values())).keys())
    print(f"Estimated match (scoring v1)   best fit ranked first: {m['best_fit_ranked_first']}")
    print("  " + " " * 20 + "".join(f"{r.split('_')[0]:>6}" for r in rids))
    for jid, row in rep.scores.items():
        print(f"  {jid:20}" + "".join(f"{'-' if v is None else v:>6}" for v in row.values()))
    print(f"\nRelevance before rescaling (full credit at {cfg.relevance_full_at})")
    for jid, row in rep.relevance_raw.items():
        print(f"  {jid:20}" + "".join(f"{'-' if v is None else f'{v:.2f}':>6}" for v in row.values()))

    if details:
        print("\nDetails")
        for line in rep.details:
            print("  " + line)
    elif rep.details:
        print(f"\n{len(rep.details)} differences from the labels; run with --details to list them.")


if __name__ == "__main__":
    main()
