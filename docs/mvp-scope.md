# MVP scope — core loop (Phases 0–4)

The first milestone is one complete, reliable workflow. Nothing outside this list is built until it works end to end.

## User stories and acceptance criteria

### US-1 Register and sign in
As a candidate or recruiter, I can create an account and sign in, so that I see my own dashboard.
- Register with name, email, password (min 8 chars) and role (`candidate` or `recruiter`). Admins are created only by the demo seeder or `php artisan hiresense:create-admin`.
- Duplicate email is rejected with a clear message.
- After sign-in, a candidate lands on `/candidate`, a recruiter on `/recruiter`. Visiting the other role's pages returns 403.
- Sign-out ends the session.

### US-2 Recruiter publishes a job
As a recruiter, I can create a job with a title, description, required skills and preferred skills, and publish or close it.
- Draft jobs are visible only to the recruiter's organization.
- Published jobs appear in the candidate job list.
- A recruiter cannot edit another organization's job (403).

### US-3 Candidate uploads a resume
As a candidate, I can upload a PDF resume and see its extracted text and skills.
- Only real PDFs (checked by content) up to 5 MB and 5 pages are accepted.
- Files are stored privately; no public URL exists. Another user requesting the file gets 403/404.
- Upload shows status `pending → parsing → parsed` or `failed` with a readable reason.
- The candidate can delete the resume; the file and parsed data are removed.

### US-4 Candidate corrects extracted skills
As a candidate, I can add or remove detected skills before running an analysis.
- Each detected skill shows the resume section and a short evidence snippet.

### US-5 Candidate runs an analysis
As a candidate, I can choose a resume and a job (published, or a job description I paste) and get a match report.
- The report shows: estimated match score labelled as an estimate, score breakdown per signal, matched skills with evidence, weakly evidenced skills, missing/unclear skills, and a "how this is calculated" panel with the score version.
- The report never shows "pass", "fail", "rejected" or a hiring guarantee.
- If the AI service is down, the analysis shows `failed` with a retry option; the app does not crash.
- Past analyses are listed with date, job and score.

## Data and privacy decisions
- Only demo/fictional resumes are used in development and in the repo.
- Name, email, phone, photo, address, age and gender are never used in scoring.
- Resume files live in `backend/storage/app/private`, outside the web root.
- Raw resume text is not written to logs.

## Out of scope for this milestone
Applications, recruiter applicant review, notes, interview questions, LLM features, admin screens, Docker.
