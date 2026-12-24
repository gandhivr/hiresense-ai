import { useQuery } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { useMe } from '../auth/useAuth'
import { Icon, type IconName } from '../components/icons'
import Orb from '../components/Orb'
import TiltCard from '../components/TiltCard'
import { Skeleton } from '../components/ui'
import { api } from '../lib/api'
import { btn } from '../lib/styles'
import { useCountUp } from '../lib/useCountUp'

function useDashboard<T>(role: 'candidate' | 'recruiter') {
  return useQuery({
    queryKey: ['dashboard', role],
    queryFn: () => api<{ data: T }>(`/${role}/dashboard`).then((r) => r.data),
  })
}

function greeting() {
  const h = new Date().getHours()
  return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'
}

/** Dark welcome banner with the CSS 3D orb. */
function WelcomeBanner({ title, subtitle, actions }: { title: ReactNode; subtitle: ReactNode; actions?: ReactNode }) {
  return (
    <div className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 px-7 py-9 text-white shadow-[0_30px_80px_-40px_rgb(57_37_139/0.7)] sm:px-10 sm:py-11">
      <div
        className="absolute inset-0 -z-10 bg-[radial-gradient(50%_80%_at_85%_50%,rgb(118_89_255/0.45),transparent_70%),radial-gradient(30%_60%_at_0%_100%,rgb(45_212_191/0.18),transparent_70%)]"
        aria-hidden="true"
      />
      <div className="relative z-10 flex items-center justify-between gap-8">
        <div className="max-w-xl">
          <p className="text-xs font-semibold uppercase tracking-[0.22em] text-match-300">{greeting()}</p>
          <h1 className="mt-3 font-display text-4xl leading-[1.05] tracking-tight sm:text-5xl">{title}</h1>
          <p className="mt-3 text-white/65">{subtitle}</p>
          {actions && <div className="mt-7 flex flex-wrap gap-3">{actions}</div>}
        </div>
        <Orb className="hidden size-40 shrink-0 md:block lg:mr-6 lg:size-48" />
      </div>
    </div>
  )
}

function Stat({
  label,
  value,
  icon,
  to,
  hint,
}: {
  label: string
  value: number | undefined
  icon: IconName
  to?: string
  hint?: string
}) {
  const shown = useCountUp(value)
  const body = (
    <div className="flex h-full flex-col rounded-3xl border border-slate-200/80 bg-white/90 p-6 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_12px_32px_-18px_rgb(15_23_42/0.18)] transition-colors duration-300 group-hover:border-brand-200">
      <div className="flex items-center justify-between">
        <span className="grid size-10 place-items-center rounded-2xl bg-brand-50 text-brand-600 transition duration-300 group-hover:bg-ink-900 group-hover:text-white">
          <Icon name={icon} />
        </span>
        {to && (
          <Icon
            name="arrowRight"
            className="size-4 text-slate-300 transition duration-300 ease-out-expo group-hover:translate-x-1 group-hover:text-brand-500"
          />
        )}
      </div>
      <p className="mt-6 text-sm text-slate-500">{label}</p>
      {shown === undefined ? (
        <Skeleton className="mt-2 h-10 w-16" />
      ) : (
        <p className="mt-1 font-display text-5xl leading-none tabular-nums text-ink-900">{shown}</p>
      )}
      {hint && <p className="mt-3 text-xs text-slate-400">{hint}</p>}
    </div>
  )
  return (
    <TiltCard className="group h-full rounded-3xl">
      {to ? (
        <Link to={to} className="block h-full rounded-3xl">
          {body}
        </Link>
      ) : (
        body
      )}
    </TiltCard>
  )
}

function Steps({ items }: { items: { title: string; text: string; done: boolean; to?: string; soon?: boolean }[] }) {
  return (
    <ol className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
      {items.map((s, i) => (
        <li
          key={s.title}
          className={`relative rounded-3xl border p-6 ${
            s.done ? 'border-match-400/30 bg-teal-50/60' : 'border-slate-200/80 bg-white/70'
          }`}
        >
          <div className="flex items-center gap-3">
            <span
              className={`grid size-8 place-items-center rounded-full text-sm font-semibold ${
                s.done ? 'bg-match-500 text-white' : 'bg-slate-100 text-slate-500'
              }`}
            >
              {s.done ? <Icon name="check" className="size-4" /> : i + 1}
            </span>
            <h3 className="font-semibold text-ink-900">{s.title}</h3>
            {s.soon && (
              <span className="ml-auto rounded-full bg-brand-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-brand-600">
                Soon
              </span>
            )}
          </div>
          <p className="mt-3 text-sm leading-relaxed text-slate-600">{s.text}</p>
          {s.to && !s.done && (
            <Link to={s.to} className={`${btn.link} mt-4 inline-flex items-center gap-1`}>
              Start <Icon name="arrowRight" className="size-3.5" />
            </Link>
          )}
        </li>
      ))}
    </ol>
  )
}

interface CandidateStats {
  resumes: number
  parsed_resumes: number
  job_targets: number
  open_jobs: number
  analyses: number
  applications: number
  active_applications: number
  latest_analysis: { id: number; score: number | null; job_title: string; completed_at: string | null } | null
}

export function CandidateDashboard() {
  const { data: user } = useMe()
  const { data } = useDashboard<CandidateStats>('candidate')
  const firstName = user?.name.split(' ')[0]
  const latest = data?.latest_analysis

  return (
    <section className="space-y-8">
      <WelcomeBanner
        title={
          <>
            Welcome back, <em className="text-gradient pr-1">{firstName}</em>
          </>
        }
        subtitle="Upload a resume and pick a job to see matched skills, the evidence behind them, and your gaps."
        actions={
          <>
            <Link to="/candidate/resumes" className={btn.glow}>
              <Icon name="upload" className="size-4" />
              Upload a resume
            </Link>
            <Link to="/candidate/jobs" className={btn.ghostDark}>
              Browse jobs
            </Link>
          </>
        }
      />
      {latest && (
        <Link
          to={`/candidate/analyses/${latest.id}`}
          className="group flex items-center gap-5 rounded-3xl border border-slate-200/80 bg-white/90 p-5 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_12px_32px_-18px_rgb(15_23_42/0.18)] transition duration-300 hover:-translate-y-0.5 hover:border-brand-200"
        >
          <span className="grid size-16 shrink-0 place-items-center rounded-2xl bg-ink-950 font-display text-3xl tabular-nums text-white shadow-lg shadow-brand-900/25">
            {latest.score ?? '—'}
          </span>
          <span className="min-w-0 flex-1">
            <span className="block text-xs uppercase tracking-[0.16em] text-slate-400">Latest estimated match</span>
            <span className="block truncate font-semibold text-ink-900">{latest.job_title}</span>
            <span className="block text-sm text-slate-500">See the evidence, the gaps and what to do next</span>
          </span>
          <Icon
            name="arrowRight"
            className="size-5 shrink-0 text-slate-300 transition duration-300 ease-out-expo group-hover:translate-x-1 group-hover:text-brand-500"
          />
        </Link>
      )}
      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
        <Stat label="Resumes" value={data?.resumes} icon="file" to="/candidate/resumes" hint="Up to 5 PDFs, private to you" />
        <Stat label="Open jobs" value={data?.open_jobs} icon="briefcase" to="/candidate/jobs" hint="Published by recruiters" />
        <Stat label="Analyses" value={data?.analyses} icon="sparkles" to="/candidate/analyses" hint="Estimates with evidence" />
        <Stat
          label="Applications"
          value={data?.applications}
          icon="userCheck"
          to="/candidate/applications"
          hint={data ? `${data.active_applications} still in progress` : undefined}
        />
      </div>
      <div>
        <h2 className="mb-4 text-sm font-semibold uppercase tracking-[0.16em] text-slate-500">Your path</h2>
        <Steps
          items={[
            {
              title: 'Upload your resume',
              text: 'A PDF up to 5 MB, read automatically. Check the skills found and correct anything wrong.',
              done: (data?.parsed_resumes ?? 0) > 0,
              to: '/candidate/resumes',
            },
            {
              title: 'Choose a job',
              text: 'Pick a published job, or save a description from any other site.',
              done: (data?.job_targets ?? 0) > 0 || (data?.analyses ?? 0) > 0,
              to: '/candidate/jobs',
            },
            {
              title: 'See your match',
              text: 'Matched skills with evidence, weak spots and gaps, in one view. On any job page, choose “Analyse my resume”.',
              done: (data?.analyses ?? 0) > 0,
              to: '/candidate/jobs',
            },
            {
              title: 'Apply',
              text: 'Send a resume to a published job and follow each stage. The hiring team sees the same evidence you do.',
              done: (data?.applications ?? 0) > 0,
              to: '/candidate/jobs',
            },
          ]}
        />
      </div>
    </section>
  )
}

export function RecruiterDashboard() {
  const { data: user } = useMe()
  const { data } = useDashboard<{
    organization: string | null
    jobs: number
    published_jobs: number
    draft_jobs: number
    applications: number
    new_applications: number
    in_interview: number
  }>('recruiter')
  const org = data?.organization ?? user?.organization?.name

  return (
    <section className="space-y-8">
      <WelcomeBanner
        title={
          <>
            Hiring at <em className="text-gradient pr-1">{org ?? 'your team'}</em>
          </>
        }
        subtitle="Post structured jobs, then read each applicant’s evidence, keep notes and move them through your stages. You decide; nothing is ranked or rejected automatically."
        actions={
          <>
            <Link to="/recruiter/jobs/new" className={btn.glow}>
              <Icon name="plus" className="size-4" />
              New job
            </Link>
            <Link to="/recruiter/jobs" className={btn.ghostDark}>
              Manage jobs
            </Link>
          </>
        }
      />
      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
        <Stat label="Published jobs" value={data?.published_jobs} icon="briefcase" to="/recruiter/jobs" hint="Visible to candidates" />
        <Stat label="Drafts" value={data?.draft_jobs} icon="layers" to="/recruiter/jobs" hint="Only your team can see these" />
        <Stat
          label="New applications"
          value={data?.new_applications}
          icon="users"
          to="/recruiter/jobs"
          hint={data ? `${data.applications} in total · open a job to review` : undefined}
        />
        <Stat label="In interview" value={data?.in_interview} icon="userCheck" to="/recruiter/jobs" hint="Moved there by your team" />
      </div>
    </section>
  )
}

export function NotFoundPage() {
  return (
    <div className="py-24 text-center">
      <p className="font-display text-8xl text-slate-200">404</p>
      <h1 className="mt-4 font-display text-4xl text-ink-900">This page wandered off.</h1>
      <p className="mt-2 text-slate-500">The link may be old, or the page may have moved.</p>
      <Link to="/" className={`${btn.primary} mt-8`}>
        Go home
      </Link>
    </div>
  )
}
