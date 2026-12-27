# HTTP API

HireSense has two APIs:

| API | Who calls it | Reference |
|---|---|---|
| **Laravel** `/api/v1` | The React app (it is the only client) | [openapi/backend-api.json](openapi/backend-api.json), generated from the code by [Scramble](https://scramble.dedoc.co). Browse it at http://127.0.0.1:8000/docs/api while `APP_ENV=local` |
| **AI service** `/internal/v1` | Only Laravel's queue worker, with a shared token | [openapi/ai-service.json](openapi/ai-service.json), from FastAPI. Browse it at http://127.0.0.1:8001/docs. The contract in words: [ai-service.md](ai-service.md) |

Both JSON files are OpenAPI 3.1, so any OpenAPI tool can read them (Postman, Insomnia, Swagger UI, client generators).

## Signing in

The API uses **Sanctum's SPA authentication**: a session cookie plus a CSRF token, with no API tokens. Requests must come from the frontend's address (listed in `SANCTUM_STATEFUL_DOMAINS`), so in development go through Vite (`http://localhost:5173`), which forwards `/api` and `/sanctum` to Laravel.

```bash
BASE=http://localhost:5173

# 1. Get the CSRF cookie (XSRF-TOKEN) and a session cookie.
curl -s -c jar.txt -b jar.txt $BASE/sanctum/csrf-cookie

# 2. Sign in, sending the cookie's value back in a header (it is URL-encoded in the jar).
XSRF=$(python3 -c "import urllib.parse,sys; print(urllib.parse.unquote([l for l in open('jar.txt') if 'XSRF-TOKEN' in l][0].split()[-1]))")
curl -s -c jar.txt -b jar.txt $BASE/api/v1/auth/login \
  -H "X-XSRF-TOKEN: $XSRF" -H "Referer: $BASE/" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"candidate@hiresense.test","password":"password"}'

# 3. Every later request: the cookies and a Referer (or Origin) from the frontend.
curl -s -b jar.txt -H "Referer: $BASE/" -H "Accept: application/json" $BASE/api/v1/me
```

Without the `Referer`, Sanctum treats the request as coming from somewhere else and answers 401. Changes (`POST`, `PUT`, `PATCH`, `DELETE`) also need `X-XSRF-TOKEN`.

## Conventions

- **JSON in, JSON out.** Errors are always JSON, never an HTML page or a redirect.
- **One resource is `{"data": {...}}`.** Lists are paginated Laravel-style: `{"data": [...], "links": {...}, "meta": {"current_page", "per_page", "total", ...}}`; ask for a page with `?page=2`.
- **Times** are ISO 8601 with the server's offset, e.g. `2026-12-20T16:40:00+00:00`.
- **Slow work answers 202.** Reading a resume, calculating an estimate and AI writing run in the background. Poll the record (`GET /resumes/{id}`, `GET /analyses/{id}`, `GET /ai/generations/{id}`) until its status is `parsed`/`completed` or `failed`. A failed record has a message written for a person, not a stack trace.
- **Asking twice is safe.** Starting an analysis or AI writing that is already queued returns the one in progress (200) instead of starting another.
- **Timed assessments use the server's clock.** Responses about a running assessment include `meta.server_now`, and a page counts down against that, not the device's clock. After the deadline (plus 15 seconds for answers still on their way) saving an answer is refused with a 422 on `answer`, and the assessment is submitted with what was saved.
- **An interview round gives one question at a time.** `one_at_a_time` is true, `questions` holds only the current one, and `question_count` is the total. `POST /assessments/{id}/next` with the `position` you are leaving moves on for good; sending it twice moves on once. Saving an answer to an earlier question is refused.
- **A monitored assessment is answered in one window.** The page makes up a window id and sends it to `POST /assessments/{id}/open`; the last window to open may answer. Saving an answer or reporting events from any other window gets a 422 on `window`. Events say how long ago they happened (`ago_ms`), and the server sets the time. Camera events (`camera_off`, `phone_seen` and so on) are kept only when the assessment's `camera` is true. They are notes made by the candidate's browser; no endpoint takes a picture.

| Status | Means |
|---|---|
| 401 | Not signed in, or `{"message": "This account is suspended."}` (the session has just been ended) |
| 403 | Signed in with the wrong role for this route, or an email link that has expired or was changed |
| 404 | Doesn't exist, **or belongs to someone else**: the API never confirms that another person's record exists |
| 422 | `{"message", "errors": {"field": ["what to fix"]}}` |
| 429 | Over a rate limit: `{"message": "Too many requests. Wait a minute, then try again.", "retry_after": 42}` plus a `Retry-After` header. The limits are in the [README](../README.md#security-and-privacy) |

## What each role can call

| Area | Routes | Who |
|---|---|---|
| Signing in | `POST /auth/register`, `POST /auth/login`, `POST /auth/logout`, `GET /me` | Everyone (register picks candidate or recruiter; admins only come from `php artisan hiresense:create-admin`) |
| Email links | `POST /auth/forgot-password` (always the same answer, whether or not the address has an account), `POST /auth/reset-password` (`token`, `email`, new `password`; signs the account out everywhere), `POST /auth/email/verify/{id}/{hash}?expires=&signature=` (the signed link from the confirmation email; signs no one in) | Anyone with the link |
| Your account | `GET /account` (the account, and what deleting it would remove), `PATCH /account` (name), `PUT /account/password` (signs out other devices), `POST /account/email/verification-notification`, `GET /account/export` (a zip of everything kept for the account), `DELETE /account` (with `password`) | Signed in, any role |
| Privacy facts | `GET /site`: privacy contact, how long the activity log and sessions last, where AI writing runs, and who writes test questions if that is another provider | Everyone |
| Skills | `GET /skills?q=` (suggestions for skill inputs) | Signed in |
| Jobs | `GET /jobs`, `GET /jobs/{job}` | Candidates see published jobs; recruiters also their organization's drafts and closed jobs |
| Hiring | `POST /jobs`, `PUT /jobs/{job}`, `POST /jobs/{job}/publish`, `POST /jobs/{job}/close`, `DELETE /jobs/{job}` (drafts only), `GET /recruiter/jobs` | Recruiters, for their organization |
| Job targets | `GET`, `POST /job-targets`, `DELETE /job-targets/{job}`: job descriptions pasted from elsewhere, private to the candidate | Candidates |
| Resumes | `GET`, `POST /resumes`; `GET`, `DELETE /resumes/{id}`; `GET /resumes/{id}/file`; `POST /resumes/{id}/replace`; `POST /resumes/{id}/parse` (read again after a failure) | The candidate who owns it |
| Skill review | `POST /resumes/{id}/skills` (add), `PATCH`/`DELETE /resumes/{id}/skills/{skill}` (leave out, put back, remove), `POST /resumes/{id}/skills/restore` | The candidate who owns it |
| Estimates | `GET`, `POST /analyses`; `GET`, `DELETE /analyses/{id}` | Candidates, their own |
| Applying | `POST /jobs/{job}/applications`, `GET /applications`, `GET /applications/{id}`, `POST /applications/{id}/withdraw` | The candidate who applied |
| | `GET /applications/{id}/resume` (the copy that was sent), `POST /applications/{id}/analysis` (retry an estimate that failed) | The candidate who applied, or the job's hiring team |
| Reviewing | `GET /recruiter/jobs/{job}/applications?stage=&order=oldest\|newest`, `GET /recruiter/applications/{id}`, `PATCH /applications/{id}/status`, `POST /applications/{id}/notes` | The job's hiring team |
| AI writing | `POST /analyses/{id}/interview-questions`, `POST /analyses/{id}/suggestions`, `GET /analyses/{id}/ai`, `GET /interview-sets`, `PATCH`/`DELETE /ai/generations/{id}`, `PATCH /ai/generations/{id}/questions/{question}` | Candidates, their own |
| | `POST /recruiter/applications/{id}/summary`, `POST /recruiter/assessments/{id}/suggest-marks` (suggestions only: a mark is saved with the `marks` route below; a key point marked `unclear` scores 0 in the suggested total and needs a person), `POST /recruiter/assessments/{id}/summary` (once every answer has a mark), `POST /recruiter/applications/{id}/rounds/{round}/drafts` (`count`: interview questions to check) | The job's hiring team |
| | `GET`, `POST /recruiter/questions/drafts` (`topic`, `type`, `level`, `count`: questions to check for the bank), `PATCH /recruiter/drafts/{id}` (`index`, `dismissed`). To use a draft, send it to the normal create route with `draft_id` and `draft_index` | Recruiters, for their organization |
| | `GET`, `POST /recruiter/jobs/{job}/round-drafts` (`type`: `technical` or `interview`, `count`, `level`: a whole round to check, written in parts), `PUT /recruiter/round-drafts/{id}/questions/{index}`, `POST /recruiter/round-drafts/{id}/approve` (`title`, `duration_minutes`, `monitored`, `camera`: adds the round, once), `DELETE /recruiter/round-drafts/{id}`. `PATCH /recruiter/drafts/{id}` takes a question out or puts it back | The job's hiring team |
| | `GET /ai/status` (is AI writing on and ready, and the same for the model that writes test questions), `GET /ai/generations/{id}` | Signed in; a generation only to whoever may see what it is about |
| Assessments | `GET`, `POST /recruiter/questions`, `PUT`/`DELETE /recruiter/questions/{id}`, `POST /recruiter/questions/samples` (adds the 19 sample questions); `GET`, `POST /recruiter/jobs/{job}/rounds`, `PUT /recruiter/jobs/{job}/rounds/order`, `PUT`/`DELETE /recruiter/rounds/{id}` | Recruiters, for their organization |
| | `GET`, `POST /recruiter/applications/{id}/assessments` (invite: `round_id`, `days`, `extra_minutes`, `monitored: false` to turn monitoring off for this candidate, `camera: false` to leave only the camera out, and `retest_reason`, needed once they have submitted this round: it adds a new try and keeps the earlier ones), `GET /recruiter/assessments/{id}` (answers, keys, marks and what monitoring recorded, once submitted), `DELETE /recruiter/assessments/{id}` (cancel, only before it starts), `PUT /recruiter/assessments/{id}/answers/{position}/marks` (`marks`, in steps of 0.5) | The job's hiring team |
| | `GET`, `POST /recruiter/applications/{id}/rounds/{round}/questions` (the questions prepared for one applicant's interview, written answers only), `PUT` the same path with `/order` (`ids`), `PUT`/`DELETE /recruiter/prepared-questions/{id}`. An invitation copies the list as it is at that moment | The job's hiring team |
| | `GET /assessments`, `GET /assessments/{id}`, `POST /assessments/{id}/start`, `PUT /assessments/{id}/answers/{position}` (`selected_options` or `text`, plus `window` when monitored), `POST /assessments/{id}/next` (`position`, interview rounds only), `POST /assessments/{id}/submit`; when monitored, `POST /assessments/{id}/open` (`window`) and `POST /assessments/{id}/events` (`window`, up to 50 `events`) | The invited candidate; never the answer key or the marks |
| Dashboards | `GET /candidate/dashboard`, `GET /recruiter/dashboard` | That role |
| Admin | `GET /admin/overview`, `GET /admin/users`, `PATCH /admin/users/{id}` (suspend or reactivate), `GET /admin/audit-logs` | Admins |

Paths are relative to `/api/v1`. Request and response bodies for each one are in the OpenAPI file.

## Keeping the references current

```powershell
cd backend;    php artisan scramble:export --path=../docs/openapi/backend-api.json
cd ai-service; .venv\Scripts\python scripts\export_openapi.py
cd backend;    php artisan hiresense:database-doc     # docs/database.md, after a migration
```
