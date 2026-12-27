import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test'
import { execSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

/*
 * The blueprint's demo scenario, end to end in a real browser, plus the checks around it:
 * a recruiter posts a job, a candidate uploads a resume, sees an explained estimate and applies,
 * the hiring team reviews it, another candidate can't reach it, an admin sees the activity and
 * suspends an account, and the account page works: email links, a new password, "Download my
 * data" and deleting the account. Every account and the resume are fictional and new on each run.
 *
 * Needs the whole stack running (see playwright.config.ts). AI writing is not exercised here:
 * it is optional and a local model is too slow for a test run.
 */

const RESUME_PDF = fileURLToPath(new URL('./fixtures/kiran-demo-resume.pdf', import.meta.url))
const RUN = Date.now().toString(36)
const PASSWORD = 'e2e-password-123'
const NEW_PASSWORD = 'e2e-new-password-456'
const NOTE = `Ask about their testing practice (${RUN}).`

const recruiter = { name: 'Ravi E2E', email: `ravi.${RUN}@e2e.hiresense.test`, org: `E2E Hiring ${RUN}` }
const candidate = { name: 'Kiran Demo', email: `kiran.${RUN}@e2e.hiresense.test` }
const outsider = { name: 'Meera E2E', email: `meera.${RUN}@e2e.hiresense.test` }
const admin = { email: process.env.E2E_ADMIN_EMAIL ?? 'admin@hiresense.test', password: process.env.E2E_ADMIN_PASSWORD ?? 'password' }
const JOB_TITLE = `Python Developer (E2E ${RUN})`

/** Shared between the steps below, which run in order. */
const state = { jobId: 0, resumeId: 0, applicationId: 0, attemptId: 0, interviewId: 0 }
const pages: Record<'recruiter' | 'candidate' | 'admin', Page | null> = { recruiter: null, candidate: null, admin: null }
const contexts: BrowserContext[] = []
const crashes: string[] = []

async function newPage(browser: Browser): Promise<Page> {
  const context = await browser.newContext()
  contexts.push(context)
  const page = await context.newPage()
  page.on('pageerror', (e) => crashes.push(`${page.url()}: ${e.message}`))
  // Anything the production Content-Security-Policy blocks (infrastructure/frontend/security-headers.conf)
  // shows up here when the suite runs against the built app; the Vite dev server sends no policy.
  page.on('console', (m) => {
    if (m.type() === 'error' && /Content Security Policy/i.test(m.text())) crashes.push(`${page.url()}: ${m.text()}`)
  })
  return page
}

async function register(page: Page, role: 'candidate' | 'recruiter', who: { name: string; email: string; org?: string }) {
  await page.goto('/register')
  if (role === 'recruiter') await page.getByText('I’m hiring').click()
  await page.getByLabel('Full name').fill(who.name)
  await page.getByLabel('Email').fill(who.email)
  if (who.org) await page.getByLabel('Organization name').fill(who.org)
  await page.getByLabel('Password', { exact: true }).fill(PASSWORD)
  await page.getByLabel('Confirm password').fill(PASSWORD)
  await page.getByRole('button', { name: /Create account/ }).click()
  await expect(page).toHaveURL(new RegExp(`/${role}$`))
}

async function signIn(page: Page, email: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('Email').fill(email)
  await page.getByLabel('Password', { exact: true }).fill(password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/(candidate|recruiter|admin)$/)
}

/** An API call from inside the page, with its session cookie, as the app itself makes it. */
async function apiStatus(page: Page, path: string): Promise<number> {
  return page.evaluate(async (p) => (await fetch(`/api/v1${p}`, { headers: { Accept: 'application/json' } })).status, path)
}

/*
 * The app's emails, for following their links. With MAIL_MAILER=log the queue worker writes them to
 * a log, and `php artisan hiresense:mail-links --json` reads it. E2E_MAIL_COMMAND is that command
 * (through `docker compose exec` for the containers), run in E2E_MAIL_CWD. Unset: those steps skip.
 */
const MAIL_COMMAND = process.env.E2E_MAIL_COMMAND

async function mailedLink(to: string, path: string): Promise<string> {
  for (let attempt = 0; attempt < 45; attempt++) {
    const out = execSync(`${MAIL_COMMAND} --json --to=${to}`, { cwd: process.env.E2E_MAIL_CWD, encoding: 'utf8' })
    const emails = JSON.parse(out) as { links: string[] }[]
    const link = emails.flatMap((e) => e.links).find((l) => new URL(l).pathname === path)
    // The app's own address in the link may differ from the one under test (a proxy): keep the path.
    if (link) return new URL(link).pathname + new URL(link).search
    await new Promise((r) => setTimeout(r, 1000)) // the worker sends them; it may not have yet
  }
  throw new Error(`No email to ${to} with a ${path} link`)
}

async function addSkills(page: Page, label: string, skills: string[]) {
  const box = page.getByLabel(label, { exact: true })
  for (const skill of skills) {
    await box.fill(skill)
    await box.press('Enter')
    await expect(page.getByRole('button', { name: `Remove ${skill}` })).toBeVisible()
  }
}

test.describe.serial('HireSense journeys', () => {
  test.afterAll(async () => {
    await Promise.all(contexts.map((c) => c.close()))
  })

  test.afterEach(() => {
    expect(crashes, 'uncaught errors in the page').toEqual([])
  })

  test('the home page and its 3D scene load without errors', async ({ browser }) => {
    const page = await newPage(browser)
    await page.goto('/')
    await expect(page.getByRole('heading', { level: 1 })).toContainText('See exactly')
    // The 3D scene is a separate download; wait for it so its errors are caught too.
    await page.waitForLoadState('networkidle')
    await page.goto('/login')
    await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible()
    await page.waitForLoadState('networkidle')
  })

  test('a recruiter posts a job', async ({ browser }) => {
    const page = (pages.recruiter = await newPage(browser))
    await register(page, 'recruiter', recruiter)

    // The frosted header keeps its blur after the production CSS minifier (it once kept only the
    // -webkit- copy, which Chrome and Edge ignore).
    await expect(page.locator('header').first()).not.toHaveCSS('backdrop-filter', 'none')

    await page.goto('/recruiter/jobs/new')
    await page.getByLabel('Job title').fill(JOB_TITLE)
    await page
      .getByLabel('Job description')
      .fill(
        'We build REST APIs and data tools.\n\nResponsibilities:\n- Design and build REST APIs with Django\n- Write tested Python code\n- Work with PostgreSQL and SQL\n\nRequirements: Python, Django, SQL.\nNice to have: Docker.',
      )
    await addSkills(page, 'Required skills', ['Python', 'Django', 'SQL'])
    await addSkills(page, 'Preferred skills (nice to have)', ['Docker'])
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page).toHaveURL(/\/recruiter\/jobs$/)

    const row = page.locator('li', { has: page.getByRole('link', { name: JOB_TITLE }) })
    await row.getByRole('button', { name: 'Publish' }).click()
    await expect(row.getByText('published', { exact: true })).toBeVisible()
    state.jobId = Number((await row.getByRole('link', { name: JOB_TITLE }).getAttribute('href'))?.split('/').pop())
    expect(state.jobId).toBeGreaterThan(0)
  })

  test('a candidate uploads a resume, reads an explained estimate and applies', async ({ browser }) => {
    const page = (pages.candidate = await newPage(browser))
    await register(page, 'candidate', candidate)

    await page.goto('/candidate/resumes')
    await page.getByLabel('Upload resume PDF').setInputFiles(RESUME_PDF)
    // Read in the background by the queue worker and the AI service.
    const review = page.getByRole('link', { name: 'Review skills' })
    await expect(review).toBeVisible({ timeout: 90_000 })
    state.resumeId = Number((await review.getAttribute('href'))?.split('/').pop())

    await review.click()
    await expect(page.getByText('Django').first()).toBeVisible()

    await page.goto(`/candidate/jobs/${state.jobId}`)
    await expect(page.getByRole('heading', { name: JOB_TITLE })).toBeVisible()
    await page.getByRole('button', { name: /Analyse my resume/ }).click()
    await expect(page).toHaveURL(/\/candidate\/analyses\/\d+$/)
    await expect(page.getByText('out of 100', { exact: true })).toBeVisible({ timeout: 90_000 })
    // An estimate, explained with evidence, never a verdict: the page says so, and shows no verdict label.
    await expect(page.getByLabel('Estimated match')).toBeVisible()
    await expect(page.getByText(/never a pass or fail/i).first()).toBeVisible()
    await expect(page.getByText(/^(pass|passed|fail|failed|rejected|hire|reject)$/i)).toHaveCount(0)

    await page.goto(`/candidate/jobs/${state.jobId}`)
    await page.getByRole('button', { name: /Apply with this resume/ }).click()
    await expect(page).toHaveURL(/\/candidate\/applications\/\d+$/)
    state.applicationId = Number(page.url().split('/').pop())
    await expect(page.getByText('out of 100', { exact: true })).toBeVisible({ timeout: 90_000 })
  })

  test('the hiring team reviews the application and moves it to Interview', async () => {
    const page = pages.recruiter!
    await page.goto(`/recruiter/jobs/${state.jobId}/applicants`)
    await page.getByRole('link', { name: new RegExp(candidate.name) }).first().click()
    await expect(page).toHaveURL(new RegExp(`/recruiter/applications/${state.applicationId}$`))
    await expect(page.getByText('out of 100', { exact: true })).toBeVisible({ timeout: 60_000 })

    // The resume copy that was sent opens for the hiring team.
    expect(await apiStatus(page, `/applications/${state.applicationId}/resume`)).toBe(200)

    await page.getByLabel('Move to').selectOption('interview')
    await page.getByLabel(/Why\?/).fill(NOTE)
    await page.getByRole('button', { name: 'Move to Interview' }).click()
    await expect(page.getByText('Moved to Interview')).toBeVisible()
    await expect(page.getByText(NOTE)).toBeVisible()
  })

  test('the candidate sees the new stage but never the team’s notes', async ({ browser }) => {
    // They come back later through a link, signed out: signing in leads to the page they asked for.
    const page = await newPage(browser)
    await page.goto(`/candidate/applications/${state.applicationId}`)
    await expect(page).toHaveURL(/\/login$/)
    await page.getByLabel('Email').fill(candidate.email)
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(page).toHaveURL(new RegExp(`/candidate/applications/${state.applicationId}$`))
    await expect(page.getByText('Expect them to get in touch')).toBeVisible()
    await expect(page.getByText(NOTE)).toHaveCount(0)
    expect(await page.content()).not.toContain(NOTE)
  })

  test('the hiring team sets up an assessment round, and the candidate takes it', async () => {
    const team = pages.recruiter!
    await team.goto('/recruiter/questions')
    await team.getByRole('button', { name: 'Add sample questions' }).click()
    await expect(team.getByRole('button', { name: 'New question' })).toBeVisible()

    // A short technical round, in a fixed order: two choice questions and one written answer.
    await team.goto(`/recruiter/jobs/${state.jobId}/assessment`)
    await team.getByRole('button', { name: 'Add a round' }).first().click()
    const form = team.getByRole('form', { name: 'New round' })
    await form.getByText('Technical', { exact: true }).click()
    await expect(form.getByLabel('Title')).toHaveValue('Technical test')
    await form.getByLabel('Time (minutes)').fill('10')
    await form.getByRole('checkbox', { name: /^Shuffle/ }).uncheck()
    for (const [topic, question] of [
      ['Verbal', /meticulous/],
      ['SQL', /filters groups/],
      ['Computer science', /process and a thread/],
    ] as const) {
      await form.getByLabel('Show topic').selectOption(topic)
      await form.getByRole('checkbox', { name: question }).check()
    }
    await expect(form.getByText('3 chosen, 4 marks')).toBeVisible()
    await form.getByRole('button', { name: 'Add round' }).click()
    await expect(team.getByText('Technical test')).toBeVisible()

    await team.goto(`/recruiter/applications/${state.applicationId}`)
    const rounds = team.getByRole('region', { name: 'Assessments' })
    await rounds.getByRole('button', { name: 'Invite', exact: true }).click()
    await rounds.getByRole('button', { name: 'Send invitation' }).click()
    await expect(rounds.getByText('Invited', { exact: true })).toBeVisible()

    // The candidate finds it, reads the rules and starts the timer.
    const page = pages.candidate!
    await page.goto('/candidate/assessments')
    await page.getByRole('link', { name: 'Read and start' }).click()
    await expect(page).toHaveURL(/\/candidate\/assessments\/\d+$/)
    state.attemptId = Number(new URL(page.url()).pathname.split('/').pop())
    if (MAIL_COMMAND) expect(await mailedLink(candidate.email, `/candidate/assessments/${state.attemptId}`)).toBeTruthy()
    // The camera comes first: the timer can't start until it is on and its picture can be checked.
    const start = page.getByRole('button', { name: 'Start: 10 minutes' })
    await expect(start).toBeDisabled()
    await page.getByRole('button', { name: 'Turn on my camera' }).click()
    await expect(page.getByText('Your camera is on')).toBeVisible()
    await expect(page.getByText('The picture check is ready.')).toBeVisible({ timeout: 60_000 })
    page.once('dialog', (d) => void d.accept())
    await start.click()
    await expect(page).toHaveURL(new RegExp(`/candidate/assessments/${state.attemptId}/take$`))

    // The round is monitored: the questions wait behind the full-screen step.
    await expect(page.getByRole('heading', { name: 'Go full screen to continue' })).toBeVisible()
    await page.getByRole('button', { name: 'Go full screen', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.getByRole('timer')).toBeVisible()
    await expect(page.getByTestId('watermark')).toContainText(candidate.email)

    // Another program for a moment: the questions are covered until they say they're back.
    await page.evaluate(() => window.dispatchEvent(new Event('blur')))
    await page.waitForTimeout(1500)
    await page.evaluate(() => window.dispatchEvent(new Event('focus')))
    await expect(page.getByRole('heading', { name: 'You left the test' })).toBeVisible()
    await page.getByRole('button', { name: 'Back to my test' }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await page.keyboard.press('PrintScreen')
    await page.keyboard.press('Control+p')
    await expect(page.getByText('Printing is off during this test.', { exact: false })).toBeVisible()

    // The camera goes off: covered until it is on again.
    await page.evaluate(() => {
      const [track] = (document.querySelector('video')!.srcObject as MediaStream).getVideoTracks()
      track.stop()
      track.dispatchEvent(new Event('ended'))
    })
    await expect(page.getByRole('heading', { name: 'Turn on your camera to continue' })).toBeVisible()
    await page.getByRole('button', { name: 'Turn on the camera' }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)

    // One right answer, one wrong one, and a written answer for the team to mark.
    for (let i = 0; i < 3; i++) {
      const question = (await page.locator('#question-heading').textContent()) ?? ''
      if (question.includes('meticulous')) await page.getByText('Careful and precise', { exact: true }).click()
      else if (question.includes('filters groups')) await page.getByText('WHERE', { exact: true }).click()
      else {
        const box = page.getByLabel('Your answer')
        // Pasting from outside is blocked; the text never arrives.
        await box.evaluate((el) => {
          const data = new DataTransfer()
          data.setData('text/plain', 'copied from a website')
          el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }))
        })
        await expect(box).toHaveValue('')
        await box.pressSequentially('A process has its own memory; threads share it.')
        // Their own words can't be copied either.
        await box.press('Control+a')
        await box.press('Control+c')
        await expect(page.getByText('Copying is off during this test.', { exact: false })).toBeVisible()
      }
      await expect(page.getByText('Saved', { exact: true })).toBeVisible()
      await page.getByRole('button', { name: i < 2 ? 'Next' : 'Review and submit' }).click()
    }
    await expect(page.getByText('You’ve answered 3 of 3 questions.', { exact: false })).toBeVisible()
    // The paper never carries the answers or the marking guide.
    expect(await page.content()).not.toContain('Threads of the same process share its memory')
    await page.getByRole('button', { name: 'Submit my answers' }).click()
    await expect(page.getByRole('heading', { name: 'Answers submitted' })).toBeVisible()
    await page.getByRole('link', { name: 'Back to your application' }).click()
    await expect(page).toHaveURL(new RegExp(`/candidate/applications/${state.applicationId}$`))
    await expect(page.getByText('Technical test')).toBeVisible()

    // The team sees the choice answers marked, and marks the written one.
    await team.reload()
    await rounds.getByRole('link', { name: 'Read and mark answers' }).click()
    await expect(team).toHaveURL(new RegExp(`/recruiter/assessments/${state.attemptId}$`))
    await expect(team.getByText('1 answer to mark: counted as 0 until you do')).toBeVisible()
    await expect(team.getByText('Marked automatically', { exact: true })).toHaveCount(2)
    // What the page noticed is there as facts, without what was pasted.
    const report = team.getByRole('region', { name: 'During the test' })
    for (const fact of [
      'Left the test page',
      'Tried to paste text (blocked)',
      'Tried to copy from the test (blocked)',
      'Tried to print the test (blocked)',
      'Pressed the Print Screen key',
      'Camera was off (questions covered)',
    ]) {
      await expect(report.getByRole('listitem').filter({ hasText: fact }).first()).toContainText('1×')
    }
    await expect(report).not.toContainText('Text appeared all at once')
    await expect(report).not.toContainText('copied from a website')
    const written = team.getByRole('listitem').filter({ hasText: 'process and a thread' })
    await written.getByLabel('Marks (out of 2)').fill('1.5')
    await written.getByRole('button', { name: 'Save' }).click()
    await expect(written.getByText(`Marked by ${recruiter.name}`, { exact: false })).toBeVisible()
    await expect(team.getByRole('region', { name: 'Summary' })).toContainText('2.5 / 4')
  })

  test('the hiring team allows a retest, and the first try stays', async () => {
    const team = pages.recruiter!
    const reason = 'Their internet stopped halfway'
    await team.goto(`/recruiter/applications/${state.applicationId}`)
    const rounds = team.getByRole('region', { name: 'Assessments' })
    await rounds.getByRole('button', { name: 'Allow a retest' }).click()
    await rounds.getByLabel('Why a retest?').fill(reason)
    await rounds.getByRole('button', { name: 'Send retest' }).click()
    await expect(rounds.getByText('Invited', { exact: true })).toBeVisible()
    await expect(rounds.getByRole('list', { name: 'Earlier tries' })).toContainText('Try 1 · 2.5 of 4 marks')

    // The candidate sees a retest to start, but not the team's reason.
    const page = pages.candidate!
    await page.goto('/candidate/assessments')
    await expect(page.getByText('Retest · try 2')).toBeVisible()
    await page.getByRole('link', { name: 'Read and start' }).click()
    await expect(page.getByText('This is a retest (try 2).', { exact: false })).toBeVisible()
    expect(await page.content()).not.toContain(reason)

    // The first try is still there, with a way between the two.
    await rounds.getByRole('link', { name: 'Open' }).click()
    await expect(team).toHaveURL(new RegExp(`/recruiter/assessments/${state.attemptId}$`))
    await expect(team.getByRole('region', { name: 'Summary' })).toContainText('2.5 / 4')
    await team.getByRole('navigation', { name: 'Tries' }).getByRole('link', { name: 'Try 2' }).click()
    await expect(team.getByText('Not taken yet', { exact: true })).toBeVisible()
    await expect(team.getByText(`Retest because: ${reason}`)).toBeVisible()

    // Cancelling the retest leaves only the first try.
    await team.getByRole('link', { name: 'Back to applicant' }).click()
    team.once('dialog', (d) => void d.accept())
    await rounds.getByRole('button', { name: 'Cancel invitation' }).click()
    await expect(rounds.getByRole('button', { name: 'Allow a retest' })).toBeVisible()
    await expect(rounds.getByRole('list', { name: 'Earlier tries' })).toHaveCount(0)
  })

  test('the hiring team prepares an interview, and the candidate answers one question at a time', async () => {
    const team = pages.recruiter!
    await team.goto(`/recruiter/jobs/${state.jobId}/assessment`)
    await team.getByRole('button', { name: 'Add a round' }).first().click()
    const form = team.getByRole('form', { name: 'New round' })
    await form.getByText('Interview', { exact: true }).click()
    await expect(form.getByLabel('Title')).toHaveValue('Written interview')
    await form.getByRole('checkbox', { name: /^Monitor the test/ }).uncheck()
    await form.getByRole('button', { name: 'Add round' }).click()
    await expect(team.getByText('Questions prepared for each applicant')).toBeVisible()

    // Two questions for this applicant, by hand: the page works without a language model.
    await team.goto(`/recruiter/applications/${state.applicationId}`)
    const rounds = team.getByRole('region', { name: 'Assessments' })
    await rounds.getByRole('link', { name: 'Prepare questions' }).click()
    await expect(team.getByRole('heading', { name: `Questions for ${candidate.name}` })).toBeVisible()
    const FIRST = 'How did you test your Django project?'
    const SECOND = 'What would you check first when an API is slow?'
    const prepared = team.getByRole('list', { name: 'Prepared questions' })
    for (const body of [SECOND, FIRST]) {
      await team.getByRole('button', { name: 'Write a question' }).click()
      const editor = team.getByRole('form', { name: 'New question' })
      await editor.getByLabel('Question', { exact: true }).fill(body)
      await editor.getByRole('button', { name: '+ Add a key point' }).click()
      await editor.getByLabel('Key point 1', { exact: true }).fill(`Guide for the team ${RUN}`)
      await editor.getByRole('button', { name: 'Add question' }).click()
      await expect(prepared.getByText(body)).toBeVisible()
    }
    await team.getByRole('button', { name: 'Move question 2 earlier' }).click()
    await expect(prepared.getByRole('listitem').first()).toContainText(FIRST)

    await team.getByRole('link', { name: 'Back to applicant' }).click()
    await expect(rounds.getByRole('link', { name: 'Prepared questions (2)' })).toBeVisible()
    await rounds.getByRole('button', { name: 'Invite', exact: true }).click()
    await expect(rounds.getByText('2 questions in 30 minutes, one at a time.', { exact: false })).toBeVisible()
    await rounds.getByRole('button', { name: 'Send invitation' }).click()
    await expect(rounds.getByText('Invited', { exact: true })).toBeVisible()

    const page = pages.candidate!
    await page.goto('/candidate/assessments')
    await page.getByRole('link', { name: 'Read and start' }).click()
    await expect(page.getByText('Once you go to the next question, you can’t go back.', { exact: false })).toBeVisible()
    state.interviewId = Number(new URL(page.url()).pathname.split('/').pop())
    page.once('dialog', (d) => void d.accept())
    await page.getByRole('button', { name: 'Start: 30 minutes' }).click()

    // Only the first question has been sent to the browser, and never the guide.
    await expect(page.getByRole('heading', { name: FIRST })).toBeVisible()
    const paper = await page.evaluate(async (id) => (await fetch(`/api/v1/assessments/${id}`)).text(), state.interviewId)
    expect(paper).toContain(FIRST)
    expect(paper).not.toContain(SECOND)
    expect(paper).not.toContain(`Guide for the team ${RUN}`)
    await expect(page.getByRole('button', { name: 'Previous' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Submit', exact: true })).toHaveCount(0)

    // A blank answer is asked about once, because there is no way back.
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('You haven’t answered this question, and you can’t come back to it.', { exact: false })).toBeVisible()
    await page.getByLabel('Your answer').fill('I wrote tests for the views and ran them before each change.')
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByRole('heading', { name: SECOND })).toBeVisible()
    // Reloading stays on the second question; the first can't be changed any more.
    await page.reload()
    await expect(page.getByRole('heading', { name: SECOND })).toBeVisible()
    await expect(page.getByLabel('Progress').getByText('Question 2 of 2')).toBeVisible()
    await page.getByLabel('Your answer').fill('The slowest database query.')
    await page.getByRole('button', { name: 'Review and submit' }).click()
    await page.getByRole('button', { name: 'Submit my answers' }).click()
    await expect(page.getByRole('heading', { name: 'Answers submitted' })).toBeVisible()

    // The first answer went in although the page moved on straight after it was typed.
    await team.goto(`/recruiter/assessments/${state.interviewId}`)
    await expect(team.getByText('I wrote tests for the views and ran them before each change.')).toBeVisible()
    await expect(team.getByText('The slowest database query.')).toBeVisible()
    await expect(team.getByText('2 answers to mark: counted as 0 until you do')).toBeVisible()
  })

  test('another candidate can’t reach this resume or application', async ({ browser }) => {
    const page = await newPage(browser)
    await register(page, 'candidate', outsider)

    for (const path of [
      `/resumes/${state.resumeId}`,
      `/resumes/${state.resumeId}/file`,
      `/applications/${state.applicationId}`,
      `/applications/${state.applicationId}/resume`,
      `/assessments/${state.attemptId}`,
      `/assessments/${state.interviewId}`,
    ]) {
      expect(await apiStatus(page, path), path).toBe(404)
    }
    // And a candidate can't use the admin area at all.
    expect(await apiStatus(page, '/admin/users')).toBe(403)
    await page.goto('/admin')
    await expect(page).toHaveURL(/\/candidate$/)
  })

  test('a tab opened before a new release offers a reload instead of breaking', async ({ browser }) => {
    // Pages download per area, and every build renames those files. Simulate a tab whose files
    // are gone: the candidate area's file fails to download (built app or Vite dev server).
    const page = await newPage(browser)
    const candidateArea = /\/(assets\/candidate-[^/]*\.js|src\/routes\/candidate\.ts)(\?.*)?$/
    await page.route(candidateArea, (route) => route.abort())
    await signIn(page, outsider.email, PASSWORD)
    await expect(page.getByRole('heading', { name: 'HireSense has been updated' })).toBeVisible()

    await page.unroute(candidateArea)
    await page.getByRole('button', { name: 'Reload page' }).click()
    await expect(page.getByText('Your path')).toBeVisible()
  })

  test('an admin sees health and activity, and a suspension signs the account out', async ({ browser }) => {
    const page = (pages.admin = await newPage(browser))
    await signIn(page, admin.email, admin.password)
    await expect(page.getByRole('heading', { name: 'System overview' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Database' })).toBeVisible()

    await page.getByRole('link', { name: 'Accounts' }).first().click()
    await page.getByLabel('Search accounts').fill(candidate.email)
    const row = page.locator('li', { hasText: candidate.email })
    await expect(row).toHaveCount(1)

    await row.getByRole('link', { name: `Activity for ${candidate.name}` }).click()
    // Look in the list of entries, not the filter's <option>s, which carry the same labels.
    const entries = page.getByRole('listitem')
    await expect(entries.filter({ hasText: 'Applied to a job' }).first()).toBeVisible()
    await expect(entries.filter({ hasText: 'Uploaded a resume' }).first()).toBeVisible()
    // The log never holds the note's text or the resume's file name.
    expect(await page.content()).not.toContain(NOTE)
    expect(await page.content()).not.toContain('kiran-demo-resume')

    await page.goBack()
    page.once('dialog', (d) => d.accept())
    await row.getByRole('button', { name: `Suspend ${candidate.name}` }).click()
    await expect(row.getByText('Suspended', { exact: true })).toBeVisible()

    // The candidate's open tab is signed out on its next request, and told why.
    const candidatePage = pages.candidate!
    await candidatePage.goto('/candidate/applications')
    await expect(candidatePage).toHaveURL(/\/login$/)
    await expect(candidatePage.getByText(/has been suspended/)).toBeVisible()
    await candidatePage.getByLabel('Email').fill(candidate.email)
    await candidatePage.getByLabel('Password', { exact: true }).fill(PASSWORD)
    await candidatePage.getByRole('button', { name: 'Sign in' }).click()
    await expect(candidatePage.getByText('This account is suspended.')).toBeVisible()

    // Reactivating lets them back in, to the page they were on when they were signed out.
    page.once('dialog', (d) => d.accept())
    await row.getByRole('button', { name: `Reactivate ${candidate.name}` }).click()
    await expect(row.getByText('Active', { exact: true })).toBeVisible()
    await candidatePage.getByLabel('Email').fill(candidate.email)
    await candidatePage.getByLabel('Password', { exact: true }).fill(PASSWORD)
    await candidatePage.getByRole('button', { name: 'Sign in' }).click()
    await expect(candidatePage).toHaveURL(/\/candidate\/applications$/)
    await expect(candidatePage.getByRole('heading', { name: 'Applications', level: 1 })).toBeVisible()
  })

  test('email links confirm the address and choose a new password', async ({ browser }) => {
    test.skip(!MAIL_COMMAND, 'Set E2E_MAIL_COMMAND to read the emails the app writes to its mail log')
    const page = await newPage(browser)

    // Signing up sent a confirmation link. It works without signing in.
    await page.goto(await mailedLink(outsider.email, '/verify-email'))
    await expect(page.getByRole('heading', { name: 'Email confirmed' })).toBeVisible()

    await page.goto('/login')
    await page.getByRole('link', { name: 'Forgot your password?' }).click()
    // Wait for the new page: the sign-in page has an Email field too, and typing into it just
    // before it's replaced leaves this form empty.
    await expect(page.getByRole('heading', { name: 'Forgot your password?' })).toBeVisible()
    await page.getByLabel('Email').fill(outsider.email)
    await page.getByRole('button', { name: 'Send the link' }).click()
    await expect(page.getByRole('heading', { name: 'Check your email' })).toBeVisible()

    await page.goto(await mailedLink(outsider.email, '/reset-password'))
    await page.getByLabel('New password', { exact: true }).fill(NEW_PASSWORD)
    await page.getByLabel('Confirm new password').fill(NEW_PASSWORD)
    await page.getByRole('button', { name: 'Save new password' }).click()
    await expect(page).toHaveURL(/\/login$/)
    await expect(page.getByText('Your password has been changed.')).toBeVisible()
    await expect(page.getByLabel('Email')).toHaveValue(outsider.email)
    await page.getByLabel('Password', { exact: true }).fill(NEW_PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(page).toHaveURL(/\/candidate$/)

    await page.goto('/account')
    await expect(page.getByText('Confirmed', { exact: true })).toBeVisible()
  })

  test('a candidate changes their password, downloads their data and deletes the account', async () => {
    const page = pages.candidate!
    await page.getByRole('link', { name: /^Your account/ }).click()
    await expect(page.getByRole('heading', { name: 'Account and privacy' })).toBeVisible()

    await page.getByLabel('Current password').fill(PASSWORD)
    await page.getByLabel('New password', { exact: true }).fill(NEW_PASSWORD)
    await page.getByLabel('Confirm new password').fill(NEW_PASSWORD)
    await page.getByRole('button', { name: 'Change password' }).click()
    await expect(page.getByText(/^Password changed\./)).toBeVisible()

    // A zip, straight from the API, with this browser's session.
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Download my data' }).click()])
    expect(download.suggestedFilename()).toMatch(/^hiresense-data-\d{4}-\d{2}-\d{2}\.zip$/)
    expect(readFileSync(await download.path()).subarray(0, 2).toString()).toBe('PK')

    // What goes is listed first: the resume, the analysis and the application the team received.
    await page.getByRole('button', { name: 'Delete my account…' }).click()
    await expect(page.getByText(/^1 application, including the copy/)).toBeVisible()
    await expect(page.getByText(/^2 assessments from hiring teams/)).toBeVisible()
    await page.getByLabel('Your password').fill(NEW_PASSWORD)
    await page.getByLabel(/I understand this deletes my account/).check()
    await page.getByRole('button', { name: 'Delete my account', exact: true }).click()
    await expect(page).toHaveURL(/\/login$/)
    await expect(page.getByText('Your account and its data have been deleted.')).toBeVisible()
    expect(await apiStatus(page, '/me')).toBe(401)

    // The hiring team's copy went with it, and the activity log records the deletion without content.
    expect(await apiStatus(pages.recruiter!, `/recruiter/applications/${state.applicationId}`)).toBe(404)
    const adminPage = pages.admin!
    await adminPage.goto('/admin/activity')
    await expect(adminPage.getByRole('listitem').filter({ hasText: 'Deleted their account' }).first()).toBeVisible()
  })
})
