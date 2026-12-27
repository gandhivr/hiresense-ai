# Architecture

HireSense is three programs and a database. Laravel owns the data and every rule about who may do what. Python reads documents and calculates explained estimates. React is the only client. Matching is ordinary code you can test; a language model is optional, and only rewords facts the code has already established.

## The parts

```mermaid
flowchart LR
    browser["Browser<br/>React + TypeScript SPA"]
    subgraph web["Same origin (Vite in development, nginx in Docker)"]
        static["Built app<br/>HTML, JS, CSS, fonts"]
        api["Laravel 12 API<br/>/api/v1, Sanctum session"]
    end
    db[("MariaDB<br/>25 tables")]
    disk[("Private disk<br/>resume PDFs")]
    worker["Queue worker<br/>ParseResume, RunAnalysis,<br/>RunAiGeneration, emails"]
    scheduler["Scheduler<br/>closes timed-out assessments,<br/>prunes the activity log"]
    ai["AI service<br/>FastAPI, internal only"]
    llm["Optional language model<br/>Ollama (local) or Claude API"]
    gemini["Optional: Gemini API<br/>test questions only"]
    docs["Public documentation pages"]

    browser -->|"cookies + CSRF"| static
    browser -->|"/api, /sanctum"| api
    api --> db
    api --> disk
    api -.->|"queues jobs"| db
    worker --> db
    worker --> disk
    worker -->|"X-Internal-Token,<br/>X-Correlation-ID"| ai
    scheduler --> db
    ai -.->|"AI writing only"| llm
    ai -.->|"job title, skills, duties"| gemini
    ai -.->|"reads fixed pages"| docs
```

| Part | Owns | Never does |
|---|---|---|
| **React app** (`frontend/`) | Screens, forms, polling for background work, the 3D scene on the landing page | Decide access, store tokens (the session is an HttpOnly cookie) |
| **Laravel API** (`backend/`) | Accounts, roles, organizations, jobs, resumes, applications, notes, the activity log, rate limits, all access checks (Policies) | Read PDFs or score anything itself |
| **Queue worker** (same code) | Talking to the AI service, retries with backoff, turning failures into messages people can act on | Block a web request on the AI service |
| **AI service** (`ai-service/`) | PDF text, sections, skills with evidence, job parsing, the explained estimate, the optional LLM calls | Store anything, see a name or contact line in `/match`, decide anything |
| **MariaDB** | Everything durable | |

The API contract between Laravel and Python, the scoring rules and the evaluation results are in [ai-service.md](ai-service.md). Every table and column is in [database.md](database.md). The HTTP API is in [api.md](api.md).

## Reading a resume

Uploading never waits for the AI service. The file is stored first, under a random name on a private disk, and a job reads it in the background while the page polls.

```mermaid
sequenceDiagram
    autonumber
    actor C as Candidate
    participant UI as React app
    participant API as Laravel API
    participant DB as MariaDB (data + queue)
    participant W as Worker
    participant AI as AI service

    C->>UI: Choose a PDF
    UI->>API: POST /resumes (multipart)
    API->>API: Check type, size and signature, store as resumes/{user}/{uuid}.pdf
    API->>DB: resume row + ParseResume(resume, storage key) on the queue
    API-->>UI: 201, status "pending"
    W->>DB: take the job
    W->>AI: POST /internal/v1/parse-resume (PDF bytes)
    AI-->>W: sections, skills with quotes and pages, education, warnings
    W->>DB: sections + candidate_skills, status "parsed"
    loop every few seconds until read
        UI->>API: GET /resumes/{id}
    end
    UI-->>C: "Check your skills": keep, leave out or add
```

If the file was replaced while it was being read, the result is thrown away (the job carries the storage key it was queued for). An outage is retried twice with backoff and then shown as "the reading service isn't responding"; a refused file (scanned, too long) fails at once with the service's own reason.

## An estimate, and applying

```mermaid
sequenceDiagram
    autonumber
    actor C as Candidate
    participant API as Laravel API
    participant W as Worker
    participant AI as AI service
    actor R as Hiring team

    C->>API: POST /analyses {resume, job}
    API-->>C: 202 queued
    W->>AI: POST /internal/v1/match (skills, evidence, sections without the header, job)
    AI-->>W: estimate, breakdown, findings with evidence, closest experience lines
    Note over W: stored with score, taxonomy and parser versions
    C->>API: POST /jobs/{job}/applications {resume}
    API->>API: copy the PDF, freeze the exact /match request
    API-->>C: 201 "Applied"
    W->>AI: POST /internal/v1/match (the frozen request)
    R->>API: GET /recruiter/jobs/{job}/applications
    API-->>R: applicants in the order they applied, skill coverage, no score in the list
    R->>API: PATCH /applications/{id}/status {stage, note}
    Note over API: every change logged with who made it, nothing moves by itself
```

**An application is a snapshot.** It keeps its own copy of the PDF and of the match request, so the candidate replacing their resume or the recruiter editing the job never changes what the hiring team is reviewing. The candidate sees the same estimate and evidence as the team, never the team's notes.

## AI writing

The language model is called only for wording: interview practice, clearer resume lines, short notes for the hiring team, and suggested marks for test answers. It never sees a name or contact line, and it never decides a fact or a mark: it says which key points an answer covers and where, code works out the marks, and a person accepts or changes them. Test questions can be written by a second model, Google's Gemini, which gets a job's title, skills and duties and nothing about a person. Code plans the round, compares answers with official documentation, and a recruiter approves the round before any candidate can get it.

```mermaid
flowchart LR
    facts["Facts from the analysis<br/>L1, Q1, R1… ids"] --> prompt["Prompt + JSON schema"]
    prompt --> model["Ollama or Claude"]
    model --> check{"Checks"}
    check -->|"points at a real id,<br/>keeps numbers and skills,<br/>no verdict words"| keep["Stored, labelled with<br/>model and prompt version"]
    check -->|"fails"| drop["Dropped<br/>(one retry for bad JSON)"]
```

The overview the hiring team reads is computed from the analysis, not written by the model. Details and the prompt-injection handling: [ai-service.md § AI writing](ai-service.md#ai-writing-phase-6).

## Decisions

| Decision | Why |
|---|---|
| **Matching is deterministic code**, the language model optional | Testable (244 Python tests, a labelled evaluation set), free to run, works offline, and the demo can't break because an API is down |
| **One skill taxonomy** (`ai-service/data/skills.json`, 284 skills, 650+ spellings) read by both Python and Laravel | Matching quality depends on it more than on any model; one file means one truth |
| **Estimates, never verdicts.** No ranking, no automatic rejection | A score is a reading aid with its evidence. People decide, and every stage change records who made it |
| **Sanctum SPA cookies**, not tokens in `localStorage` | An XSS bug can't steal a session it can't read; CSRF is handled by Sanctum |
| **Queue for anything slow** | A PDF or a local model can take minutes; requests stay fast and failures become messages |
| **Not found instead of forbidden** for other people's records | The API never confirms that someone else's resume or application exists |
| **Activity log keeps ids, never content** | Admins can see who did what without the log becoming a copy of resumes and notes |
| **`pdfplumber` (MIT), not PyMuPDF (AGPL)** | No licence surprises |
| **The camera check runs in the candidate's browser** (YOLOX-Tiny, Apache-2.0, on ONNX Runtime Web, MIT, in a Web Worker) | Pictures of people never reach the server, so there are none to protect, leak or misuse. The cost: a 24 MB download before the test, and a candidate who changes the page's code can fool it, like every other check in a browser |

The full list, phase by phase, is in [PLAN.md](../PLAN.md#progress).

## Security in one place

- **Access:** Laravel Policies on every record, organization-scoped for recruiters; role middleware on every route group; a suspended account is signed out on its next request.
- **Limits:** a baseline rate limit on every route plus tighter ones for sign-in, uploads, estimates and AI writing. Tests fail if a route has neither, or if a signed-in route skips the suspension check.
- **Files:** PDFs only (extension, detected type and `%PDF` signature), 5 MB, at most 5 per candidate, served only through an authorised route with `nosniff` and `no-store`.
- **Service to service:** the AI service listens on an internal address only and needs a shared token on every call; every call carries a correlation id that shows up in both services' logs.
- **Browser:** a strict Content-Security-Policy from nginx (only the site's own scripts, styles, fonts and API, plus `'wasm-unsafe-eval'` for the camera check's own WebAssembly), `frame-ancestors 'none'`, CORS limited to the frontend.
- **Secrets** live only in `.env` files that git and the Docker build both ignore.

## Running it

| Where | How |
|---|---|
| Your computer, for development | Five terminals: Laravel, queue worker, AI service, Vite, scheduler ([README](../README.md#run-locally)) |
| Your computer, whole stack | `docker compose up` in `infrastructure/` ([infrastructure/README.md](../infrastructure/README.md)) |
| A server | The same stack with HTTPS in front ([deployment.md](deployment.md)) |
