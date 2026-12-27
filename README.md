# HireSense AI

Career and recruitment platform. Candidates see how their resume matches a job, with the resume line behind every matched skill and the gaps worth closing. Recruiters review applications with the same evidence, in the order they arrived. Scores are estimates, and every hiring decision stays with a person.

![The candidate's match report: an estimated match of 93 with its breakdown](docs/screenshots/05-match-report.webp)

**Demo video:** [docs/media/hiresense-demo.webm](docs/media/hiresense-demo.webm) (1 min 49 s, no sound). Every person, company and resume in the video and screenshots is fictional.

> **Status: version 1.1.** All nine phases in [PLAN.md](PLAN.md) are done; phase 9 added what real users need: password reset, email confirmation, downloading and deleting an account, and a privacy page. CI builds and runs the Docker setup on every push, over HTTP and over HTTPS behind Caddy, and it passes ([infrastructure/README.md](infrastructure/README.md)). It hasn't been deployed to a real server yet.

## What it does

**For candidates**
- Upload a PDF resume. HireSense reads it into skills, each with the line it came from, and the candidate can correct them.
- Pick a published job, or paste any job description, and get an **estimated match**:
  - a breakdown into required skills, preferred skills, relevant experience and education;
  - the quote behind every matched skill;
  - the gaps, and what to do next.
- Apply with a chosen resume and follow the application through its stages.
- Take timed assessments a hiring team invites them to: one question at a time on a page without distractions, with answers saved as they go and the rules explained before the timer starts. In a written interview, going on to the next question is final, and the rules say so.
- Optional AI writing: interview practice aimed at the job and the gaps, and clearer wording for resume lines. A rewrite that changes a number or a skill is removed.

**For recruiters**
- Post structured jobs with required and preferred skills.
- See applicants in the order they applied, each with the evidence for every skill. HireSense never ranks or rejects anyone.
- Move applications through Applied, In review, Interview, Offer and Not selected, with notes for the hiring team. An optional AI summary is checked against the evidence.
- Assess applicants in rounds (for example aptitude, then technical) from the organization's question bank, which can start from 19 hand-checked sample questions. Invite an applicant to a round, with extra time when they ask for it. Choice answers mark themselves; written and code answers are marked by the team against a marking guide. Results never move an application on their own.
- Prepare a written interview for one applicant: questions about their own resume and the job, written by hand or started from an AI draft. The applicant answers in writing, one question at a time.
- Draft questions with the optional AI, for an interview or for the question bank. Each draft shows what it is about, and nothing is used until a person has checked and added it. A small local model gets some answer keys wrong, and the page says so.
- Get a whole round drafted from the job. When a job is published, the optional AI drafts a technical test on its required skills and an interview on its duties, using the team's own questions first. Answers are compared with official documentation, and the page shows the quote and the link when it finds one. The recruiter reads the questions, changes or removes some, and approves the round with one click. Until then no candidate can get it.
- Ask the optional AI for help with marking: it suggests marks for written and code answers, key point by key point, with the candidate's own words quoted. A person accepts or changes every mark. Once a test is marked, it can also write a short summary: where marks were lost, what went well and what to ask next.
- Allow a retest, with a reason, when something went wrong (for example, the internet stopped). Every try is kept with its own answers and marks, and the new one uses questions the candidate hasn't seen first, if the round has more.
- Monitor a test: it asks for full screen, covers the questions when the candidate opens another tab or program, blocks copying, pasting and printing, and shows their name across the page. The team sees what was noticed as facts next to the answers.
- Ask for the camera during a monitored test: the questions are covered while it is off or a phone seems to be in view, and a second person or an empty picture is noted. The picture is checked in the candidate's own browser and never sent or saved. The check can miss a phone or be wrong, and nothing here can block a screenshot or see a phone behind the camera or another computer.

**For admins**
- Health of every part, usage counts, accounts that can be suspended, and an activity log that keeps ids and counts, never content.

**For everyone**
- An account page: change your name or password, confirm your email, download everything HireSense holds about you as a zip, or delete the account. Before deleting, it lists exactly what goes and what stays.
- "Forgot your password?" by email, and a link to confirm the email address after signing up.
- A privacy page in plain words: what is kept, what matching never uses, who can see what, and which AI model (if any) writes text.

## Screenshots

| | |
|---|---|
| ![Home page with the 3D skill scene](docs/screenshots/01-landing.webp) | ![A resume read into skills, each with its source line](docs/screenshots/04-resume-skills.webp) |
| Home page | Skills read from a resume, with their source lines |
| ![Interview practice written for the job](docs/screenshots/07-interview-practice.webp) | ![An application at the Interview stage](docs/screenshots/08-application.webp) |
| Interview practice | An application, as the candidate sees it |
| ![Applicants in the order they applied](docs/screenshots/11-applicants.webp) | ![An applicant with the estimate, evidence summary and stages](docs/screenshots/12-applicant.webp) |
| Applicants, never ranked | One applicant: evidence, summary, stage, notes |
| ![Admin system overview](docs/screenshots/13-admin-overview.webp) | ![The match report on a phone](docs/screenshots/16-mobile-match-report.webp) |
| Admin overview | On a phone |

All 19, including full-page views, are in [docs/screenshots](docs/screenshots).

## Documentation

| Document | What's in it |
|---|---|
| [docs/architecture.md](docs/architecture.md) | The parts, how a resume is read and matched, decisions and their reasons |
| [docs/api.md](docs/api.md) | Both APIs: signing in, conventions, who can call what. OpenAPI files in [docs/openapi](docs/openapi) |
| [docs/database.md](docs/database.md) | Every table and relationship, with a diagram |
| [docs/ai-service.md](docs/ai-service.md) | Parsing, scoring, the evaluation set, and the AI writing guardrails |
| [docs/deployment.md](docs/deployment.md) | Putting it on a server with HTTPS, backups, and what to know first |
| [docs/mvp-scope.md](docs/mvp-scope.md) | What v1 includes and leaves out |

## Structure

| Folder | What it is |
|---|---|
| `backend/` | Laravel 12 REST API (`/api/v1`), auth, business rules, queue jobs |
| `frontend/` | React + TypeScript (Vite), Tailwind |
| `ai-service/` | Python FastAPI: resume/job parsing, skill matching, scoring, optional AI writing |
| `docs/` | Scope, architecture, decisions |
| `infrastructure/` | Docker Compose for the whole stack ([infrastructure/README.md](infrastructure/README.md)) |
| `.github/workflows/` | CI: every part's tests, then the browser journeys, on every push |

## Requirements

PHP 8.2+ (with `pdo_mysql`, `mbstring`, `fileinfo`, `intl`, `zip`), Composer 2, MySQL 8 or MariaDB 10.4+, Node 20+, Python 3.12.

Turn on PHP's OPcache, or every API call reloads all of Laravel and the app feels slow (XAMPP ships with it off). In `php.ini`, set `zend_extension=opcache`, `opcache.enable=1` and, so code changes show at once, `opcache.revalidate_freq=0`. Then restart `php artisan serve`. On one laptop this took each call from about 0.22 s to 0.08 s. `php artisan serve` answers one request at a time on Windows, so this matters most when a page asks for several things at once.

## Run locally

Start MySQL/MariaDB first (e.g. from the XAMPP control panel). Then, in four terminals:

```powershell
# 1. Laravel API  → http://127.0.0.1:8000
cd backend
copy .env.example .env      # first time only, then fill DB_* and AI_SERVICE_TOKEN
php artisan key:generate    # first time only
php artisan migrate
php artisan serve

# 2. Queue worker: reads uploaded resumes, calculates estimates (including the one sent with
#    each application) and runs AI writing. Without it, resumes stay "Waiting to be read".
#    Restart it after changing backend code: a running worker keeps the old code in memory.
#    The timeout leaves room for a local AI model, which can take a few minutes on a laptop.
cd backend
php artisan queue:work --tries=3 --timeout=250

# 3. AI service  → http://127.0.0.1:8001  (docs at /docs)
cd ai-service
python -m venv .venv; .venv\Scripts\activate   # first time only
pip install -r requirements-dev.txt            # first time only
copy .env.example .env                         # first time only, set AI_INTERNAL_TOKEN
uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload

# 4. Frontend  → http://localhost:5173
cd frontend
npm install                 # first time only
npm run dev

# 5. The scheduler. Every minute it submits assessments whose time ran out while the page was
#    closed; once a day it removes activity-log entries older than AUDIT_RETENTION_DAYS (90 by
#    default). Without it, those assessments are submitted when someone next opens them.
cd backend
php artisan schedule:work
```

Then open http://localhost:5173.

**Emails** (password reset, email confirmation) aren't sent while running locally: `MAIL_MAILER=log` writes them to `backend/storage/logs/mail.log`. To open one, print the links from the latest emails (the queue worker must be running, because emails are sent in the background):

```powershell
cd backend
php artisan hiresense:mail-links                  # the 5 newest; add --to=someone@example.test for one address
```

To send real emails, set the `MAIL_*` SMTP settings: see [docs/deployment.md](docs/deployment.md#email).

`AI_INTERNAL_TOKEN` (ai-service) and `AI_SERVICE_TOKEN` (backend) must be the same value. Generate one with `python -c "import secrets; print(secrets.token_hex(32))"`.

### Accounts and demo data

`php artisan migrate --seed` loads the skill list and, outside production, three demo accounts, all with the password `password`:

| Role | Email |
|---|---|
| Candidate | candidate@hiresense.test |
| Recruiter | recruiter@hiresense.test |
| Admin | admin@hiresense.test |

For something to look at, load the demo story: three weeks of fictional hiring activity at "Demo Tech Pvt Ltd".
- **What it adds:** a second recruiter, eight candidates with real PDF resumes, five jobs, applications at every stage, and team notes.
- **How:** through the app's own code, with the AI service running, so every estimate is real.
- **Where:** keep it apart from your own data by giving it its own database. Set `DB_DATABASE=hiresense_demo` in `backend/.env` and create that database, then:

```powershell
cd backend
php artisan migrate --seed
php artisan hiresense:demo-data             # add --with-ai for practice questions, suggestions and a summary
```

Change `DB_DATABASE` back to return to your own data. Running the command again changes nothing. With `--with-ai`, it writes any AI text that didn't finish the first time; a local model sometimes returns an answer the guardrails reject.

**Without demo accounts** (in production they are never made): create an admin with `php artisan hiresense:create-admin`. It asks for a name, an email and a password, or makes up a password and shows it once.

The admin account opens a system overview (database, background jobs, AI service and AI writing health, plus usage counts), an accounts list where accounts can be suspended and reactivated, and the activity log.

## Run with Docker

`infrastructure/docker-compose.yml` runs the whole stack (nginx with the built app, Laravel, a worker, a scheduler, the AI service, MariaDB, and optionally Ollama) on http://localhost:8080. Setup and caveats: [infrastructure/README.md](infrastructure/README.md).

For a public server, `docker-compose.prod.yml` adds Caddy in front for HTTPS: see [docs/deployment.md](docs/deployment.md).

## AI writing (optional)

Practice interview questions, clearer resume wording, evidence notes for the hiring team, suggested marks, test summaries and drafted test questions are written by a language model. Matching never uses one, and with AI writing switched off (`AI_LLM_PROVIDER=none`, the default) these features are simply hidden. Set it in `ai-service/.env`, then restart the AI service:

- **A model on this computer (free; resume text and test answers stay on the machine):** install [Ollama](https://ollama.com), run `ollama pull llama3.2`, and set `AI_LLM_PROVIDER=ollama`. Answers take from 20 seconds to a minute or two, depending on the graphics card.
- **The Claude API (faster; sends job text, and redacted resume lines and test answers, to Anthropic, billed per use):** set `AI_LLM_PROVIDER=anthropic`. For credentials, sign in once with `ant auth login` (the SDK finds that sign-in by itself), or set `ANTHROPIC_API_KEY` (or `AI_ANTHROPIC_API_KEY` in `ai-service/.env`). The default model is `claude-opus-5-5` with low effort, and server-side refusal fallback is on.
- **Google's Gemini, for test questions only (optional, next to either of the above):** set `AI_GEMINI_API_KEY` to a key from [Google AI Studio](https://aistudio.google.com/apikey). It gets a job's title, skills and duties, never a resume, a test answer or a name. On the free plan Google may read what it is sent.

All settings, the guardrails and the API are in [docs/ai-service.md](docs/ai-service.md#ai-writing-phase-6).

## Tests

```powershell
cd backend;    php artisan test            # uses the hiresense_test database
cd ai-service; .venv\Scripts\python -m pytest
cd ai-service; $env:HIRESENSE_LIVE_LLM = "1"; .venv\Scripts\python -m pytest tests\test_llm_live.py -s   # against a real local model
cd ai-service; .venv\Scripts\python eval\run_eval.py   # extraction precision/recall on the fictional sample set
cd ai-service; .venv\Scripts\python scripts\try_match.py RESUME.pdf JOB.txt   # readable match report (service must be running)
cd frontend;   npm test                    # unit and component tests (Vitest)
cd frontend;   npm run lint; npm run build # lint, type-check, build
```

**Browser journeys (Playwright).** They drive the real app through the blueprint's demo scenario: a recruiter posts a job, and a candidate uploads a resume, reads the estimate and applies. The hiring team then reviews and moves the application, sets up an assessment round and invites the candidate, who turns on the camera (a made-up one that shows a grey picture) and takes it in full screen; the team reads what the page noticed, marks the written answer, and allows a retest. They also prepare a written interview, which the candidate answers one question at a time. Another candidate is refused access, and the admin checks the activity log and suspends and reactivates an account. Every account they create is fictional and new on each run, so they add rows to your dev database. Start the whole stack first (all four terminals above, with the demo accounts seeded), then:

```powershell
cd frontend
$env:E2E_CHANNEL = "msedge"; npm run e2e   # uses the installed Edge instead of downloading a browser
```

To check the production security headers too, run them against the built app: stop `npm run dev`, run `npm run preview:prod`, then `npm run e2e` (see [infrastructure/README.md](infrastructure/README.md#checking-the-security-headers-without-docker)).

**CI** ([.github/workflows/ci.yml](.github/workflows/ci.yml)) runs on every push and pull request:
- the Laravel tests on PHP 8.2 and 8.4 against MariaDB;
- pytest plus the accuracy report;
- lint, Vitest and the build;
- then the browser journeys against the production build with its security headers;
- and the Docker stack: it builds the images and starts the containers, creates the first admin with `hiresense:create-admin`, and runs the browser journeys against it. It does this twice: over plain HTTP, then over HTTPS behind Caddy with the public-server settings. Nobody's computer needs Docker for this.

The AI service's API contract, scoring rules and evaluation results are in [docs/ai-service.md](docs/ai-service.md).

**API and database docs** are generated from the code. Run these after changing routes, the AI service's endpoints or a migration:

```powershell
cd backend;    php artisan scramble:export --path=../docs/openapi/backend-api.json   # Laravel API (browsable at /docs/api while APP_ENV=local)
cd ai-service; .venv\Scripts\python scripts\export_openapi.py                          # AI service
cd backend;    php artisan hiresense:database-doc                                      # docs/database.md
```

## Security and privacy

- **Rate limits:** per signed-in account, or per address before signing in. A request over a limit gets a 429 that says how long to wait. A test fails if a route is added without a limit.

  | What | Limit |
  |---|---|
  | Sign-in | 5 a minute per email and address, 20 a minute per address |
  | Registration | 10 a minute and 30 an hour per address |
  | Emails (password reset, confirmation link) | 5 an hour per email address; 5 a minute and 30 an hour per network address |
  | Using a link from an email | 10 a minute per address |
  | New password, deleting the account | 6 a minute |
  | Download my data | 3 every 10 minutes |
  | Resume uploads | 10 a minute, 60 a day |
  | Analyses, applications and re-reads | 20 a minute, 300 a day, shared |
  | AI writing | 6 a minute, 60 a day |
  | Saving assessment answers | 180 a minute |
  | Reports from a monitored test page | 60 a minute |
  | Other changes (including deletions and withdrawals) | 60 a minute |
  | Every request, reads included | 240 a minute |
- **Activity log:** records who signed in (or failed to), uploaded, analysed, applied, changed a stage, added a note, viewed an applicant's resume, changed a job, used AI writing, changed the question bank or a job's assessment rounds, prepared an interview, sent or cancelled an assessment invitation, started or submitted an assessment, marked an answer, and suspended or reactivated an account. It also records password reset requests and resets, password changes, email confirmations, data downloads and account deletions.
  - It keeps ids, sizes and lengths, never content: no note text, file names or typed passwords. A failed sign-in doesn't store the email that was typed.
  - Entries can't be edited, and are removed after `AUDIT_RETENTION_DAYS`.
- **Passwords and email links:**
  - "Forgot your password?" answers the same way whether or not an account exists, so it can't be used to find out who has signed up.
  - A reset link works once, for an hour. A confirmation link works for a day, and stops working if the address changes.
  - Choosing a new password signs out every other browser and ends "remember me" everywhere; the browser it was changed in stays signed in. Changing a password or deleting the account asks for the current password.
- **Deleting an account** removes the account and what it owns at once: resumes and their files, analyses, applications with the resume copies sent and the assessments taken for them, and AI-written text.
  - A recruiter's jobs move to a colleague. The last recruiter of an organisation deletes the organisation, its jobs and the applications sent to them; the candidates keep their own accounts and resumes.
  - Notes the person wrote for a hiring team stay, without their name. The activity log keeps its entries until `AUDIT_RETENTION_DAYS`, with the person's id removed.
  - The only admin can't delete their account.
- **Download my data:** a zip with a README: the account, resumes with their PDFs, skills, analyses, applications with the resume copy each one sent, AI-written text and the account's activity log, as JSON.
  - A candidate's download includes the questions and their own answers from every assessment, and what a monitored test page recorded. It leaves out what a hiring team wrote about them (notes and AI summaries) and the answer keys and marks: those are the team's records.
  - A recruiter's download has their jobs and the notes they wrote, but not applicants' resumes or analyses, which belong to the candidates.
- **Suspension:** a suspended account is signed out on its very next request, and the sign-in page tells them why. Signing out is the only signed-in action a suspended account can still take; a test fails if any other signed-in route skips this check.
- **Headers:** the API sends `nosniff`, `X-Frame-Options: DENY`, a no-content CSP on JSON, and HSTS over HTTPS. It doesn't advertise its PHP version.
  - In Docker, nginx gives the app a strict Content-Security-Policy: only this site's own scripts, styles, fonts and API. The camera is allowed for this site only, and the browser still asks the person first; the microphone is blocked.
  - CORS allows only `FRONTEND_URL`.
- **Secrets** live only in `.env` files, which git ignores and the Docker build never copies. CI makes up throwaway passwords and tokens for each run.

## Responsible AI

- Scores are labelled as estimates and always show their breakdown and evidence.
- Candidates review the skills read from their resume and can correct them before any match.
- Recruiters see applicants in the order they applied, never ranked by score. People move each application through its stages; nothing is accepted or rejected automatically, and every change is logged with who made it.
- A candidate sees the same estimate and evidence the hiring team sees for their application, but never the team's internal notes.
- Assessment marks are given by a person or, for choice questions, by an exact match with the right options. The AI can only suggest: its marks don't count until someone on the team accepts them, each one shows the words it is based on, and it isn't given the candidate's name or what monitoring recorded. A small local model is often wrong, usually too strict, and the page says so.
- AI-drafted questions are only a starting point. A person checks, changes and adds each one, and an interview question keeps a note that it began as a draft. The model gets resume lines and the job, never the candidate's name or contact details, and questions about private life are removed by code.
- Marks are a record for the hiring team to read with everything else. A pass mark is only a guide shown next to them; nobody is invited, moved on or turned down automatically. Candidates are told the rules before the timer starts, and can ask for extra time.
- Monitoring a test records facts, not a verdict: nothing is labelled cheating, and marks don't change. Candidates are told what is recorded before they start, and it can be turned off for someone who needs that. The microphone is never used, and what someone tried to paste isn't kept.
- When a test needs the camera, the picture stays in the candidate's browser: a program there looks for a phone, a second person or nobody, and only short notes reach the hiring team, with a warning that they can be wrong. It doesn't recognise faces or read expressions. A phone in view covers the questions but never ends the test, and the candidate can say that it isn't one. The camera can be left out for a candidate who needs that.
- Name, photo, age, gender, address and other protected traits are never used in matching.
- AI-written text is always labelled with the model that wrote it, and can be edited, dismissed or deleted. The model only words things: facts go in with ids it must point at, and the code fills in the real quotes. Rewrites that change a number or a skill, and notes that pass a verdict or misstate the evidence, are removed before anyone sees them. The overview the hiring team reads is computed from the analysis, not written by the model.
- Resume and job text is treated as untrusted when it goes to a model: contact details are removed, and text that tries to give the model instructions is neutralised.
- Resumes are stored privately and can be deleted by their owner. An application keeps its own copy of the resume that was sent; it stays with the hiring team, even after the candidate withdraws.
- Use fictional demo data only.
