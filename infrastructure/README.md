# Running HireSense with Docker

> **Tested in CI, not yet on a real server.** Docker wasn't installed on the machine these files were written on, so CI builds and runs them on every push instead (see [What CI checks](#what-ci-checks)). The first run passed on 24 December 2026. What was checked before that, without Docker, is listed at the end.

The whole stack runs in containers, so you don't need XAMPP, PHP, Python or Node on your computer. Only the frontend publishes a port. The API, AI service and database are reachable only from inside the stack.

| Service | What it is |
|---|---|
| `frontend` | nginx serving the built React app on http://localhost:8080. It passes `/api` and `/sanctum` to Laravel, so the browser sees a single site |
| `backend` | Laravel API (PHP 8.4, Apache). Runs the database migrations when it starts |
| `worker` | `php artisan queue:work`: reads resumes, calculates estimates, runs AI writing |
| `scheduler` | `php artisan schedule:work`: removes activity-log entries older than `AUDIT_RETENTION_DAYS` |
| `ai-service` | Python FastAPI service, internal only |
| `mariadb` | MariaDB 11.4 |
| `ollama` | Optional local language model, started only with `--profile ollama` |

## First run

1. Install Docker: Docker Engine with the Compose plugin on Linux, or Docker Desktop on Windows and macOS. You don't need it just to work on the code, because CI tests the containers.
2. Copy `infrastructure/.env.example` to `infrastructure/.env` and fill it in. Git ignores that file, and `.dockerignore` keeps it out of every image.
   ```powershell
   cd backend;  php artisan key:generate --show                            # APP_KEY
   python -c "import secrets; print(secrets.token_urlsafe(24))"           # DB_PASSWORD, then DB_ROOT_PASSWORD
   python -c "import secrets; print(secrets.token_hex(32))"               # AI_SERVICE_TOKEN
   ```
3. Start everything. The first build takes a few minutes.
   ```powershell
   cd infrastructure
   docker compose up --build
   ```
4. Open http://localhost:8080. To change the port, set `HTTP_PORT` in `.env`.
5. **An account to sign in with.** Either:
   - **Your own admin:** `docker compose exec backend php artisan hiresense:create-admin`. It asks for a name, an email and a password of at least 12 characters, or makes one up and shows it once. Candidates and recruiters create their own accounts on the sign-up page.
   - **The demo, on your own computer only:** fictional accounts (all with the password `password`) and three weeks of fictional hiring activity. Set `HIRESENSE_DEMO_DATA=true` in `.env`, run `docker compose up -d` so the containers pick it up, then:
     ```powershell
     docker compose exec -u www-data backend php artisan hiresense:demo-data --force
     ```
     Add `--with-ai` when AI writing is on; a local model takes a few minutes. Running it again changes nothing, except that `--with-ai` writes any AI text that didn't finish the first time. `-u www-data` matters: the demo resumes are saved as files, and the web server must be able to read and replace them.

## AI writing

Matching works without a language model, and with `AI_LLM_PROVIDER=none` the AI writing features are hidden. To switch them on, set it in `.env` and run `docker compose up -d` again:

- **The `ollama` container:** start the stack with `docker compose --profile ollama up --build`, download the model once with `docker compose exec ollama ollama pull llama3.2`, and set `AI_LLM_PROVIDER=ollama`. Without a graphics card set up for Docker, answers are slow.
- **Ollama already on your computer:** set `AI_LLM_PROVIDER=ollama` and `AI_OLLAMA_URL=http://host.docker.internal:11434`.
- **The Claude API:** set `AI_LLM_PROVIDER=anthropic` and `AI_ANTHROPIC_API_KEY`. Usage is billed per request.
- **Google's Gemini, for test questions only (optional, next to any of these):** set `AI_GEMINI_API_KEY`. It gets a job's title, skills and duties, never a resume, a test answer or a name.

## Email

HireSense sends three kinds of email: "Forgot your password?" links, email-confirmation links and assessment invitations. By default (`MAIL_MAILER=log`) nothing is sent: the worker writes each email to its `storage/logs/mail.log`. To open the links from the latest emails:

```powershell
docker compose exec worker php artisan hiresense:mail-links   # add --to=someone@example.test for one address
```

On a public server, set `MAIL_MAILER=smtp` and the other `MAIL_*` settings in `.env` for a real mail provider, then run `docker compose up -d`. See [docs/deployment.md](../docs/deployment.md#email).

## Data, updates and logs

- **Your data lives in two volumes:** `db-data` (the database) and `storage` (uploaded resumes). Back up both together.
- **Stopping:** `docker compose down` stops the stack and keeps the data. `docker compose down -v` **deletes all data, including every resume**.
- **After changing the code:** run `docker compose up --build` again. Migrations run when the backend starts.
- **Logs:** `docker compose logs -f backend worker`. Laravel logs to the container output, not to files.

## Checking the security headers without Docker

The CSP and other headers that nginx adds are in `frontend/security-headers.conf`. To test them against the real built app, without Docker:

```powershell
cd frontend
npm run preview:prod     # stop `npm run dev` first: both use port 5173
npm run e2e              # in a second terminal; set $env:E2E_CHANNEL = "msedge" to use Edge
```

`preview:prod` builds the app and serves it with the exact headers from that file. The browser tests fail on any policy violation. CI does the same on every push. The policy allows WebAssembly from this site (`'wasm-unsafe-eval'`) and the camera (`camera=(self)`) for the camera check in monitored tests; the assessment journey fails if either is missing.

## On a public server

`docker-compose.yml` on its own serves plain HTTP for your own computer. For a public server, add `docker-compose.prod.yml` on top: it puts [Caddy](caddy/Caddyfile) in front for HTTPS with an automatic certificate, publishes only ports 80 and 443, sets the domain and secure cookies, and switches demo data off. The steps, backups and what to know first are in [docs/deployment.md](../docs/deployment.md).

## What CI checks

The `Docker stack` job in [.github/workflows/ci.yml](../.github/workflows/ci.yml) runs on GitHub's machines, which have Docker. Your computer doesn't need it. On every push, after the other tests pass:

1. **Both Compose files parse,** including `docker-compose.prod.yml` merged on top.
2. **The images build,** and the stack starts. Each container's health check has to pass.
3. **Over plain HTTP** (`http://localhost:8080`), it checks five things:
   - the app answers, including on a page address, which nginx must send to the React app;
   - `/up` and `/sanctum/csrf-cookie` answer, and a signed-out `/api/v1/me` gets 401;
   - the app has its Content-Security-Policy;
   - Laravel sends no HSTS header over plain HTTP;
   - `hiresense:create-admin` creates the first admin, the way a real server does.
   Then all the browser journeys run against the containers, signed in as that admin. The email journey reads its links from the worker with `hiresense:mail-links`.
4. **The worker and scheduler stop within 20 seconds,** as they must when a deploy replaces them. The PHP Apache image stops containers with SIGWINCH, which PHP ignores, so `docker-compose.yml` gives these two `stop_signal: SIGTERM` and `init: true`. Without that, the worker was killed only after its 270-second grace period, which made the first CI run's switch to HTTPS take 4.5 minutes.
5. **Over HTTPS behind Caddy** (`docker-compose.prod.yml` with `DOMAIN=localhost`, so Caddy uses its own local certificate):
   - plain HTTP redirects to HTTPS;
   - HSTS and the CSP are sent;
   - port 8080 is closed;
   - the session and XSRF cookies are marked `Secure`;
   - Laravel sees the requests as HTTPS.
   Then the browser journeys run again.
6. **If anything fails,** the container logs and the journeys' screenshots and traces are kept for a week, as the `docker-output` artifact of the run.

The one thing CI can't check is getting a real Let's Encrypt certificate, because that needs a real domain pointing at the server.

## What was checked without Docker

- **`docker-compose.yml`** parses. Only the frontend publishes a port, `ollama` is behind its profile, and the worker and scheduler run as `www-data`.
- **`docker-compose.prod.yml`** merged on top (parsed the way Compose merges files): only Caddy publishes ports (80 and 443), and the backend, worker and scheduler all get the `https://` addresses, `SESSION_SECURE_COOKIE=true` and `HIRESENSE_DEMO_DATA=false`. Caddy and the nginx proxy settings themselves have not run.
- **The demo command without Faker:** the seeder and `hiresense:demo-data` make their accounts without factories, because the image installs Composer packages with `--no-dev` and Faker is a dev package. A test checks this.
- **Laravel startup:** the commands the backend runs at startup (`config:cache`, `route:cache`, `event:cache`) succeed on this codebase.
- **PHP 8.4:** every locked Composer package accepts it (`composer why-not php 8.4.0`). CI runs the backend tests on PHP 8.2 and 8.4.
- **Security headers:** the production build was served with the exact nginx headers, and all the browser journeys (8 then, 10 since phase 9) passed with no policy violations, including the home page and its 3D scene. Deliberate violations (an inline script and an image from another site) were blocked and reported.
- **Frontend dependencies:** the lock file includes the Linux builds of the native tools (`rolldown`, Tailwind's `oxide`, `lightningcss`), so `npm ci` can install them in the image.
