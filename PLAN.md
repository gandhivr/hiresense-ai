# HireSense AI — Build Plan

Source: `HireSense_AI_Project_Blueprint.pdf` (v1.0, Dec 2026). This file turns the blueprint into an ordered build plan for this machine.

## Progress

| Phase | Status |
|---|---|
| 0 Setup | ✅ Done (2026-12-22): toolchain, DBs `hiresense` + `hiresense_test`, git, monorepo skeleton, scope doc |
| 1 Foundation | ✅ Done (2026-12-22): Sanctum SPA auth, roles, organizations, React login/register/dashboards, 14 backend tests passing, end-to-end sign-in verified through the Vite proxy |
| 2 Jobs & resumes | ✅ Done (2026-12-22): 178-skill taxonomy shared by Python + Laravel, recruiter job lifecycle, candidate job targets, private PDF upload/view/replace/delete, 44 backend + 8 Python tests, 17-step end-to-end check |
| Design pass | ✅ Done (2026-12-22): new visual identity (Instrument Serif + Inter, violet/teal/amber tokens in `frontend/src/index.css`), public landing page at `/`, live three.js "skill constellation" (lazy-loaded, pauses off-screen, still frame for reduced motion), split auth screens, redesigned app shell and dashboards. Checked in headless Edge at desktop and mobile sizes |
| 3 AI service (core) | ✅ Done (2026-12-22): FastAPI with token, correlation ID and size/page limits. `parse-resume` (pdfplumber → sections → skills with evidence, page and strength), `parse-job` (required/preferred cues, either/or groups, years, responsibilities, education), `match` (scoring v1 with evidence, implied skills, breakdown, `score_version`). Taxonomy grew to 284 skills (v2026.12.3). Eval set of 7 resumes + 4 JDs: resume skills P 0.993 / R 0.979, best-fit resume ranked first for 4/4 jobs. 111 pytest tests pass, Laravel's 44 still pass. Contract and results: [docs/ai-service.md](docs/ai-service.md) |
| 4 Integration | ✅ Done (2026-12-22): queued `ParseResume` (on upload/replace, retry endpoint) and `RunAnalysis` jobs with 3 tries and backoff; refused files fail at once with the service's message, outages fail after retries with a plain message. New tables `candidate_skills`, `analysis_runs`, `analysis_findings`; parser/taxonomy/score versions stored. Candidate skill review (mark "not right", add missed skills, restore). Report UI: estimate ring, breakdown, findings with evidence quotes, either/or handling, next steps, closest experience lines, "how it's calculated", history, dashboard. 67 backend tests, 112 Python tests. Browser walkthrough passed, including stopping the AI service (clean failure after ~38 s) and recovering |
| 5 Recruitment workflow | ✅ Done (2026-12-22): tables `applications`, `application_notes`, `application_events`. A candidate applies to a published job with a read resume. The application keeps its own copy of the PDF and an estimate calculated from input frozen at that moment, so later edits to the resume or the job don't change it. Candidate pages: apply panel, "Applications" list, application page with a stage track, timeline, the resume sent, the same estimate the hiring team sees, and withdraw. Recruiter pages: applicants per job, listed in the order they applied (oldest or newest first, never by score), with stage filters and an evidence-coverage summary instead of a score. The applicant page has the full estimate, the resume copy, a stage control with an optional "why" note, append-only notes, and an activity log showing who did what. Org-scoped policies, dashboards and job lists show counts. 82 backend tests. Browser walkthrough of the §19 demo scenario (without interview questions) passed with fictional accounts |
| 6 LLM features | ✅ Done (2026-12-23): one `LLMProvider` interface with three settings: `none` (default, features hidden), `ollama` (local `llama3.2`, resume text stays on the machine) and `anthropic` (Claude API through the official SDK, `claude-opus-5-5`, low effort, server-side refusal fallback). Endpoints `llm/status`, `interview-questions`, `resume-suggestions`, `recruiter-summary`, each with a JSON schema, id-based grounding, fact checks, one retry, and model + prompt version recorded. Laravel: `ai_generations` and `interview_questions` tables, queued `RunAiGeneration`, `AiFeatures` status, rate limits (6/min, 60/day). UI: "Prepare with AI" under an analysis (practice set and editable resume suggestions with copy and dismiss), Practice pages with practised ticks, practice from an application at the Interview stage, and the "Summary of the evidence" card for the hiring team. 94 backend tests, 131 Python tests (+3 live tests against Ollama, passing). Browser walkthrough with the real local model passed (20/21 at first, the miss was the test's timing; then 7/7 follow-up checks) |
| 7 Hardening | ✅ Done (2026-12-23): rate limits on every API route (a 240/min baseline, plus named limits for sign-in, registration, uploads, analyses, AI writing, changes and admin), checked by a coverage test. Append-only `audit_logs` (ids, sizes and lengths, never content; 90-day pruning on a schedule). Admin area: system health, accounts with suspend/reactivate, activity log. Security headers on the API and CORS limited to the frontend. Docker Compose for the whole stack, not yet run because Docker isn't installed here. GitHub Actions CI. Playwright journeys for the §19 demo scenario plus access and admin checks. 119 backend tests, 28 Vitest tests, 7 Playwright journeys passing in Edge, also against the production build with nginx's Content-Security-Policy |
| 8 Release | ✅ Done (2026-12-23), except a real deployment: fictional demo data (`php artisan hiresense:demo-data [--with-ai]`: 8 fictional candidates, 5 jobs from 2 recruiters, applications from Applied through Offer and Not selected, optional AI writing that can be retried), refused unless `HIRESENSE_DEMO_DATA=true`. `hiresense:create-admin` creates the first admin on a real server. Docs: [architecture](docs/architecture.md), [API](docs/api.md) + OpenAPI files for both services, [database and ERD](docs/database.md) (`hiresense:database-doc`), [deployment](docs/deployment.md). 19 screenshots and a 109-second captioned video from a separate demo database. Production overlay with Caddy (automatic HTTPS, HSTS, secure cookies). Pages now download per area: the main file dropped from 676 to 403 kB (198 to 125 kB compressed). 129 backend tests, 132 Python tests, 29 Vitest tests, 8 Playwright journeys passing, the journeys against the production build. Docker without Docker Desktop: a `Docker stack` CI job builds the containers, creates the first admin and runs the journeys over HTTP, then over HTTPS behind Caddy. Public repo github.com/gandhivr/hiresense-ai; the first CI run passed every job (2026-12-24). It showed the worker ignoring Docker's stop signal (killed after 270 s), now fixed with `stop_signal: SIGTERM` + `init: true` and checked in CI |
| 9 Ready for real users | ✅ Done (2026-12-24), committed (`e17fbaf`) and pushed. Its CI run failed in the browser-test and Docker jobs: a journey typed into the sign-in page's Email box just before the forgot-password page replaced it. The journey now waits for the new page's heading (fixed locally, with Phase 10a). "Forgot your password?" by email (one-hour, single-use link; the same answer whether or not the account exists), email confirmation with a signed one-day link and a reminder banner, an Account page (name, password, email status, "Download my data" as a zip, "Delete my account" listing what goes and what stays), a public Privacy page whose AI section follows the live AI setting (`GET /site`). Emails are queued; locally `MAIL_MAILER=log` writes them to `storage/logs/mail.log` and `php artisan hiresense:mail-links` prints their links. New rate limits for emails, email links, account changes and downloads. Six new activity-log actions; a deleted account shows as "Deleted account (role)". 159 backend tests, 36 Vitest tests, 10 Playwright journeys passing (two new: email links, and change password → download → delete). CI and Docker read the emails the same way |
| 10 Online assessments | ✅ Done (2026-12-26). **10a done (2026-12-24), committed (`3bdb831`) and pushed; CI passed:** an organization question bank (single and multiple choice, short and long answers, code; 19 hand-checked sample questions on request), up to 6 rounds per job (aptitude, technical, written interview) with time, instructions, questions per candidate, shuffle and a pass-mark guide. The team invites an applicant to a round (1–14 days to start, extra minutes as an adjustment) and the candidate gets an email. The test page has no app menus, a timer on the server's clock, one question at a time, answers saved as they're typed, and automatic submission when time runs out (also from the scheduler, every minute, for closed tabs). Choice answers mark themselves (exact match only); the team marks written and code answers against the key points in half marks and can change any mark. Five new tables, 18 routes. 176 backend tests, 45 Vitest tests, 11 Playwright journeys (new: set up a round, invite, take, mark). **10b done (2026-12-25), committed (`62b7712`) and pushed; CI passed:** monitoring during a test, on by default for new rounds and switchable per candidate. The page asks for full screen, blocks copying, pasting and right-click, shows the candidate's name and email as a watermark, and can be answered in one window at a time. It records leaving the page or full screen, blocked copies and pastes, the Print Screen key, text that appears all at once, a second screen and a second window; the team reads these as facts with a timeline next to the answers. **Retests** (the user asked for them, 2026-12-25): after a round is submitted, the team can allow another try with a reason; every try keeps its own answers, marks and monitoring. One new table, 2 routes. 186 backend tests, 49 Vitest tests, 12 Playwright journeys (the assessment one now covers monitoring; new: a retest). **10c done (2026-12-25), committed (`8fbb024`) and pushed; CI passed:** with AI writing on, the team can ask for suggested marks for written and code answers. Each key point gets a verdict (covered, partly, not covered, or check by hand) with the candidate's own words quoted, and code adds up the marks. A suggestion becomes a mark only when a person accepts it. Once every answer is marked, a test summary shows the marks by topic, where marks were lost, what went well and questions to ask next. No new tables (one new column), 2 routes, 2 AI service endpoints. 193 backend tests, 157 Python tests, 55 Vitest tests, 12 Playwright journeys. **10d done (2026-12-26), committed (`f6cbd78`) and pushed; CI passed:** the written interview round. For each applicant the team prepares questions, by hand or from AI drafts about lines of the resume, skills it doesn't show and duties of the job; a person checks and adds each one. The candidate answers one question at a time and can't go back, and the page receives only the question they are on. The same drafting works for the question bank by topic, kind and level, with a warning when the model doesn't agree with its own answer key. One new table, 10 routes, 2 AI service endpoints. 212 backend tests, 207 Python tests, 64 Vitest tests, 13 Playwright journeys (new: prepare an interview and take it). **10e done (2026-12-27), committed (`0ec3bc1`) and pushed; CI passed:** the camera and stricter rules, which the user asked for. A monitored round can need the camera (on by default for new rounds, off for existing ones until edited, and it can be left out for one candidate). The candidate turns it on before the timer starts. During the test, the questions are covered when the camera is off, when a phone seems to be in view, and after leaving the page until they confirm they are back. Copying, cutting, pasting, dragging text, printing and saving the page are blocked everywhere, in their own answers too. The picture is looked at in the candidate's browser and never sent or saved; the team gets facts such as "A phone seemed to be in view". One migration (two columns), no new routes. 215 backend tests, 207 Python tests, 71 Vitest tests, 13 Playwright journeys (the assessment one now covers the camera) |
| 11 Rounds drafted from a job | ✅ Done (2026-12-27), committed (`68f7ce4`, with a test fix in `9d68a0d`) and pushed; CI passed. Publishing a job drafts a technical round on its required skills and an interview on its duties, in the background. The question bank's own questions are used first, and the model writes the rest. Each answer in the technical round is compared with official documentation (119 fixed pages of 23 sources) and labelled as found there, not found or not looked up; a contradicted one is replaced. The recruiter edits or removes questions and approves each round once; new questions then go into the bank. A round can also be drafted from the job's assessment page. One migration, 5 routes, 1 new AI service endpoint. 229 backend tests, 244 Python tests, 79 Vitest tests, 13 Playwright journeys passing, and a run in the browser with the real local model: 7 of 8 technical and 5 of 5 interview questions in about 90 seconds. **Tried with a real Gemini key (2026-12-27):** `gemini-3.8-flash` was overloaded, so a backup model was added that takes over by itself. The backup, `gemini-3.5-flash-lite`, gave the right answer in 12 of 12 choice questions (31 seconds; `llama3.2` in the same test: 10 of 12 in 141 seconds, and the checks dropped the other two), and wrote 11 of 11 questions of a round for a made-up job. The answers were read by hand; it is a small sample. 248 Python tests with the new ones |

Changes from the original plan:
- The blueprint's `jobs` table is named **`job_postings`** (model `JobPosting`) because Laravel's queue already uses `jobs`. The API path is still `/api/v1/jobs`.
- `job_requirements` has no `importance` column yet; required vs preferred is enough for scoring v1.
- The 5-page limit is enforced when the AI service reads the PDF (Phase 3/4), not at upload.
- Backend tests use **PHPUnit** (Laravel 12's default), not Pest.
- **Laravel Pint was removed** from dev dependencies because its download kept stalling on this network. Re-add later with `composer require --dev laravel/pint`.
- **Scoring v1 additions** (Phase 3, see §6): listed-only skills get half credit; implied skills (PostgreSQL → SQL) count; either/or requirements ("Django or FastAPI") count once; unrecognised requirements are searched word for word and marked `unclear` instead of `missing`.
- `resume_sections.section_type` also takes `header`, `achievements` and `other` (Phase 3).
- **Either/or groups need no Laravel column** (Phase 4). `/match` now reads them from the job description when `alternatives` is omitted, and keeps only groups whose skills the job lists. So "Django or FastAPI" in a description works for recruiter postings without extra UI.
- **Phase 4 privacy choices:**
  - The resume header (name, contact lines) is stored but never sent to `/match`.
  - Deleting a resume or a job target deletes the analyses that quote it.
  - Replacing a resume file drops the corrections made to the old file.
- **Skill corrections:** the candidate hides a found skill instead of deleting it, so its evidence comes back if they restore it. Skills they add have no evidence, so they count as listed only (half credit).
- **Phase 5 design choices:**
  - An application is a snapshot. It holds a copy of the resume file and the exact `/match` request (`analysis_runs.input`), so replacing or deleting resumes, or editing the job, never changes what the hiring team reviews. `analysis_runs.resume_id` became nullable for these; a candidate's own analyses still set it and still disappear with the resume.
  - The estimate made for an application belongs to the application. It isn't in the candidate's analysis history and can't be deleted there. The candidate can read it on the application page (the same view the team has).
  - Stages: `applied → reviewing → interview → offer`, plus `rejected` (the candidate sees "Not moving forward") and `withdrawn` (candidate only, final). The recruiter can move between any of the first five; every change is logged in `application_events` with who made it. Nothing moves automatically.
  - The blueprint's `PATCH /applications/{id}/status` takes `{"stage": ..., "note": optional}`; the column is `stage`.
  - Notes are internal and append-only (no edit or delete). Candidates never see notes or team members' names.
  - Recruiter lists show skill coverage (an either/or requirement counts once), not the score, and sort only by date applied.
  - One application per candidate per job; a withdrawn application can't be reopened by re-applying.
- **Fixed in Phase 5:** "View PDF" links had `rel="noreferrer"`, so the browser sent no Referer, Sanctum treated the request as signed out, and Laravel tried to redirect to a missing `login` route (500). The links now send a same-origin Referer, and signed-out API requests always get a JSON 401.
- **Phase 6 design choices:**
  - **Provider:** you hadn't picked one, so the working default is Ollama with `llama3.2` (already on this laptop: free, private, offline). The Claude API is a one-line switch (`AI_LLM_PROVIDER=anthropic`) behind the same interface. Both are off by default.
  - **The model only words things.** Facts go in with ids (`L1`, `Q1`, `R1`) that the JSON schema forces it to point at; the code fills in the real text. Rewrites that change a number or a skill are dropped. In real runs `llama3.2` twice misstated the evidence in a free-text recruiter paragraph (it called evidenced skills missing, then "limited"). So **the recruiter overview is now computed from the analysis**, and the model writes only short sentences, each checked and removed if it judges or contradicts the data.
  - **Recruiter summary is a reading aid:** no score, ranking or advice; candidates never see it. Practice sets and suggestions belong to the candidate; suggestions quote the resume, so they go with their analysis.
  - Interview practice is offered from any finished analysis, and on an application once it reaches the Interview stage.
  - The queue worker's timeout went from 90 to 250 s (job timeout 240 s, `retry_after` 300 s) because a local model can take minutes.
  - **Header change:** with a seventh candidate menu item ("Practice"), "Sign out" wrapped at desktop widths. The name text next to the avatar was removed; the avatar keeps the name as its accessible label and tooltip.
- **Phase 7 design choices:**
  - **Activity log, not a data copy.** `audit_logs` records who did what to which record, with ids, sizes and lengths, never content: no note text, file names, typed emails or passwords. Rows can't be updated, and `model:prune` removes them after `AUDIT_RETENTION_DAYS` (90). Writing an entry never blocks the action: if it fails, the action goes ahead and the error is logged.
  - **The admin area is for running the system.** It has health, accounts (suspend/reactivate) and the activity log. Admins don't see resumes, analyses or notes. Admin accounts can't be suspended from it, and nobody can suspend themselves.
  - **Suspension ends the session on its next request, with the reason** (`EnsureActiveAccount`, 401 "This account is suspended."). Deleting session rows was tried first, but then the browser only got a plain 401 and the sign-in page couldn't say why. A test fails if any signed-in route other than sign-out skips the check.
  - **Rate limits:** a baseline on every route; changes and anything that calls the AI service have tighter limits of their own. A coverage test fails if a new route has neither.
  - **Docker:** six services (nginx + built app, Laravel API, worker, scheduler, AI service, MariaDB, plus optional `ollama`), with only nginx publishing a port. PHP 8.4 in the image, because 8.2 leaves security support at the end of 2026; CI tests both. The build context is the repo root, so a root `.dockerignore` keeps `.env` files, uploaded resumes and dev caches out of images. Untested here; see `infrastructure/README.md` for what was checked without Docker.
  - **CSP checked without Docker.** `npm run preview:prod` serves the built app with the exact headers from `infrastructure/frontend/security-headers.conf`, and the Playwright journeys fail on any policy violation. CI runs the journeys this way.
- **Fixed in Phase 7:**
  - `backend/routes/api.php` started with four spaces before `<?php`, so every API response began with 4 stray bytes. That broke 204 responses and resume PDFs through the Vite proxy (the E2E tests found it). A unit test now checks that every PHP file starts with `<?php`.
  - CORS answered `Access-Control-Allow-Origin: *`; it now allows only `FRONTEND_URL`.
- **Phase 8 design choices:**
  - **Demo data has its own database.** Screenshots and the video come from `hiresense_demo`, never the dev database, which holds real test accounts. `hiresense:demo-data` adds to whatever database `.env` points at, so it refuses to run unless `HIRESENSE_DEMO_DATA=true` (off in Docker and in the production overlay). The seeder (three demo logins, one organization, three jobs) uses no model factories, so it doesn't need Faker and also works in the production image.
  - **The first admin on a real server** comes from `php artisan hiresense:create-admin` (asks for a password, or generates one if left empty). It is logged in the activity log as done from the command line.
  - **Demo AI writing can be retried.** A local model sometimes gives output the fact check rejects. The command then warns, keeps everything else, and a second `--with-ai` run writes only what is missing.
  - **HTTPS:** `infrastructure/docker-compose.prod.yml` adds Caddy in front of nginx for certificates and HSTS, turns on secure cookies, and makes nginx pass on the real visitor address and `https`, so Laravel builds correct links and rate-limits per visitor.
  - **Pages download per area** (sign-in, candidate, recruiter, admin; `frontend/src/routes/`). The landing page no longer carries the whole app. A page opened by its address shows a placeholder in the page area; a tab opened before a new release, whose files are gone, gets a "HireSense has been updated" screen with a reload button instead of a crash. three.js (about 550 kB) is the one file over Vite's 500 kB warning, so the limit is 600 kB with a note.
- **Fixed in Phase 8:**
  - **PDF bullets:** pdfplumber returns Helvetica's "•" as `(cid:127)`. It was turned into a space, so a role line merged into its first bullet and the AI rewrite of that bullet dropped the dates. A leading unknown glyph now counts as a bullet. On the demo resume, the estimate for the Python job went from 91 to 93.
  - **The header blur was missing in the production build:** the CSS minifier keeps only the last of `backdrop-filter` and `-webkit-backdrop-filter`, and Chrome and Edge ignore the prefixed one. The prefixed one now comes first, and a journey checks the blur.
  - **Signing in didn't return you to the page you asked for:** after sign-in, the guard on the sign-in page also redirected to the dashboard and overrode the form's redirect. The guard now redirects only users who were already signed in when the page opened. Two journeys check the return: a signed-out link to an application, and signing back in after a suspension.
- **Phase 9 design choices:**
  - **Email is optional to sign in.** An unconfirmed account works fully; a banner (dismissable for the browser session) and the Account page ask the person to confirm. Admins see "Email not confirmed" on the accounts list. Blocking sign-in on a demo without a mail server would lock everyone out.
  - **Links in emails open the React app** (`/reset-password`, `/verify-email`), which calls the API. The confirmation link is a relative signed URL (`signed:relative`), so it survives the frontend and API being on different addresses.
  - **A new password signs out every other browser**: other session rows are deleted and the remember-me token is rotated; the browser where it was changed stays signed in. A reset does the same and then asks the person to sign in.
  - **Deleting an account is immediate, not a request.** It asks for the password and a tick, and lists first what goes and what stays. Everything the person owns goes (resumes and files, analyses, applications with their resume copies, AI writing). A recruiter's jobs move to a colleague, who becomes owner if needed; the last recruiter takes the organisation, its jobs and their applications with them. Notes written for a team stay without the author's name; activity-log entries stay until pruned, with `user_id` emptied and the role kept. The only admin is refused.
  - **Download my data** is JSON plus the PDFs, with a README that says what is left out and why: a hiring team's notes and summaries about a candidate, and applicants' resumes for a recruiter.
  - **Changing an email address isn't possible yet.** It needs a confirm-the-new-address flow; the Account page says so.
  - **Privacy page claims were checked against the code** (the resume header is never sent to matching or AI writing; each delete route exists). It names a contact only when `HIRESENSE_PRIVACY_CONTACT` is set.
- **Fixed in Phase 9:**
  - **A deleted account came back.** `Auth::logout()` saves a new remember token on the user, and saving a deleted model inserts it again. Deleting now uses `logoutCurrentDevice()`.
  - **The deletion was missing from the activity log.** `auth:sanctum` had made its guard the default, and it still held the deleted user, so the log entry pointed at a missing account and its insert failed (quietly, by design). `Auth::forgetUser()` now runs first.
  - **Two password fields shared one id** on the Account page, so the label "Your password" pointed at "New password" (a journey found it). Each field now has its own id.
  - Entries from deleted accounts showed as "System" in the admin activity log; they now say "Deleted account (role)".
- **Phase 10 design choices** (agreed 2026-12-24; not in the blueprint):
  - **People decide.** Results never move an application, and a pass mark is only a guide shown next to the marks. Rounds are listed in order, but the team chooses whom to invite to each one.
  - **The interview round is a timed written interview**: questions from the resume and the job, approved by the recruiter, answered one at a time (10d). No video calls. Integrity monitoring (10b) records browser facts (leaving full screen, switching tabs, pasting) and reports them as facts for a person to weigh, never as a "cheating" label.
  - **Code is read, not run.** It is marked against the recruiter's key points, by the team, with suggestions from the AI if they ask for them (10c). Running candidates' code needs a sandbox server and can come later.
  - **The server keeps time.** The deadline is set when the candidate presses Start; answers arriving more than 15 seconds after it are refused and the attempt is submitted with what was saved. The page counts down against the server's clock (`meta.server_now`), not the device's.
  - **Each attempt keeps its own paper.** The questions, options and order a candidate got are copied into the attempt, so editing or deleting bank questions, or changing the round, never changes an attempt in progress or one already marked.
  - **Candidates never see the key or marks**, on the page or in the API. "Download my data" includes their questions and answers, but not the key or marks (they're the team's records, and the README says so).
  - **Monitoring is honest about its limits.** A website can't block a screenshot, a phone or a second computer, and the facts come from the candidate's own browser, so they can be missing. The report says so, never changes marks, and keeps no pasted text, only its length. Candidates read what is recorded before they start.
  - **The camera, changed on 2026-12-27.** The first decision was no camera, because face images are sensitive data and a camera can't stop every photo. The user then asked for one, so 10e uses it in a way that keeps the reason for the first decision: a small object finder runs in the candidate's own browser, and no picture, face data or video leaves it. It looks for a phone, a second person, or nobody; it doesn't recognise anyone.
  - **What the camera check can and can't do.** On 120 labelled photos the model wasn't trained on (COCO's validation set), at the level the page uses it found 19 of 25 phones that were large in the picture, and saw a phone in 2 of 75 photos without one. Small or half-hidden phones are often missed, and a phone behind the camera can't be seen at all. So a phone covers the questions, but never ends a test, and "It isn't a phone: go on" is always there (and recorded). These are stock photos, not webcam pictures from tests; that hasn't been measured.
  - **If the check can't load, the test still works.** After 45 seconds the candidate can start without it, and the team sees that the picture wasn't checked. If the camera itself won't start, the timer can't be started; the team can invite them again without the camera.
  - **The object finder is YOLOX-Tiny (Apache-2.0) on ONNX Runtime Web (MIT).** The first choice, Google's MediaPipe, was dropped because it sends usage data to Google with no way to turn that off. The download is about 24 MB, once, during the camera check. The Content-Security-Policy got `'wasm-unsafe-eval'`, which lets the site's own WebAssembly run and nothing else.
  - **Monitoring can be turned off for one candidate** (for example, someone using a screen reader), but not turned on for one if the round has it off. Rounds made before 10b stay unmonitored until edited.
  - **A retest is the team's decision.** The candidate can't start one, a reason is required, and only the team sees it. The candidate is told it is a retest and that both tries are kept. It draws questions they haven't had first, as far as the round has them; a round that gives everyone all its questions repeats them, and the form says so.
  - **The AI suggests, a person marks.** The model never writes a number: it gives a verdict per key point and points at the part of the answer that shows it, and code turns that into marks. A credit with nothing to show for it, a note that contradicts its verdict, or a "not covered" when the answer has the key point's own words becomes "check by hand" with no marks. Accepting a suggestion is one click per answer; there is no "accept all", so each one is looked at.
  - **The same answer gets the same suggestion.** Marking runs without randomness on a local model. At the usual setting, one answer got 3, 1.5 and 1 of 5 in three runs.
  - **The small local model is not a reliable marker, and the page says so.** On 12 fresh fictional answers whose fair marks were set beforehand, `llama3.2` was 6 marks off out of 26, mostly too strict with right answers in other words. (On the 13 answers used while building it: 2.5 off out of 43.) It can also credit code for something it doesn't do. Asking for the evidence first, or for one key point at a time, wasn't clearly better (8 and 5 off on the same 12). A larger model should do better, but that hasn't been measured.
  - **An unsettled point makes the suggestion a range** ("0.5 to 1.5 of 2") with no one-click button, so nobody accepts a low mark just because the model was unsure.
  - **The model isn't told who the candidate is or what monitoring recorded**, for suggestions or the summary.
  - **Where marks were lost is written by code.** Asked to write it, the local model said an answer lacked something it had. The summary has no hire verdict, isn't compared with other candidates, and says when marks have changed since it was written.
  - **An interview belongs to one applicant.** The round holds the title, time and any questions everyone gets; the rest is prepared per applicant, up to 15 questions, written answers only. An invitation takes a copy of the list, so later changes count only for the next invitation or a retest.
  - **One question at a time is kept by the server.** The page gets only the current question, an answer to an earlier one is refused, and going on can't be undone. The candidate reads this before starting, and is asked once when an answer is blank.
  - **Drafts reach nobody by themselves.** "Check and add" opens the normal question form, filled in. Code chooses what each interview question is about and shows it next to the question; the model only writes the wording. Dropped by code: questions about private life, a number or skill the resume line doesn't have, claims about the company, and telling the candidate what their resume lacks.
  - **Vague key points are replaced.** The local model likes "Describes the process", which two people would mark differently. Those are removed, and the guide is filled up to three points with standard ones written by a person.
  - **The local model's test questions need a careful reader.** In the last measurement (3 new topics, 12 single-choice drafts from `llama3.2`), 7 were usable and 5 had a wrong key or made no sense. Asked again without the key, the model disagreed with 2 of those 5 and with none of the good ones, so the page says that agreement isn't proof. Interview drafts did better: 9 of 10 were written, about the right line or skill, though often general. A larger model hasn't been measured.
  - Marking is out of the question's marks in steps of 0.5; blank answers get 0; choice answers get full marks only for exactly the right options.
- **Phase 11 design choices** (agreed 2026-12-27; the user asked for rounds that prepare themselves from a published job, with questions and answers from AI and the web):
  - **Automatic up to the last step.** Publishing a job drafts a technical round and an interview. A person still reads them and approves each round once, because a wrong answer key costs a good candidate marks.
  - **Questions are written, not copied.** Questions on websites may be under copyright, and candidates can find the same pages. The web is used to check answers.
  - **Gemini writes, but only from the job.** The user chose Google's Gemini. On its free plan Google may read what it is sent, so the two endpoints that use it take a job's title, skills and duties, or a typed topic, and nothing else. Resumes and test answers stay with the main model. Without a key, the main model writes the questions too. Google's newest model can be overloaded, so a smaller Gemini model takes over when it is.
  - **Google Search isn't used.** Google's search service for apps is closed to new customers and ends on 2027-01-01. Search inside Gemini needs a billing account, and its terms don't allow keeping the results or showing them to others. Stack Overflow and Wikipedia refuse automated reading. So answers are compared with 119 fixed pages of official documentation, and no question is sent to a website.
  - **The model's "yes, the page says so" isn't trusted.** The local model claimed support for 9 of 12 answers, often with a quote about something else. Code now needs the quote to be on the page, to be about the same thing, and to match the right option better than the others. In the next trial, 1 of 11 answers kept that label. The rest say "check it yourself".
  - **The interview from the job is the same for everyone.** Questions about one applicant's own resume are still prepared on their page (10d), with the main model.
  - **No aptitude rounds.** Nothing in a job says what to ask; the 19 sample questions cover those.
  - **A new draft replaces the one before it** and is told what that one asked. Editing a drafted question removes its checks, because they were about the old wording.
- **Fixed in Phase 10a:** an answer could be saved just after the attempt was submitted (two requests at once); saving now locks the attempt and checks again. The scheduler's sweep of expired attempts paged through rows it was changing, so it skipped some; it now goes by id. When the page submits at the deadline, that counts as the time running out, not the candidate submitting.
- **Fixed in Phase 10d:** opening finished interview drafts crashed the page, because the API sent `null` where the page expected a list; a run in the browser with the real model found it, and a backend test now covers it. For a moment after adding a draft it was offered again, so it could be added twice; the page now remembers it at once.
- **Fixed in Phase 11:** the assessment page opened from the publish message a moment before the drafts existed, and never looked again; it now keeps looking for two minutes after publishing. One interview question had nothing to do with the duty it was labelled with; a question must now share a telling word with its duty. The AI service remembered its model by the address of a settings object, which Python can use again for another one; it now compares the object itself.
- **Fixed after Phase 5 (skill review):** the "Not right" button was unclear, and after a skill was hidden the panel jumped to the next skill, so clicking again in the same spot hid skill after skill (a real user hid 16 correct skills, including all 12 with evidence). Now: the button says "Leave out of matching" with a line on when to use it; the panel stays on that skill and offers "Put it back" in the same spot; the page updates from the server's reply right away; the group is "Left out by you" with "Put them all back" (`POST /resumes/{id}/skills/restore`).

---

## 1. Review of the idea

**Verdict: strong portfolio project. Build it, but narrower and in a strict order.**

What is good about it:
- It solves a real, easy-to-explain problem (resume vs. job fit) for two user types.
- It shows four separate skills: Laravel backend, Python/AI service, React frontend, and service-to-service integration.
- The "explainable, evidence-based, human decides" approach sets it apart from the usual "ATS score" clones, and it is safer to talk about in interviews.

Changes I recommend to the blueprint:

| # | Change | Why |
|---|--------|-----|
| 1 | **Core loop first, nothing else**: auth → job description → resume upload → parse → explainable match report. | Three codebases is a lot for one person. A finished core loop is worth more than ten half-built modules. |
| 2 | **Matching is deterministic; the LLM is added later and is optional.** The app must work fully with no API key. | Cheaper and testable, and the demo can't break because of an LLM outage. The LLM only writes explanations, suggestions and interview questions. |
| 3 | **Use scikit-learn for a real purpose**: TF-IDF similarity between job responsibilities and resume experience/project bullets (the 20% "relevant experience" signal). | The blueprint lists scikit-learn in the stack but gives it no job. This gives it one you can explain honestly. |
| 4 | **Skill taxonomy is the heart of the system**: one `skills.json` (canonical name, category, aliases) used by both Python and the Laravel seeder. | Matching quality depends on it more than on any model. |
| 5 | **Use `pdfplumber` (MIT licence) for PDF text, not PyMuPDF (AGPL).** No OCR in v1. | Avoids licence problems; OCR is a later phase in the blueprint anyway. |
| 6 | **Admin module becomes minimal** (seeded admin user, users list, audit log view). | The blueprint's admin journey (retention config, service health dashboards) is out of proportion for an MVP. |
| 7 | **No Docker/Redis needed to start.** Use XAMPP MariaDB, Laravel's `database` queue driver, and a private local disk. Add Docker in the hardening phase. | Neither is installed; this removes setup friction now. |

## 2. This machine (checked 2026-12-21)

| Tool | Status | Action |
|------|--------|--------|
| PHP | 8.2.12 in `C:\xampp\php`, **not on PATH**; `zip`, `intl`, `sodium` extensions off | Add to PATH, enable `zip` + `intl` in `php.ini` |
| Composer | **missing** | Install (Composer-Setup.exe, point it at `C:\xampp\php\php.exe`) |
| MySQL | MariaDB 10.4 in `C:\xampp\mysql`, not on PATH | Start from XAMPP control panel; create DB `hiresense` |
| Node / npm | v26.13.1 | OK |
| Python | 3.12.10 | OK — use a venv in `ai-service/` |
| Git | 2.56 | OK — `git init` the project |
| Docker, Redis | missing | Not needed until Phase 7 |

PHP 8.2 limits us to **Laravel 12** (newer Laravel needs PHP 8.3+). That is fine for this project. Upgrade PHP later if you want the newest Laravel.

## 3. Technical decisions

| Area | Decision |
|------|----------|
| Repo | Monorepo in this folder: `backend/`, `frontend/`, `ai-service/`, `docs/`, `infrastructure/` |
| Backend | Laravel 12 REST API, `/api/v1/...`, Sanctum **SPA cookie auth** (no tokens in localStorage), Policies for ownership, Form Requests for validation, API Resources for responses |
| Roles | `candidate`, `recruiter`, `admin`: a `role` column plus Policies/Gates (no package needed) |
| Frontend | Vite + React + TypeScript, React Router, TanStack Query, Tailwind CSS, react-hook-form + zod. Vite dev proxy to Laravel so cookies stay same-origin |
| AI service | FastAPI + Pydantic v2, `pdfplumber`, scikit-learn, pytest. Bound to `127.0.0.1`, protected by a shared `X-Internal-Token` header and an `X-Correlation-ID` |
| File flow | Laravel stores the PDF on a private disk (`storage/app/private`) and sends the bytes to FastAPI as multipart. Python never touches Laravel's disk |
| Async | Laravel `database` queue + `php artisan queue:work`. Frontend polls `GET /analyses/{id}` |
| LLM | Behind one `LLMProvider` interface in Python, used only for AI writing (Phase 6), never for matching. `AI_LLM_PROVIDER` is `none`, `ollama` or `anthropic`; off by default, and the features hide cleanly when off |
| Tests | Laravel: PHPUnit feature + unit tests. Python: pytest + labelled evaluation set. Frontend: Vitest. E2E: Playwright (Phase 7) |
| API docs | FastAPI gives OpenAPI for free; Laravel via `dedoc/scramble` (auto-generated OpenAPI) |

## 4. Repository layout

```
Laraver Resume Paraser/            (repo root; rename to hiresense-ai later if you like)
├── backend/          Laravel 12 API
├── frontend/         React + TS (Vite)
├── ai-service/       FastAPI
│   ├── app/          routers, parsing/, matching/, llm/, schemas.py
│   ├── data/skills.json      ← single source of skill taxonomy
│   └── tests/        unit tests + eval/ (sample resumes, JDs, expected labels)
├── docs/             architecture diagram, ERD, decisions, API notes
├── infrastructure/   Docker Compose, Dockerfiles, nginx and Apache config (Phase 7)
├── .github/workflows/ci.yml   CI (Phase 7)
├── PLAN.md
└── README.md
```

## 5. Build phases

Each phase ends with something you can run and show. **Phases 0–4 = first milestone (the core loop).** Stop and polish there before moving on.

### Phase 0 — Setup
- Install Composer, fix PHP PATH and extensions, start MariaDB, create `hiresense` DB.
- `git init`, `.gitignore`, `.env.example` files, README skeleton.
- Write `docs/mvp-scope.md`: user stories and acceptance criteria for the core loop.
- **Done when:** `php -v`, `composer -V`, `npm -v`, `python -V` all work from a fresh terminal.

### Phase 1 — Foundation
- Laravel 12 API project, Sanctum SPA auth: register (choose candidate/recruiter), login, logout, `GET /me`.
- Migrations: `users`, `organizations`, `organization_members`, `candidate_profiles`.
- React shell: login/register pages, protected routes, separate candidate and recruiter dashboards (empty).
- Seeders: demo admin, candidate, recruiter.
- **Done when:** a candidate and a recruiter can each log in and land on their own dashboard; feature tests cover auth and role checks.

### Phase 2 — Jobs & resumes
- Migrations: `jobs`, `job_requirements`, `skills`, `skill_aliases`, `resumes`, `resume_sections`.
- Recruiter: create / edit / publish / close jobs (list required and preferred skills).
- Candidate: upload PDF (content-type checked, max 5 MB), list, delete, replace. Private storage, download only through an authorized route.
- Candidate can also paste a job description that has no posting (a "personal job target").
- **Done when:** recruiter publishes a job, candidate uploads a resume, and another candidate cannot access it (IDOR test).

### Phase 3 — AI service (core)
- FastAPI skeleton: `GET /health`, token middleware, correlation ID, payload/page limits.
- `skills.json`: about 250 skills with aliases (e.g. `JS → JavaScript`, `Postgres → PostgreSQL`), matcher safe for `C++`, `C#`, `.NET`, `Node.js`.
- `POST /internal/v1/parse-resume`: pdfplumber text with page numbers → normalize → section detection (heading rules) → skills with evidence snippet + section + page.
- `POST /internal/v1/parse-job`: title, required vs preferred (cue phrases like "must", "required", "nice to have", "bonus"), years of experience, responsibilities.
- `POST /internal/v1/match`: scoring v1 (§6), evidence for every matched skill, "not found / unclear" list, breakdown, `score_version`.
- Evaluation set: 5–8 fictional resumes + 3–4 JDs with hand-labelled skills; a script reports extraction precision/recall.
- **Done when:** pytest is green and the eval script prints precision/recall for the sample set.

### Phase 4 — Integration (end of first milestone)
- Migrations: `analysis_runs`, `analysis_findings`, `candidate_skills`.
- Upload triggers a queued `ParseResume` job → Python → stores sections + skills → candidate reviews and **corrects** extracted skills.
- `POST /analyses` queues `RunAnalysis` → Python `/match` → stores run + findings. Timeouts, retries with backoff, `failed` status with a readable message.
- Analysis report UI: score shown as an estimate with its breakdown, matched skills with evidence quotes, missing/unclear skills, "how this score is calculated" panel, history of past runs.
- **Done when:** the full core loop works in the browser, and stopping the Python service shows a clean failure instead of a crash.

### Phase 5 — Recruitment workflow
- `applications`, `application_notes`. Candidate applies with a chosen resume; status timeline.
- Recruiter: applicant list per job (filter by stage), open resume + analysis, add notes, move stage (`applied → reviewing → interview → offer / rejected`).
- Policies: recruiters see only applications for their organization's jobs.
- **Done when:** the blueprint's demo scenario (§19) works end to end without the interview step.

### Phase 6 — LLM features (optional: a local model or an API key)
- `LLMProvider` interface, JSON-schema-validated output, one retry on malformed output, redact email/phone before sending, record model + prompt version.
- Interview questions (technical / behavioural / scenario) → `interview_questions`, saved practice sets.
- Resume improvement suggestions that keep the facts unchanged; recruiter summary that cites evidence and marks uncertainty.
- Prompt-injection test: a resume containing "ignore previous instructions…" must not change the output.
- **Done when:** the features work with a key and are hidden or disabled cleanly without one.

### Phase 7 — Hardening
- Rate limits (login, upload, analysis, LLM), `audit_logs` + minimal admin screens.
- Docker Compose (mysql, backend, worker, ai-service, frontend), GitHub Actions CI (Pest, pytest, Vitest, lint).
- Playwright E2E for the candidate and recruiter journeys.

### Phase 8 — Release
- Fictional demo data + seeders, OpenAPI docs, architecture diagram + ERD in `docs/`, screenshots, short demo video, deployment.

### Phase 9 — Ready for real users
- Forgot password by email, change password, email confirmation, download my data, delete my account, a privacy page. Built and tested locally with emails written to a log; a real server needs SMTP settings ([docs/deployment.md](docs/deployment.md#email)).

### Phase 10 — Online assessments
- **10a ✅** Question bank, rounds per job, invitations, the timed test page with autosave, automatic marking of choice questions, results and marking for the team.
- **10b ✅** Integrity monitoring: full screen, tab switches and lost focus, copy/paste/right-click blocked, sudden text noticed, a second screen detected, one window at a time, a watermark, shuffled order. An integrity report for the team, shown as facts. The candidate is told beforehand what is recorded; extra time and relaxed rules can be given per candidate.
- **10c ✅** Suggested marks for written and code answers against key points (the AI quotes the answer as evidence, code adds up the marks, a person accepts or changes each one), and a summary of an attempt with no hire verdict and no ranking.
- **10d ✅** The written interview round: questions prepared for each applicant, by hand or from AI drafts about the resume and the job, checked by the recruiter and answered one at a time. AI-drafted questions for the bank moved here from 10c, since both need the same drafting and approval steps.
- **10e ✅** The camera on during a monitored test, checked in the candidate's own browser for a phone, a second person or nobody; the questions covered while the camera is off, a phone is in view or they have left the page; copying, pasting and printing blocked in their own answers too. Facts for the team, no pictures.

### Phase 11 — Rounds drafted from a job
- **11 ✅** When a job is published, a technical round on its required skills and an interview on its duties are drafted, using the question bank first. Gemini writes the questions if there is a key, otherwise the main model. Answers are compared with official documentation. The team changes or removes questions and approves each round once.

## 6. Scoring method v1 (deterministic, explainable)

```
required  = matched_required  / total_required        (weight 0.50)
preferred = matched_preferred / total_preferred       (weight 0.20)
relevance = mean of top-3 TF-IDF cosine similarities between
            JD responsibilities and resume experience/project bullets,
            rescaled to 0–1                            (weight 0.20)
education = 1 / 0.5 / 0 only if the JD states an education or
            certification requirement                 (weight 0.10)

Weights of empty signals are spread across the others proportionally.
score = round(100 × weighted sum)   → shown as "estimated match", never pass/fail
```

- A skill counts as "matched" only with an evidence snippet. A skill found only in the Skills list (not in experience or projects) is marked **weakly evidenced** and gets half credit (`weak_credit = 0.5`).
- Implied skills count with the implying skill's evidence (`ai-service/data/implied_skills.json`). Either/or requirements count once, with the best member's credit. "Any of" certification requirements are met by one.
- Relevance "rescaled to 0–1" means `min(1, mean / 0.45)`. On the eval set, best-fit pairs score 0.30–0.41 and the rest score 0.24 or less.
- Weights live in `ai-service/app/matching/scoring.py` (`VERSIONS`) with a `score_version` stored on every run.
- Never used: name, photo, age, gender, address, or any other protected trait.

## 7. Database

Follow blueprint §10. Small additions:
- `job_postings` (blueprint's `jobs`): `created_by`, `experience_min_years`, `published_at`, `closed_at`.
- `skill_aliases`: `is_exact` for forms that only count with exact capitalisation (e.g. "Go", "React").
- `job_requirements`: `raw_text` (the original phrase from the JD).
- `analysis_runs`: `user_id`, `score`, `score_breakdown` (JSON), `error_message`, `completed_at`.
- `analysis_findings`: `section_type`, `page_reference`, `strength` (`strong` / `weak` / `missing`).
- Personal (non-posted) JDs: `jobs.organization_id` nullable + `owner_user_id`, `status = 'private'`.

## 8. Decisions needed from you before Phase 0

1. **LLM provider for Phase 6:** settled in Phase 6 as Ollama by default with the Claude API as a switch (see the Phase 6 design choices above). Change `AI_LLM_PROVIDER` if you prefer otherwise.
2. **PHP:** stay on XAMPP PHP 8.2 with Laravel 12 (recommended, no extra setup), or upgrade PHP first.
3. **Installing Composer and editing `php.ini`/PATH:** do it yourself or let me guide/run the commands.
4. **Folder name:** keep `Laraver Resume Paraser` as the repo root, or create `hiresense-ai/` inside it.

## 9. Out of scope for v1

DOCX resumes, OCR, multilingual parsing, SSO/MFA, email/calendar integration, job-board imports, team collaboration, billing, any automatic accept/reject or candidate ranking.
