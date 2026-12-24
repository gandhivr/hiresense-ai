"""Writes the AI service's OpenAPI document to docs/openapi/ai-service.json.

FastAPI builds it from the routes and Pydantic models; the running service also serves it at
/openapi.json, with an interactive version at /docs. Run after changing an endpoint or a schema:

    .venv\\Scripts\\python scripts\\export_openapi.py
"""

from __future__ import annotations

import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from app.main import app  # noqa: E402  (needs the path above)

OUT = ROOT.parent / "docs" / "openapi" / "ai-service.json"


def main() -> int:
    spec = app.openapi()
    spec["servers"] = [{"url": "http://127.0.0.1:8001", "description": "Local; inside Docker it is http://ai-service:8001"}]
    OUT.parent.mkdir(parents=True, exist_ok=True)
    OUT.write_text(json.dumps(spec, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"{OUT}: {len(spec['paths'])} paths, {len(spec.get('components', {}).get('schemas', {}))} schemas")
    return 0


if __name__ == "__main__":
    sys.exit(main())
