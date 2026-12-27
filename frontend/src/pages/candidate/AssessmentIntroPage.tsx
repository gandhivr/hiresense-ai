import type { ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { AttemptStatusChip } from '../../features/assessments/components'
import { useMyAssessment, useStartAssessment, type Attempt } from '../../features/assessments/hooks'
import { ApiError } from '../../lib/api'
import { formatDateTime } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** An assessment before (and after) it's taken (/candidate/assessments/:id): what it is, the rules, and Start. */
export default function AssessmentIntroPage() {
  const id = Number(useParams().id)
  const { data, isLoading, error } = useMyAssessment(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-1/2" />
        <Skeleton className="h-64 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This assessment isn’t available">The invitation may have been cancelled, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!data) return null
  const a = data.attempt

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow={[a.job?.title, a.job?.organization].filter(Boolean).join(' · ') || 'Assessment'}
        title={a.round.title}
        subtitle={<AttemptStatusChip status={a.status} viewer="candidate" />}
        actions={
          <>
            <Link to="/candidate/assessments" className={btn.secondary}>
              All assessments
            </Link>
            <Link to={`/candidate/applications/${a.application_id}`} className={btn.secondary}>
              Your application
            </Link>
          </>
        }
      />

      <div className="grid gap-6 lg:grid-cols-[1.3fr_1fr] lg:items-start">
        <section
          className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 px-6 py-8 text-white shadow-[0_30px_80px_-40px_rgb(57_37_139/0.7)] sm:px-10"
          aria-label="This assessment"
        >
          <div
            className="absolute inset-0 -z-10 bg-[radial-gradient(50%_80%_at_90%_20%,rgb(118_89_255/0.4),transparent_70%),radial-gradient(35%_60%_at_0%_100%,rgb(45_212_191/0.18),transparent_70%)]"
            aria-hidden="true"
          />
          <div className="relative z-10">
            <p className="text-xs font-semibold uppercase tracking-[0.2em] text-match-300">{a.round.type_label} round</p>
            <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3">
              <Big value={`${a.round.minutes}`} unit="minutes" />
              <Big value={a.question_count ? `${a.question_count}` : '—'} unit="questions" />
              <Big value="1" unit="attempt" />
            </div>
            {a.try_number > 1 && (a.status === 'invited' || a.status === 'in_progress') && (
              <p className="mt-6 text-sm leading-relaxed text-white/85">
                This is a retest (try {a.try_number}). It starts from the beginning. The hiring team keeps your earlier answers and can read both.
              </p>
            )}
            {a.round.instructions && (
              <div className="mt-6 rounded-2xl bg-white/5 p-4 ring-1 ring-white/10">
                <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-white/50">From the hiring team</p>
                <p className="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-white/85">{a.round.instructions}</p>
              </div>
            )}
            <div className="mt-6">
              <Action attempt={a} />
            </div>
          </div>
        </section>

        <section className={`p-6 ${card}`} aria-labelledby="rules-heading">
          <h2 id="rules-heading" className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
            Before you start
          </h2>
          <ul className="mt-4 space-y-3 text-sm leading-relaxed text-slate-700">
            <Rule icon="history">
              The timer starts when you press Start and keeps running if you close the page. Allow {a.round.minutes} minutes without
              interruptions.
            </Rule>
            {a.one_at_a_time ? (
              <>
                <Rule icon="check">
                  You see one question at a time. Answers save as you type. Once you go to the next question, you can’t go back.
                </Rule>
                <Rule icon="file">
                  Some questions may be about your resume or this job. An AI model may have helped to write them; a person on the hiring
                  team chose each one.
                </Rule>
              </>
            ) : (
              <Rule icon="check">Answers save as you go. You can move between questions and change them until you submit.</Rule>
            )}
            <Rule icon="lock">When time runs out, the answers you’ve saved are submitted for you.</Rule>
            <Rule icon="info">
              A person on the hiring team marks your written answers. An AI model may suggest marks to them, but it never decides, and it isn’t
              given your name.
            </Rule>
            <Rule icon="userCheck">Work on your own, without other people, AI tools or answers from the web. The hiring team wants to see how you think.</Rule>
            {a.monitored && (
              <>
                <Rule icon="eyeOff">
                  This test is monitored. It asks for full screen, and copying, pasting and right-click are off. Your name appears faintly
                  across the page.
                </Rule>
                <Rule icon="info">
                  The page records when you leave it or full screen and for how long, blocked copying or pasting, the Print Screen key,
                  text that appears all at once, a second screen, and opening the test in another window. The hiring team sees this next to
                  your answers and decides what it means. Your camera, microphone and other tabs are never used or seen, and what you tried
                  to paste isn’t kept.
                </Rule>
              </>
            )}
            <Rule icon="shield">
              We record when you start and submit, and your answers. The hiring team sees your answers and marks them; you don’t see
              marks here.
            </Rule>
          </ul>
          <p className="mt-5 text-xs text-slate-500">
            Need adjustments, such as extra time{a.monitored ? ' or a test without monitoring' : ''}? Ask the hiring team before you start; they can give it with the invitation.
          </p>
        </section>
      </div>
    </article>
  )
}

function Big({ value, unit }: { value: string; unit: string }) {
  return (
    <div>
      <p className="font-display text-5xl leading-none">{value}</p>
      <p className="mt-1 text-xs uppercase tracking-[0.16em] text-white/50">{unit}</p>
    </div>
  )
}

function Rule({ icon, children }: { icon: 'history' | 'check' | 'file' | 'lock' | 'userCheck' | 'shield' | 'eyeOff' | 'info'; children: ReactNode }) {
  return (
    <li className="flex gap-3">
      <Icon name={icon} className="mt-0.5 size-4 shrink-0 text-brand-500" />
      <span>{children}</span>
    </li>
  )
}

function Action({ attempt: a }: { attempt: Attempt }) {
  const start = useStartAssessment(a.id)
  const navigate = useNavigate()
  const error = start.error instanceof ApiError ? (Object.values(start.error.fieldErrors)[0]?.[0] ?? start.error.message) : null

  if (a.status === 'in_progress') {
    return (
      <div className="space-y-2">
        <p className="text-sm text-white/70">You started {formatDateTime(a.started_at)}. Time ends {formatDateTime(a.deadline_at)}.</p>
        <Link to={`/candidate/assessments/${a.id}/take`} className={btn.glow}>
          Continue <Icon name="arrowRight" className="size-4" />
        </Link>
      </div>
    )
  }
  if (a.status === 'submitted') {
    return (
      <p className="text-sm text-white/75">
        Submitted {formatDateTime(a.submitted_at)}
        {a.submitted_by === 'time_up' ? ', when the time ran out' : ''}. The hiring team reads your answers and decides the next step.
      </p>
    )
  }
  if (a.status === 'expired') {
    return (
      <p className="text-sm text-white/75">
        This invitation expired {formatDateTime(a.available_until)} without being started. If you’d still like to take it, ask the hiring
        team to send a new one.
      </p>
    )
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-white/70">Start by {formatDateTime(a.available_until)}.</p>
      <button
        className={btn.glow}
        disabled={start.isPending}
        onClick={() =>
          window.confirm(`Start now? You’ll have ${a.round.minutes} minutes, and the timer can’t be paused.`) &&
          start.mutate(undefined, { onSuccess: () => navigate(`/candidate/assessments/${a.id}/take`) })
        }
      >
        {start.isPending ? 'Starting…' : `Start: ${a.round.minutes} minutes`}
      </button>
      {error && (
        <p role="alert" className="text-sm text-red-300">
          {error}
        </p>
      )}
    </div>
  )
}
