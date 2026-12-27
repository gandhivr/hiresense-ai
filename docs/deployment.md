# Deploying HireSense on a server

This guide puts HireSense on a Linux server with Docker, behind HTTPS on your own domain. To run it on your own computer instead, see [infrastructure/README.md](../infrastructure/README.md).

> **Tested in CI, not yet on a real server.** CI starts this exact setup on every push, with `DOMAIN=localhost`, and runs the browser journeys over HTTPS (the `Docker stack` job in [ci.yml](../.github/workflows/ci.yml)). It first passed on 24 December 2026. A real domain adds one thing CI can't test, getting a Let's Encrypt certificate, so try a test domain before anything real.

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
| `AI_GEMINI_API_KEY` | Optional: Google's Gemini writes the test questions (same section) |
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
- Sign up as a test candidate, upload a resume, and run an analysis. This checks the worker and the AI service end to end. Afterwards, delete the test account from its **Account** page.
- On the sign-in page, use **Forgot your password?** with the admin's address. The email should arrive within a minute (see [Email](#email)).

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

## Email

The queue worker sends three kinds of email: a link to confirm the address after signing up, a link to choose a new password (**Forgot your password?** on the sign-in page), and an invitation when a hiring team invites an applicant to an assessment. Confirming is encouraged with a reminder, never required.

Out of the box `MAIL_MAILER=log`: nothing is sent, and each email is written to the worker's `storage/logs/mail.log` instead. To read them, with their links:

```bash
docker compose exec worker php artisan hiresense:mail-links
```

That is enough to try the site, but real users would never get their links. For a public site, put a mail provider's SMTP settings in `infrastructure/.env`:

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp.your-provider.example
MAIL_PORT=587            # 465 with MAIL_SCHEME=smtps
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=no-reply@<your domain>
```

Then run `docker compose up -d` again (with `COMPOSE_FILE` set as in step 2). Most providers ask you to verify the sending domain with DNS records (SPF and DKIM); without them, the emails land in spam.

- The links point at `https://<your domain>` (`FRONTEND_URL`, set by `docker-compose.prod.yml`).
- A password link works once, for 60 minutes. A confirmation link works for 24 hours.
- One address gets at most 5 links an hour, and one IP address at most 30. The answer to **Forgot your password?** is the same whether or not an account uses the address.
- Choosing a new password signs the account out everywhere.

## AI writing on a server

Matching, scores, evidence and assessments never need a language model. Only the AI writing features do: interview practice and resume wording for candidates; for hiring teams, the evidence summary, suggested marks, test summaries, and drafted questions for interviews, the question bank and whole rounds.

| `AI_LLM_PROVIDER` | What it means |
|---|---|
| `none` (default) | The writing features are hidden. Nothing else changes |
| `anthropic` | The Claude API. Set `AI_ANTHROPIC_API_KEY` from [console.anthropic.com](https://console.anthropic.com). Each request is billed to that account. Resume lines, job text and, for suggested marks and test summaries, a candidate's test answers are sent to Anthropic. The resume header with the name and contact lines is not, and emails, phone numbers and links are removed first. Say this in your privacy notice |
| `ollama` | A model on the server itself: `docker compose --profile ollama up -d`, then `docker compose exec ollama ollama pull llama3.2`. Nothing leaves the server, but it needs memory and is slow without a graphics card |

**Test questions can come from Gemini instead.** Set `AI_GEMINI_API_KEY` to a key from [Google AI Studio](https://aistudio.google.com/apikey); this works with any setting above, including `none`. Gemini gets a job's title, skills and duties, or a topic a recruiter types, and never a resume or a test answer. Before you use it on a public site:
- On the free plan, Google may use what it is sent, and people may read it. Use the paid plan if job descriptions can hold anything confidential.
- Google requires the paid plan for apps offered to people in the EEA, the UK or Switzerland, and an adult to hold the key.
- The privacy page names Google by itself once the key is set.

The AI service also downloads public documentation pages to compare answers with. If the server has no internet access, set `AI_SOURCE_CHECK=false`. To stop drafting rounds by itself when a job is published, set `AUTO_DRAFT_ROUNDS=false`.

After changing any of these, run `docker compose up -d` again.

## Know this before going public

- **Set up email first.** Until `MAIL_MAILER=smtp` is set ([Email](#email)), nobody receives a password link, a confirmation link or an assessment invitation. (Invitations also show on the candidate's **Assessments** page.) If someone is locked out meanwhile, you can set a new password from the command line:
  ```bash
  docker compose exec backend php artisan tinker --execute="App\Models\User::where('email', 'person@example.com')->firstOrFail()->forceFill(['password' => 'a-new-long-password'])->save();"
  ```
  Then tell them the new password some safe way, and ask them to change it on their **Account** page.
- **An account's email address can't be changed yet.** Someone who needs a new address downloads their data, deletes the account and signs up again.
- **People delete their own accounts** on the **Account** page, which lists what goes and what stays. A candidate's applications go too, including the resume copies hiring teams received. A recruiter's jobs move to a colleague; the last member of an organisation takes it with them. The only active admin can't delete their account. Deleting doesn't reach your [backups](#backups): they keep the data until you rotate them out, so say how long you keep backups.
- **Real resumes are personal data.** If real people will use the site:
  - The site has a privacy page (`/privacy`): what is stored, who sees it, how long it's kept, and how to download or delete it, with the retention and AI settings filled in from your configuration. Set `HIRESENSE_PRIVACY_CONTACT` in `infrastructure/.env` to an address someone reads. Add who runs the site, and anything your law requires.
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
