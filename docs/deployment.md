# Deploying HireSense on a server

This guide puts HireSense on a Linux server with Docker, behind HTTPS on your own domain. To run it on your own computer instead, see [infrastructure/README.md](../infrastructure/README.md).

> **Not run yet.** Docker wasn't available where these files were written, so this setup has never been started. CI checks it on every push: it starts this exact setup with `DOMAIN=localhost` and runs the browser journeys over HTTPS (the `Docker stack` job in [ci.yml](../.github/workflows/ci.yml)). That needs the project on GitHub first. Until that job has passed, expect small fixes, and try a test domain before anything real. A real domain adds one thing CI can't test: getting a Let's Encrypt certificate.

## How it fits together

```
visitor ──HTTPS──▶ Caddy ──▶ nginx (React app) ──/api, /sanctum──▶ Laravel ──▶ MariaDB
                   :80/:443                                          │   ▲
                                                                     ▼   │
                                                                 worker ─┴──▶ AI service ──▶ language model (optional)
```

`docker-compose.prod.yml` adds two things to the normal stack in `docker-compose.yml`:

- **Caddy** answers on ports 80 and 443. It gets a free Let's Encrypt certificate for your domain, renews it, and redirects plain HTTP to HTTPS. It is the only container with a published port.
- **Production settings:** the `https://` address of your domain in Laravel's settings, the session cookie only sent over HTTPS, demo data switched off, and nginx told that it sits behind Caddy. nginx then reports HTTPS and the visitor's real address to Laravel; rate limits key on that address.

## What you need

- **A Linux server** with Docker Engine and the Docker Compose plugin, version 2.24 or later (`docker compose version`).
  - **Memory:** 2 GB is enough with AI writing off or on the Claude API.
  - **A local model:** running Ollama on the server needs about 4 GB more, and without a graphics card each answer takes a minute or more.
- **A domain name** with an `A` record (and `AAAA` for IPv6) pointing at the server. Set it up first: Caddy can only get a certificate once the name reaches the server.
- **Ports 80 and 443 open** to the internet in the server's firewall. Leave every other port closed; the stack needs no other.

## 1. Get the code and fill in the settings

```bash
git clone <your repository URL> hiresense
cd hiresense/infrastructure
cp .env.example .env
chmod 600 .env
```

Fill in `.env`. Generate each secret on the server:

```bash
echo "base64:$(openssl rand -base64 32)"   # APP_KEY
openssl rand -base64 24 | tr -d '/+='      # DB_PASSWORD, then again for DB_ROOT_PASSWORD
openssl rand -hex 32                       # AI_SERVICE_TOKEN
```

| Setting | Value |
|---|---|
| `DOMAIN` | Your domain without `https://`, for example `hiresense.example.com` |
| `APP_KEY`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `AI_SERVICE_TOKEN` | The generated values. Keep a copy somewhere safe: without `APP_KEY` you can't read sessions, and without the database passwords you can't restore a backup |
| `AI_LLM_PROVIDER` | `none`, `anthropic` or `ollama` (see [AI writing on a server](#ai-writing-on-a-server)) |
| `HTTP_PORT`, `HIRESENSE_DEMO_DATA` | Not used here. The production file publishes no `HTTP_PORT` and forces demo data off |

## 2. Start it

So that plain `docker compose` always uses both files, set this once in the shell (or in `~/.bashrc`):

```bash
export COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml
docker compose up -d --build
```

The first build takes several minutes. Then:

```bash
docker compose ps                 # every service "running"; backend "healthy"
docker compose logs -f caddy      # look for "certificate obtained successfully"
```

Laravel runs the database migrations each time the backend starts.

## 3. Create the first admin

There are no accounts yet, and none with a known password. Create the admin from the command line:

```bash
docker compose exec backend php artisan hiresense:create-admin
```

It asks for a name, an email and a password of at least 12 characters. Leave the password empty and it makes up a strong one and shows it once. The activity log records that the account was created from the command line.

Candidates and recruiters sign up on the site themselves. A recruiter names their organisation when signing up.

## 4. Check it

- Open `https://<your domain>` and sign in as the admin. The **System overview** should show the database, background jobs and AI service as **Working**, and AI writing as **Working** or **Off**.
- Check the headers:
  ```bash
  curl -sI https://<your domain>/ | grep -iE 'strict-transport|content-security|x-frame'
  ```
  You should see all three.
- Sign up as a test candidate, upload a resume, and run an analysis. This checks the worker and the AI service end to end. Delete the test account's resume afterwards.

## Backups

Everything worth keeping is in two Docker volumes: `hiresense_db-data` (the database) and `hiresense_storage` (the uploaded resume PDFs). Back up both at the same time, because the database refers to the files.

```bash
cd hiresense/infrastructure
docker compose exec -T mariadb sh -c 'mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" --single-transaction hiresense' > hiresense-$(date +%F).sql
docker run --rm -v hiresense_storage:/data:ro -v "$PWD":/backup alpine tar czf /backup/storage-$(date +%F).tgz -C /data .
```

- **Store backups off the server**, and encrypt them. They hold people's resumes and contact details.
- **To restore**, start the stack on an empty database, then:
  1. Load the dump with `docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MARIADB_ROOT_PASSWORD" hiresense' < hiresense-<date>.sql`.
  2. Unpack the archive into the `hiresense_storage` volume the same way it was made.
- **The certificates** live in `hiresense_caddy-data`. You don't need to back them up: Caddy gets new ones. Still, don't delete that volume, because Let's Encrypt limits how often it issues certificates for one domain.
- **`docker compose down -v` deletes every volume**, including all resumes. Plain `docker compose down` keeps them.

## Updating

```bash
cd hiresense && git pull
cd infrastructure && docker compose up -d --build
```

Migrations run when the new backend starts. The worker waits for running jobs to finish, for up to 250 seconds, before it stops. Take a backup before updating.

## AI writing on a server

Matching, scores and evidence never need a language model. Only the three writing features do: interview practice, resume wording and the recruiter's evidence summary.

| `AI_LLM_PROVIDER` | What it means |
|---|---|
| `none` (default) | The writing features are hidden. Nothing else changes |
| `anthropic` | The Claude API. Set `AI_ANTHROPIC_API_KEY` from [console.anthropic.com](https://console.anthropic.com). Each request is billed to that account. Resume lines and job text are sent to Anthropic to write the text. The resume header with the name and contact lines is not, and emails, phone numbers and links are removed first. Say this in your privacy notice |
| `ollama` | A model on the server itself: `docker compose --profile ollama up -d`, then `docker compose exec ollama ollama pull llama3.2`. Nothing leaves the server, but it needs memory and is slow without a graphics card |

After changing it, run `docker compose up -d` again.

## Know this before going public

- **No email in v1.** There is no password reset, no email verification and no password change. If someone forgets their password, you can set a new one from the command line:
  ```bash
  docker compose exec backend php artisan tinker --execute="App\Models\User::where('email', 'person@example.com')->firstOrFail()->forceFill(['password' => 'a-new-long-password'])->save();"
  ```
  Then tell them the new password some safe way, and ask them to keep it private.
- **No self-service account deletion.** Candidates can delete their resumes, analyses and AI text, and withdraw applications, but not their account. Plan how you'll handle a deletion request. A recruiter keeps the copy of a resume sent with an application, even after the candidate withdraws.
- **Real resumes are personal data.** If real people will use the site:
  - Publish a privacy notice: what is stored, who sees it, how long it's kept, and how to ask for deletion.
  - Data-protection laws such as India's DPDP Act 2023 or the EU's GDPR may apply. This guide isn't legal advice.
- **Anyone can sign up as a recruiter** and post jobs under any organisation name. That suits a portfolio site; a real hiring tool would verify organisations.
- **Uploaded PDFs are not virus-scanned.** They are stored privately, only their owner and the hiring team they were sent to can open them, and only the AI service reads them, as text.
- **One server.** The queue runs in the database and the files are on one volume. That is fine for a portfolio or a small team, not for heavy traffic.

## A public demo

**Don't put the demo accounts on a public site.** They share the password `password`, so any visitor could sign in as the demo recruiter, change the applications, or upload files as the demo candidate. That's why `docker-compose.prod.yml` forces `HIRESENSE_DEMO_DATA=false`.

Better ways to show the project:

- **The screenshots and video** in [docs/screenshots](screenshots) and [docs/media](media), made from the fictional demo data.
- **A demo on your own computer**, with `php artisan hiresense:demo-data` (see the [README](../README.md)).
- **A live site without demo accounts**, where visitors sign up with their own email. Pair it with the screenshots so people know what to try.

If you still want shared demo logins online, give the demo its own server and database, and show only fictional data. Reset it often with `php artisan migrate:fresh --seed --force` followed by `php artisan hiresense:demo-data --force`, and assume visitors will change what they find.
