"""Quality floor on the hand-labelled sample set (eval/). Fails if a change makes extraction worse."""

import importlib.util
import sys
from pathlib import Path

import pytest

EVAL = Path(__file__).resolve().parent.parent / "eval" / "run_eval.py"


@pytest.fixture(scope="module")
def report():
    spec = importlib.util.spec_from_file_location("hiresense_run_eval", EVAL)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module  # dataclasses look their module up here
    try:
        spec.loader.exec_module(module)
        return module.evaluate()
    finally:
        sys.modules.pop(spec.name, None)


def test_resume_extraction_quality(report):
    m = report.as_dict()
    assert m["resume_skill_precision"] >= 0.95
    assert m["resume_skill_recall"] >= 0.95
    assert m["resume_strength_accuracy"] >= 0.95
    assert m["resume_education_accuracy"] == 1.0


def test_job_parsing_quality(report):
    m = report.as_dict()
    assert m["job_required_precision"] >= 0.95
    assert m["job_required_recall"] >= 0.90
    assert m["job_preferred_precision"] >= 0.95
    assert m["job_preferred_recall"] >= 0.95
    assert m["job_either_or_precision"] >= 0.9
    assert m["job_either_or_recall"] >= 0.9
    assert m["job_years_accuracy"] == 1.0
    assert m["job_education_accuracy"] == 1.0


def test_best_fit_resume_ranks_first_for_every_job(report):
    assert report.best_fit_right == report.n_jobs


def test_scores_stay_in_range(report):
    for row in report.scores.values():
        assert all(s is None or 0 <= s <= 100 for s in row.values())
