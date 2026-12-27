# AI service (Phases 3–6)

The Python service in `ai-service/` reads resumes and job descriptions and explains how well they match. It can also have a language model write practice questions, resume wording suggestions and notes for the hiring team, and suggest marks for test answers ([AI writing](#ai-writing-phase-6)). Laravel is its only client. It has no database: Laravel stores everything it returns.

Run it: `cd ai-service; .venv\Scripts\python -m uvicorn app.main:app --host 127.0.0.1 --port 8001`. Interactive docs are at http://127.0.0.1:8001/docs.

## Trying it by hand

- **Readable report for any resume and job:**
  ```powershell
  cd ai-service
  .venv\Scripts\python scripts\try_match.py path\to\resume.pdf path\to\job.txt
  ```
  A `.txt` resume (like the ones in `eval/resumes/`) is turned into a PDF first. The script reads the token from `.env`, never prints it, and talks only to the local service.
- **In the browser:** open http://127.0.0.1:8001/docs and click **Authorize**. Paste the `AI_INTERNAL_TOKEN` value from `ai-service/.env`, then use **Try it out**. `parse-resume` takes a PDF upload, and `parse-job` takes `{"description": "..."}`.

## Calling it

| | |
|---|---|
| Auth | `X-Internal-Token: <AI_INTERNAL_TOKEN>` on every `/internal/v1/*` call. A missing or wrong token gets `401`. |
| Tracing | Send `X-Correlation-ID`; it is echoed back, or created if missing. The log records only method, path, status, time and correlation ID, never resume or job text. |
| Limits | A resume can be at most 5 MB and 5 pages. Any other JSON body can be at most 1 MB. A larger body gets `413` before it is read. |
| Errors | `{"detail": {"code": "...", "message": "..."}}`. `message` is safe to show the candidate. |

| Endpoint | Purpose |
|---|---|
| `GET /health` | Liveness check. No token needed. |
| `GET /internal/v1/ping` | Token check. |
| `POST /internal/v1/parse-resume` | multipart `file` (PDF) → sections, skills with evidence, education level. |
| `POST /internal/v1/parse-job` | `{title?, description}` → required and preferred skills, either/or groups, years, responsibilities, education. |
| `POST /internal/v1/match` | Parsed resume + job requirements → estimated match with breakdown and evidence. |
| `GET /internal/v1/llm/status` | Whether AI writing is switched on, which model, and whether it answers now. |
| `POST /internal/v1/llm/interview-questions` | Job + evidenced skills + gaps → 3 technical, 2 behavioural, 2 scenario questions. |
| `POST /internal/v1/llm/resume-suggestions` | Job + resume lines → up to 5 rewrites that keep the facts. |
| `POST /internal/v1/llm/recruiter-summary` | Job + findings with quotes → overview, strengths tied to quotes, gaps, questions to check. |
| `POST /internal/v1/llm/mark-answer` | One written or code answer + its marking guide → a verdict, a quote and suggested marks per key point. |
| `POST /internal/v1/llm/assessment-summary` | A marked test → overview, where marks were lost, what went well, questions to ask next. |
| `POST /internal/v1/llm/draft-interview` | Job + resume lines + gaps → 1–8 interview questions, each with what it is about and three key points. |
| `POST /internal/v1/llm/draft-questions` | Topic, kind and level → 1–5 questions, with an answer key or key points. With `verify: true`, answers that fail a check are left out and the rest say what the documentation shows. |
| `POST /internal/v1/llm/draft-job-interview` | A job's title, skills and duties → 1–8 interview questions that suit every applicant. |

### parse-resume

The response includes:
- `parser_version` and `taxonomy_version`, which Laravel should store with the result
- `page_count`
- `sections[]`: `type`, `heading`, `page`, `text`, and `items[]` (each with `text` and `page`)
- `skills[]`: `name`, `category`, `strength` (`strong`/`weak`), `mentions`, and `evidence[]` (each with `text`, `section`, `page`; up to 3 per skill)
- `education`: `highest_level` (`diploma` / `bachelor` / `master` / `phd` or null) and `certifications[]`
- `warnings[]`

Section `type` is one of: header, summary, experience, projects, education, skills, certifications, achievements, other. A "Personal details" section (date of birth, gender, marital status…) is **dropped** and the warning `personal_details_removed` is added.

Warnings: `no_sections` (no headings found), `personal_details_removed`, `unreadable_characters` (the PDF uses a font whose text can't be extracted).

`422` error codes: `not_pdf`, `encrypted`, `unreadable`, `too_many_pages`, `no_text` (scanned image; OCR is out of scope for v1). `413`: `too_large`.

### parse-job

The response has:
- `required_skills[]` and `preferred_skills[]`, each with `name` and `source` (the sentence the skill came from)
- `alternatives`: either/or groups, e.g. `[["Django", "FastAPI"]]`
- `experience_min_years`
- `responsibilities[]`
- `education_requirement`: `level`, `equivalent_experience_ok`, `certifications[]`, `certifications_any_of`, `text`

### match

Request:

```json
{
  "resume": {
    "skills": [{"name": "Python", "strength": "strong", "source": "extracted", "evidence": [{"text": "...", "section": "experience", "page": 1}]}],
    "sections": [{"type": "experience", "text": "one item per line", "page": 1}],
    "education": {"highest_level": "bachelor", "certifications": ["AWS Certified Developer - Associate"]}
  },
  "job": {
    "required_skills": ["Python", "Django", "FastAPI"],
    "preferred_skills": ["Redis"],
    "alternatives": [["Django", "FastAPI"]],
    "responsibilities": ["Design and build REST APIs"],
    "education_requirement": {"level": "bachelor", "equivalent_experience_ok": true},
    "description": "optional: anything omitted above is read from here"
  }
}
```

How the request fields work:
- Skills the candidate adds during review are sent with `"source": "candidate"`. If they have no evidence, they count as listed only (half credit).
- When `responsibilities` or `education_requirement` is omitted, it is read from `description`.
- When `alternatives` is omitted, either/or groups are read from `description`. Only groups whose skills all appear in the skill lists apply. Send `[]` to turn groups off.
- When both skill lists are empty, they are read from `description` too.

The response includes:
- `score`: 0–100, or null when nothing can be compared
- `score_label`: always "estimated match"
- `score_version` and `taxonomy_version`, which Laravel stores on the analysis run
- `breakdown[]`: four signals, each with `weight`, `applied_weight`, `included`, `value`, `points`, `max_points` and a plain-language `detail`
- `findings[]`: one per job skill, with:
  - `status`: matched, weak, missing or unclear
  - `recognized`
  - `via` (for implied skills)
  - `alternatives`
  - `evidence`
  - `note`
- `relevance_pairs[]`: the closest responsibility and resume-line pairs
- `notes[]`: always includes "never a pass or fail"

## How matching works (scoring v1)

| Signal | Weight | Value |
|---|---|---|
| Required skills | 0.50 | Credit ÷ number of required skills |
| Preferred skills | 0.20 | Credit ÷ number of preferred skills |
| Relevant experience | 0.20 | Mean of the 3 best TF-IDF similarities between responsibilities and experience/project lines. 0.45 counts as full. |
| Education | 0.10 | Level met = 1, lower level = 0.5, none = 0 (0.5 if equivalent experience is accepted). An "any of" certification requirement is met by one. |

A signal that doesn't apply (for example, no preferred skills) is left out, and its weight is spread over the others. `score = round(100 × weighted sum)`.

How each skill earns credit:
- **Full credit:** evidence from experience, projects or a certification. In a resume without headings, a full sentence also counts.
- **Half credit:** the skill is only listed (in the Skills section or summary), or the candidate added it without evidence.
- **Implied skills** count with the evidence of the skill that implies them. For example, "Wrote PostgreSQL reports" shows SQL and Relational Databases. The list is in `data/implied_skills.json`, and every entry has to be obvious to a recruiter. Skills the candidate added never imply others.
- **Either/or requirements** ("Django or FastAPI") count once, with the credit of the group's best skill. The missing alternative's note says another skill covers it.
- **Unrecognised requirements** (not in the taxonomy) are searched word for word. If the exact words aren't found, the requirement is marked `unclear` (worth checking by hand) instead of `missing`.

Never read: name, contact details, photo, age or birth date, gender, marital status, nationality, address, institution names, grades and graduation years. The parser reads only the degree level.

## Skill matcher

`data/skills.json` holds 284 skills with 650+ spellings, in version 2026.12.3. Laravel seeds the same file with `php artisan db:seed --class=SkillSeeder`. Bump `version` whenever skills or implications change, because analyses store it.

Matching rules:
- Aliases match case-insensitively.
- `exact` forms are names that are also ordinary words (Go, React, Spring, Excel, Oracle, C, R). They only count:
  - in a Skills section, or
  - next to another skill on the same line, or
  - right after "with/using/in" ("built with Maven"), and never before a number ("Spring 2023").
- Single letters also need list punctuation, or "or/and" joining them to another skill. So "Grade C" and "R&D" never count.
- Tech spellings are kept intact: "C" doesn't match inside C++ or C#, ".NET" doesn't match inside ASP.NET, "JS" doesn't match inside Node.js.
- The longest match wins.
- URLs and email addresses are masked first.
- A bracketed item after a skill is also tried with the skill's name in front, so "AWS (IAM, Lambda)" becomes AWS IAM and AWS Lambda.

## Evaluation

The `eval/` folder holds 7 fictional resumes and 4 fictional job descriptions. They were labelled by hand before the parser was run on them; the labelling policy and change log are in `eval/labels.json`. The script renders each resume to a real PDF, so the whole pipeline is measured.

```powershell
cd ai-service
.venv\Scripts\python eval\run_eval.py            # summary
.venv\Scripts\python eval\run_eval.py --details  # every miss and false hit
```

Results on 2026-12-22 (taxonomy 2026.12.3):

| Measure | Result |
|---|---|
| Resume skills (PDF → skills) | precision 0.993, recall 0.979 (141 correct, 1 false, 3 missed) |
| Strong/weak evidence correct | 1.000 |
| Education level correct | 7/7 resumes, 4/4 jobs |
| Job required skills | precision 1.000, recall 0.929 |
| Job preferred skills | precision 1.000, recall 1.000 |
| Either/or groups | precision 1.000, recall 1.000 |
| Years of experience | 4/4 |
| Best-fit resume ranked first | 4/4 jobs |

`tests/test_eval.py` fails if a change pushes these below fixed limits. The limits are precision and recall ≥ 0.95 for resumes, and required-skill recall ≥ 0.90 for jobs.

What it still misses:
- **Paraphrases:** "cleaned and merged survey exports" is not recognised as Data Cleaning, "responsive pages" as Responsive Web Design, or "unit and end-to-end tests" as Unit Testing. This is a dictionary matcher, not a language model.
- **Headline job titles count as skills:** "DevOps Engineer" in the header counts as DevOps, with half credit.
- **Relevance:** relevance is low when responsibilities are abstract ("Own infrastructure as code"), because TF-IDF only sees shared words. On the sample, best-fit pairs score 0.30–0.41 and other pairs score 0.24 or less. The DevOps job is the exception, at 0.09.
- **Limits of v1:** no OCR and no two-column layout handling.
- **Either/or groups:** only an explicit "or" creates a group. "React/Vue" is read as both skills.

## How Laravel uses it (Phases 4–5)

| Laravel | Calls | Stores |
|---|---|---|
| `App\Jobs\ParseResume`, queued on upload, replace and "Read again" | `parse-resume` | `resume_sections` (with `heading`), `candidate_skills` (`source` extracted, evidence JSON), and on `resumes`: `education_level`, `certifications`, `parse_warnings`, `parser_version`, `taxonomy_version` |
| `App\Jobs\RunAnalysis`, queued by `POST /api/v1/analyses` | `match` | `analysis_runs` (score, breakdown, notes, relevance pairs, `score_version`, `taxonomy_version`, `parser_version`) and `analysis_findings` |
| `App\Jobs\RunAnalysis`, queued by `POST /api/v1/jobs/{id}/applications` (Phase 5) and by `POST /api/v1/applications/{id}/analysis` (try again after a failure) | `match`, with the body frozen in `analysis_runs.input` when the candidate applied | the same, on a run linked to the application (`application_id`; `resume_id` is null) |

All calls go through `App\Services\Ai\AiClient`, which sends the token and the correlation ID. The match body is built by `App\Services\Ai\MatchPayload`.

**Errors:**
- **Refused input** (`413`/`422` with `detail.code`) raises `AiRequestRejected`. The job fails at once and stores `detail.message` for the candidate. It is not retried.
- **Unreachable service, `5xx` or `401`** raises `AiServiceUnavailable`. The queue retries 3 times (backoff 10/30 s for parsing, 5/20 s for analysis). Then `failed()` stores a plain "service isn't responding, try again" message.

**Match payload:**
- Skills the candidate chose to leave out of matching (stored as `hidden_at`) are left out.
- Added skills are sent with `source: candidate`.
- The `header` section (name, contact lines) is not sent.
- The job sends its stored required and preferred lists plus the description. Either/or groups, responsibilities and the education requirement are read from the description.

**Race safety:** `ParseResume` carries the storage key it was queued for. If the file is replaced or deleted before the job finishes, its result is thrown away. An application's estimate never reads the live resume or job: `RunAnalysis` sends the stored `input`, so a retry hours later compares exactly what was sent.

**Personal details:** the service drops them, so Laravel never receives them to store.

## AI writing (Phase 6)

Optional. Matching and scoring never use a language model; with `AI_LLM_PROVIDER=none` (the default) every other feature works and the AI writing features are hidden.

| `AI_LLM_PROVIDER` | Model | Where resume text and test answers go |
|---|---|---|
| `none` | — | Nowhere. The `llm/*` endpoints answer `422 llm_disabled`. |
| `ollama` | `AI_OLLAMA_MODEL` (default `llama3.2`) served by [Ollama](https://ollama.com) at `AI_OLLAMA_URL` | Stays on this computer. |
| `anthropic` | `AI_ANTHROPIC_MODEL` (default `claude-opus-5-5`) through the official `anthropic` SDK, effort `AI_ANTHROPIC_EFFORT` (default `low`) | Sent to the Claude API, without the resume header and with emails, phone numbers and links removed. Server-side refusal fallback (`fallbacks: "default"`) is on for the models that take it. |

**Test questions can have their own model.** With `AI_GEMINI_API_KEY` set, Google's Gemini (`AI_GEMINI_MODEL`, default `gemini-3.8-flash`; `AI_GEMINI_BACKUP_MODEL`, default `gemini-3.5-flash-lite`; `AI_GEMINI_THINKING`, default `low`) writes for `draft-questions` and `draft-job-interview`, also when `AI_LLM_PROVIDER=none`. Without a key, the model above writes them. Those two endpoints take only a topic or a job's title, skills and description, so no resume, answer or name can reach Gemini; everything about a person stays with `AI_LLM_PROVIDER`. That rule matters on Gemini's free plan, where Google may use what it is sent to improve its products and people may read it. Requests ask Google not to store them (`store: false`). `llm/status` reports this model as `question_writer`. When the first model is overloaded, over its limit or takes more than 45 seconds, the backup writes for the next ten minutes, and each result names the model that wrote it. Gemini's own Google Search tool isn't used: its terms don't allow keeping the results or showing them to other people.

Other settings: `AI_LLM_TIMEOUT` (default 180 s), `AI_OLLAMA_KEEP_ALIVE` (default `30m`, keeps the model loaded between requests), `AI_OLLAMA_NUM_CTX` (default 8192 tokens). A request that wouldn't fit the context window is refused with `422 llm_too_long` rather than silently cut by Ollama.

**Guardrails** (`app/llm/`):
- **Untrusted input:** every resume and job string is cleaned before it reaches the model (`redact.py`). Emails, phone numbers (10–15 digits) and links are replaced; `<` and `>` are swapped so text can't close the `<data>` block; lines that read like instructions to an AI ("ignore previous instructions", "you are now…") are replaced with a marker. The system prompt says everything in `<data>` is information only.
- **Grounding by id:** facts go in with ids (`L1` resume line, `Q1` quote, `R1` responsibility). The JSON schema only allows those ids and the job's own skill names, so the model points at evidence and the code fills in the real text. It can't quote something that isn't there.
- **Checks on what the model writes:**
  - Resume rewrites may not add or drop a number or a skill. A `[placeholder]` is allowed if it holds no number. Rewrites that fail are left out and counted in `meta.dropped`; if every rewrite fails, the model is asked once more.
  - Recruiter summary: the **overview is written by code** from the statuses, never by the model. In testing, `llama3.2` twice wrote a paragraph that called evidenced skills missing or "limited". Each model sentence (a strength's point, a gap's point, a question to check) is removed if it passes a verdict ("good fit", "qualified", "recommend"…), uses a number that isn't in the data, or gives a skill a different status from the analysis. A strength whose sentence is removed keeps its quote.
  - **Suggested marks** (`assessments.py`): the answer is cut into numbered sentences or lines of code, and the model may only point at those, so a quote is always the candidate's own text. For code it first says what the code does, then judges. The model gives verdicts and **code works out the marks** (partly = half, rounded down to 0.5). These become `unclear`, with no marks and a request to check by hand: credit with no part to show for it, a note that contradicts its verdict, and "not covered" when the answer has at least two thirds of the key point's own words. Function headers and comments don't count as proof. Marking runs at temperature 0 on Ollama, so the same answer gets the same suggestion. In a trial on 12 fresh fictional answers, `llama3.2` was 6 marks off out of 26, mostly too strict, so treat its suggestions as a prompt to look, not as marks.
  - Lines in an answer that ask for marks or give the marker orders are hidden from the model and counted in `hidden_parts`, which the page shows.
  - **Test summary:** the overview and where marks were lost are written by code from the team's marks. The model writes only what went well (for questions with at least 75% of the marks) and questions to ask, with the same verdict and number checks as above.
  - **Interview drafts** (`drafts.py`): code chooses what each question is about (mostly resume lines, plus a gap and a duty of the job when there is room) and returns it as `about`; the model writes only the question and the key points. Dropped and counted in `meta.dropped`: a question about private life, one that repeats another, one that brings in a number or a skill the resume line doesn't have, a skill question that never names the skill, a question about a duty that shares no telling word with it, and one that says how the company works or what the resume shows. If a skill question only opens with such a claim, that sentence is cut instead. Key points nobody could mark ("Describes the process") are replaced with standard ones. If fewer than half the questions survive, the model is asked once more.
  - **Question-bank drafts:** a choice question needs one right and three different wrong options, and code shuffles them. Dropped: options like "all of the above", options that are only a letter or position, a question that contains its own answer, and a question about tests or hiring instead of the topic. The model then answers its own question without the key, and `checked` says whether it `agreed`, `disagreed` or was `not_checked`. **Agreement is a weak signal.** In the last measurement (`llama3.2`, 12 single-choice drafts on 3 topics not used while building it), 7 were usable; of the 5 bad ones the model disagreed with 2 and agreed with 3.
  - **Answers compared with documentation** (`sources.py`, `verify: true`, `AI_SOURCE_CHECK`): `data/doc_sources.json` lists 119 official documentation pages for 23 technologies. The service downloads the pages for the topic (kept in memory for a day), finds the passages closest to the question and its answer, and asks the model whether one of them settles it. The question itself is never sent to a website. The model's word isn't enough: a result counts only if code finds the quote on the page, the page names what the question asks about, and the quote matches the right option better than every other option. Results: `supported` (with the page's address and the quote), `not_found`, `no_documentation` (a topic without pages, or a code task) and `not_checked`. A contradicted answer is dropped, and so is one where the model disagrees with its own key. **`supported` helps a person check; it isn't proof.** With `llama3.2`, 1 of 11 answers was supported in the last trial, because most of its claims didn't pass the code's checks. One wrong question still got through, as `not_found`. After changing the list, run `scripts/check_doc_sources.py`.
  - **Interviews from a job** (`draft-job-interview`): code alternates between the job's duties and its skills and returns what each question is about. The checks are the same as for an applicant's interview.
  - Interview questions must have a known category; fewer than 4 usable questions counts as a failed answer.
- **One retry:** an answer that isn't valid JSON or fails a whole-answer check is retried once with a note on what was wrong, then reported as `422 llm_malformed`.
- **Recorded with every result:** provider, model, prompt version (`PROMPT_VERSIONS` in `tasks.py`: `iq-1`, `rs-2`, `sum-3`, `mark-1`, `notes-1`, `draft-2`, `bank-1`, `bank-1/docs-1`, `job-1`) and time. The log has only token counts and timings, never prompts or answers.

| Error `detail.code` | HTTP | Meaning | Laravel |
|---|---|---|---|
| `llm_disabled` | 422 | `AI_LLM_PROVIDER=none` (and, for test questions, no Gemini key) | Refuses before queueing anything |
| `llm_unavailable` | 503 | Ollama not running, model not pulled, API unreachable | Retries (20 s, 60 s), then a plain "try again later" message |
| `llm_malformed` | 422 | No usable answer after the retry | Fails at once with the message |
| `llm_refused` | 422 | The model declined | Fails at once with the message |
| `llm_too_long` | 422 | Doesn't fit `AI_OLLAMA_NUM_CTX` | Fails at once with the message |

**Speed on the development laptop** (RTX 3050, 4 GB; `llama3.2` runs about one third on the CPU): 20–90 s per answer, and up to 20 s more the first time after the model loads. A suggested mark takes 3–9 s an answer, a test summary about 7 s, five interview drafts 15–30 s, and four question-bank drafts 25–55 s. The work is queued, so pages poll and people can leave and come back.

**How Laravel uses it:** `App\Jobs\RunAiGeneration` (3 tries, 240 s timeout, queue `retry_after` 300 s) sends the body built by `App\Services\Ai\LlmPayload` and stores the result in `ai_generations` (with `provider`, `model`, `prompt_version`) and, for practice sets, `interview_questions`. Payloads come from a finished analysis: an application's analysis uses its frozen `input`. Gaps leave out a requirement already met through its either/or alternative. Resume lines come from experience, projects, summary and achievements, never the header. For a test, one job suggests marks for one answer and queues the next, so suggestions appear one by one and a long test never hits the timeout. Neither payload has the candidate's name or the monitoring record. Interview drafts use the resume and job as they were when the candidate applied, and are told what the applicant is already asked. Question-bank drafts get only the topic and the questions already in the bank on it. **A whole round** (`WriteRoundDraft`) is one draft written part by part, one queue job each: `RoundPlan` decides by code which required skills to cover and how many questions of each kind, takes the team's own bank questions first, and leaves up to three questions of one kind and skill for each part. A part the model can't write is left out; if the model stops, what was written stays. `DraftRoundsForNewJob` starts both rounds when a job is first published (`AUTO_DRAFT_ROUNDS`), if a model is ready. `App\Services\Ai\AiFeatures` caches `llm/status` for 30 s and checks it afresh before starting anything.

| Laravel endpoint | Who | What |
|---|---|---|
| `GET /api/v1/ai/status` | anyone signed in | `{enabled, ready, provider, model, message, runs_locally}`, the same for the model that writes test questions (`question_writer`), `source_check` and `auto_draft_rounds` |
| `POST /api/v1/analyses/{id}/interview-questions` | the analysis owner | Starts a practice set (`202`; `200` with the one already being written) |
| `POST /api/v1/analyses/{id}/suggestions` | the owner, own analyses only | Starts resume suggestions |
| `GET /api/v1/analyses/{id}/ai` | the owner | Latest suggestions and the practice sets for this analysis |
| `GET /api/v1/interview-sets` | candidate | Saved practice sets with practised counts |
| `GET /api/v1/ai/generations/{id}` | owner; hiring team for summaries | One result (polled while written) |
| `PATCH /api/v1/ai/generations/{id}` | owner | `{"dismissed": [indexes]}` for suggestions |
| `PATCH /api/v1/ai/generations/{id}/questions/{q}` | owner | `{"practiced": true}` to tick a question off, `false` to undo |
| `DELETE /api/v1/ai/generations/{id}` | owner | Delete a practice set or suggestions |
| `POST /api/v1/recruiter/applications/{id}/summary` | the job's hiring team | Starts a summary; the latest appears as `ai_summary` on the applicant. Candidates never see it. |
| `POST /api/v1/recruiter/assessments/{id}/suggest-marks` | the job's hiring team | Suggests marks for the written and code answers still to be marked, or for all of them once every one has a mark. Changes no marks. Appears as `ai.marks` on the assessment. |
| `POST /api/v1/recruiter/assessments/{id}/summary` | the job's hiring team | Writes the test summary, once every answer has a mark. Appears as `ai.summary`. Candidates never see either. |
| `POST /api/v1/recruiter/applications/{id}/rounds/{round}/drafts` | the job's hiring team | `{"count": 1–8}`: drafts questions for this applicant's interview. The latest appears as `draft` on the interview's question list. |
| `POST /api/v1/recruiter/questions/drafts` | recruiter | `{topic, type, level, count, code_language?}`: drafts questions for the bank. `GET` returns your latest. |
| `POST /api/v1/recruiter/jobs/{id}/round-drafts` | the job's team | `{type: technical or interview, count?, level?}`: drafts a whole round. It replaces an earlier draft of the same kind. `GET` lists those waiting for a decision. |
| `PUT /api/v1/recruiter/round-drafts/{id}/questions/{index}` | the job's team | A person's own version of a drafted question. It loses its checks. |
| `POST /api/v1/recruiter/round-drafts/{id}/approve` | the job's team | `{title, duration_minutes, monitored, camera}`: puts the kept questions in the bank and adds the round, once. `DELETE` on the draft throws it away. |
| `PATCH /api/v1/recruiter/drafts/{id}` | whoever may use the drafts | `{"index": 0, "dismissed": true}` puts one draft aside, `false` brings it back. |

Starting AI writing is limited to 6 a minute and 60 a day per person. Suggestions quote the resume, so they are deleted with their analysis; practice sets quote nothing from it and are kept until deleted. Suggested marks and test summaries quote the answers, so they are deleted with the assessment. Interview drafts quote the resume, so they are deleted with the application.
