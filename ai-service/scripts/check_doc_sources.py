"""Checks that every page in data/doc_sources.json can still be read, may be read by a program (robots.txt),
holds enough text, and is listed under a skill HireSense knows.

    .venv\\Scripts\\python scripts\\check_doc_sources.py
"""

import json
import sys
import urllib.robotparser
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import urlsplit

import httpx

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from app.llm.sources import _fetch, passages_in  # noqa: E402

AGENT = "quiz-answer-checker"


def robots(host: str, client: httpx.Client) -> urllib.robotparser.RobotFileParser:
    rules = urllib.robotparser.RobotFileParser()
    r = client.get(f"https://{host}/robots.txt", follow_redirects=True)
    rules.parse(r.text.splitlines() if r.status_code == 200 else [])
    return rules


def main() -> int:
    sources = json.loads((ROOT / "data" / "doc_sources.json").read_text(encoding="utf-8"))["sources"]
    known = {s["name"] for s in json.loads((ROOT / "data" / "skills.json").read_text(encoding="utf-8"))["skills"]}
    unknown = sorted({skill for s in sources for skill in s["skills"]} - known)
    urls = [(s["skills"][0], p["url"]) for s in sources for p in s["pages"]]

    with httpx.Client(timeout=20, headers={"User-Agent": f"Mozilla/5.0 (compatible; {AGENT}/1.0)"}) as client, ThreadPoolExecutor(6) as pool:
        hosts = sorted({urlsplit(u).netloc for _, u in urls})
        rules = dict(zip(hosts, pool.map(lambda h: robots(h, client), hosts), strict=True))

        def problem(item: tuple[str, str]) -> str | None:
            _, url = item
            if not rules[urlsplit(url).netloc].can_fetch(AGENT, url):
                return "the site doesn't allow programs to read it"
            try:
                passages = passages_in(_fetch(url, client))
            except httpx.HTTPError as e:
                return f"{type(e).__name__}: {str(e)[:90]}"
            return None if sum(map(len, passages)) >= 1200 else f"only {sum(map(len, passages))} characters of text"

        bad = [(skill, url, p) for (skill, url), p in zip(urls, pool.map(problem, urls), strict=True) if p]

    for skill, url, p in bad:
        print(f"{skill}: {url}\n    {p}")
    if unknown:
        print("Not in data/skills.json:", ", ".join(unknown))
    print(f"{len(urls) - len(bad)} of {len(urls)} pages are fine.")
    return 1 if bad or unknown else 0


if __name__ == "__main__":
    raise SystemExit(main())
