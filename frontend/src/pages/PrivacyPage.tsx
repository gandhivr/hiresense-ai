import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { useMe } from '../auth/useAuth'
import { PageHeader, Skeleton } from '../components/ui'
import { useSite, type Site } from '../features/account/hooks'
import { PROVIDER_NAME } from '../features/ai/hooks'
import { btn, card } from '../lib/styles'

function Block({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-3">
      <h2 className="text-lg font-semibold text-ink-900">{title}</h2>
      <div className="space-y-3 text-[0.95rem] leading-relaxed text-slate-700">{children}</div>
    </section>
  )
}

function aiWriting(site: Site): ReactNode {
  switch (site.ai_writing) {
    case 'off':
      return site.question_ai_provider
        ? 'AI writing about people is switched off here: no resume text or test answers go to a language model.'
        : 'AI writing is switched off here, so nothing is sent to a language model.'
    case 'local':
      return 'AI writing runs on a language model on this installation’s own server. Resume text and test answers don’t leave it.'
    case 'external':
      return (
        <>
          AI writing uses a hosted language model{site.ai_provider ? <>, {PROVIDER_NAME[site.ai_provider] ?? site.ai_provider}</> : null}. When someone asks for AI
          writing, the resume lines, job text or test answers it needs are sent to that provider. The resume’s header (name and contact
          lines) is never sent.
        </>
      )
    default:
      return 'Where AI writing runs couldn’t be checked just now. Ask the site’s admin.'
  }
}

/** How this installation handles data, in plain words. The numbers come from its settings (/site). */
export default function PrivacyPage() {
  const { data: site, isLoading } = useSite()
  const { data: user } = useMe()
  const retention = site ? `${site.activity_retention_days} days` : 'a limited time'
  const contact = site?.privacy_contact

  return (
    <article className="mx-auto max-w-3xl space-y-10">
      <PageHeader
        eyebrow="Privacy"
        title="How HireSense handles your data"
        subtitle="What is kept, who can see it, how long it stays, and what you can do about it."
      />

      <div className={`${card} space-y-10 p-6 sm:p-10`}>
        <Block title="What is kept">
          <ul className="list-disc space-y-2 pl-5">
            <li>
              <strong>Your account:</strong> name, email, role and a scrambled form of your password (never the password itself).
            </li>
            <li>
              <strong>Job seekers:</strong> the resumes you upload, the text and skills read from them, job descriptions you save,
              analyses, applications and any AI writing you ask for.
            </li>
            <li>
              <strong>Hiring teams:</strong> your organization, the jobs you post, and the notes and stages you set on applications.
            </li>
            <li>
              <strong>Assessments:</strong> your answers and their marks. If a hiring team monitors a test, you’re told before you
              start, and the page also records facts such as leaving it, blocked pasting or the Print Screen key. It never uses your
              microphone, and never keeps what you tried to paste. If a test needs your camera, you’re told that too, and your browser asks
              you first. A program in your own browser looks at the picture for a phone, a second person or nobody being there. The
              picture is never sent or saved and no face is recognised; only notes such as “a phone seemed to be in view” are kept. The
              hiring team can ask an AI model to suggest marks for
              written answers and to write notes on a marked test; a person decides every mark. For a written interview, it can ask the
              model to draft questions from the work, projects and skills in the resume you applied with and from the job; a person
              chooses every question. Your name, contact details and what the monitoring recorded aren’t sent to the model.
            </li>
            <li>
              <strong>An activity log:</strong> what was done and when, with the IP address and browser, never the content
              (no resume text, notes or file names). It helps spot misuse and is deleted after {retention}.
            </li>
          </ul>
        </Block>

        <Block title="What matching never uses">
          <p>
            Matching compares skills and experience with a job’s requirements and shows the resume line behind each one. It never
            uses your name, photo, age, gender or address: when a resume is compared with a job, its header with your contact
            details is left out. The score is an estimate to help a person decide, never a pass or fail.
          </p>
        </Block>

        <Block title="Who can see what">
          <ul className="list-disc space-y-2 pl-5">
            <li>Your resumes, analyses and saved jobs are yours alone.</li>
            <li>
              When you apply, the hiring team of that job gets a copy of the resume you chose and the analysis for it. If you
              withdraw, they keep that copy; deleting your account removes it.
            </li>
            <li>Notes a hiring team writes are seen by that team only.</li>
            <li>
              The site’s admins can see accounts and the activity log, so they can help and stop misuse. They can’t see resumes,
              analyses or notes.
            </li>
          </ul>
        </Block>

        <Block title="AI writing">
          {isLoading ? <Skeleton className="h-5 w-3/4" /> : site && <p>{aiWriting(site)}</p>}
          {site?.question_ai_provider && (
            <p>
              Test questions are drafted by a hosted model, {PROVIDER_NAME[site.question_ai_provider] ?? site.question_ai_provider}, from a
              job’s title, skills and duties or a topic the hiring team types. Nothing about any person is sent to it.
            </p>
          )}
          <p>
            AI writing only happens when someone asks for it, or when a hiring team publishes a job and test questions are drafted for it.
            It’s always labelled as AI-written.
          </p>
        </Block>

        <Block title="Cookies and emails">
          <p>
            HireSense sets only the cookies it needs to keep you signed in and to protect forms. There are no ads, trackers or
            analytics. {site ? <>A session ends after {site.session_minutes} minutes without activity.</> : null}
          </p>
          <p>
            Emails are only about your account: a link to confirm your address, and a link to choose a new password when you ask
            for one. Password links work for an hour; confirmation links for a day.
          </p>
        </Block>

        <Block title="Your choices">
          <ul className="list-disc space-y-2 pl-5">
            <li>Delete a resume, a saved job or an analysis at any time; files are removed at once.</li>
            <li>Download everything HireSense keeps for you, as a zip.</li>
            <li>Delete your account, with what it holds. The account page lists exactly what goes and what stays.</li>
          </ul>
          <p>
            {user ? (
              <Link to="/account" className={btn.link}>
                Go to your account page
              </Link>
            ) : (
              <>
                <Link to="/login" className={btn.link}>
                  Sign in
                </Link>{' '}
                to do these from your account page.
              </>
            )}
          </p>
        </Block>

        <Block title="Questions">
          <p>
            {contact ? (
              <>
                Write to{' '}
                <a href={`mailto:${contact}`} className={btn.link}>
                  {contact}
                </a>{' '}
                about anything on this page.
              </>
            ) : (
              'Ask the admin of this HireSense installation about anything on this page.'
            )}{' '}
            This page describes how the software works; whoever runs this installation is responsible for how it is used.
          </p>
        </Block>
      </div>
    </article>
  )
}
