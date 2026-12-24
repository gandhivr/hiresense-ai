import { useState, type ReactNode } from 'react'
import { Link, useNavigate } from 'react-router'
import { Icon } from '../../components/icons'
import { Skeleton } from '../../components/ui'
import { ApiError } from '../../lib/api'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'
import { WorkingCard } from '../analyses/components'
import type { Analysis } from '../analyses/hooks'
import type { Job } from '../jobs/types'
import { isReading, useResumes } from '../resumes/hooks'
import {
  PIPELINE,
  stageLabel,
  useApply,
  useRetryEstimate,
  type Coverage,
  type Stage,
  type TimelineEntry,
  type Viewer,
} from './hooks'

const TONE: Record<Stage, string> = {
  applied: 'bg-brand-50 text-brand-700 ring-brand-200',
  reviewing: 'bg-sky-50 text-sky-700 ring-sky-200',
  interview: 'bg-teal-50 text-teal-700 ring-teal-200',
  offer: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  rejected: 'bg-slate-100 text-slate-600 ring-slate-200',
  withdrawn: 'bg-slate-100 text-slate-500 ring-slate-200',
}

const DOT: Record<Stage, string> = {
  applied: 'bg-brand-500',
  reviewing: 'bg-sky-500',
  interview: 'bg-teal-500',
  offer: 'bg-emerald-500',
  rejected: 'bg-slate-400',
  withdrawn: 'bg-slate-300',
}

export function StageBadge({ stage, viewer }: { stage: Stage; viewer: Viewer }) {
  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${TONE[stage]}`}>
      <span className={`size-1.5 rounded-full ${DOT[stage]}`} aria-hidden="true" />
      {stageLabel(stage, viewer)}
    </span>
  )
}

/**
 * The path applied → in review → interview → offer, with the stages this application reached.
 * A closed application (not selected, withdrawn) shows where it ended.
 */
export function StageTrack({
  stage,
  timeline = [],
  viewer,
  dark = false,
}: {
  stage: Stage
  timeline?: TimelineEntry[]
  viewer: Viewer
  dark?: boolean
}) {
  const ended = stage === 'rejected' || stage === 'withdrawn'
  const reached = new Set<Stage>([...timeline.map((e) => e.to), stage])
  // An open application is at its stage; a closed one shows the furthest stage it reached, greyed.
  const at = ended ? PIPELINE.reduce((acc, s, i) => (reached.has(s) ? i : acc), 0) : PIPELINE.indexOf(stage)
  const muted = dark ? 'text-white/40' : 'text-slate-400'
  const dotClass = {
    done: 'bg-match-500 text-white',
    current: 'bg-brand-500 text-white shadow-[0_0_0_5px_rgb(118_89_255/0.22)]',
    ended: 'bg-slate-300 text-white',
    future: dark ? 'bg-white/10 text-white/50' : 'bg-slate-100 text-slate-400',
  }

  return (
    <div>
      <ol className="flex items-start" aria-label="Application stages">
        {PIPELINE.map((s, i) => {
          const state: keyof typeof dotClass = i > at ? 'future' : ended ? 'ended' : i === at ? 'current' : 'done'
          return (
            <li
              key={s}
              className="relative flex flex-1 flex-col items-center text-center"
              aria-current={state === 'current' ? 'step' : undefined}
            >
              {i > 0 && (
                <span
                  className={`absolute right-1/2 top-3 h-0.5 w-full -translate-y-1/2 ${
                    state === 'future'
                      ? dark
                        ? 'bg-white/10'
                        : 'bg-slate-200'
                      : ended
                        ? 'bg-slate-300'
                        : 'bg-linear-to-r from-match-400 to-brand-500'
                  }`}
                  aria-hidden="true"
                />
              )}
              <span className={`relative z-10 grid size-6 place-items-center rounded-full text-[11px] font-semibold ${dotClass[state]}`}>
                {state === 'done' || state === 'ended' ? <Icon name="check" className="size-3" /> : i + 1}
              </span>
              <span
                className={`mt-2 text-xs ${state === 'current' ? (dark ? 'font-semibold text-white' : 'font-semibold text-ink-900') : muted}`}
              >
                {stageLabel(s, viewer)}
              </span>
            </li>
          )
        })}
      </ol>
      {ended && (
        <p className={`mt-4 flex items-center justify-center gap-2 text-sm ${dark ? 'text-white/70' : 'text-slate-600'}`}>
          <Icon name="minusCircle" className="size-4" />
          Ended: {stageLabel(stage, viewer)}
        </p>
      )}
    </div>
  )
}

/** The stage changes, oldest first. The team view also says who made each change. */
export function Timeline({ entries, viewer }: { entries: TimelineEntry[]; viewer: Viewer }) {
  return (
    <ol className="space-y-4">
      {entries.map((e, i) => (
        <li key={`${e.to}-${e.at}-${i}`} className="relative flex gap-3 text-sm">
          {i < entries.length - 1 && <span className="absolute left-[5px] top-4 h-full w-px bg-slate-200" aria-hidden="true" />}
          <span className={`relative mt-1.5 size-[11px] shrink-0 rounded-full ring-4 ring-white ${DOT[e.to]}`} aria-hidden="true" />
          <div>
            <p className="text-ink-900">
              {e.from === null
                ? viewer === 'candidate'
                  ? 'You applied'
                  : 'Applied'
                : e.to === 'withdrawn'
                  ? viewer === 'candidate'
                    ? 'You withdrew'
                    : 'Withdrawn by the candidate'
                  : `Moved to ${stageLabel(e.to, viewer)}`}
              {viewer === 'team' && e.by && e.by !== 'candidate' && e.from !== null && (
                <span className="text-slate-500"> · by {e.by}</span>
              )}
            </p>
            <p className="text-xs text-slate-400">{formatDate(e.at)}</p>
          </div>
        </li>
      ))}
    </ol>
  )
}

/** "4 of 5 required skills shown with evidence" as a segmented bar. */
export function CoverageBar({ label, coverage }: { label: string; coverage: Coverage }) {
  if (coverage.total === 0) return null
  const pct = (n: number) => `${(n / coverage.total) * 100}%`
  return (
    <div className="min-w-0">
      <p className="text-xs text-slate-500">
        <span className="font-medium text-slate-700">{label}:</span> {coverage.evidenced} of {coverage.total} shown with evidence
        {coverage.listed > 0 && ` · ${coverage.listed} listed only`}
        {coverage.not_found > 0 && ` · ${coverage.not_found} not found`}
      </p>
      <div className="mt-1.5 flex h-1.5 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
        <span className="h-full bg-match-400" style={{ width: pct(coverage.evidenced) }} />
        <span className="h-full bg-brand-300" style={{ width: pct(coverage.listed) }} />
        <span className="h-full bg-gap-400/70" style={{ width: pct(coverage.not_found) }} />
      </div>
    </div>
  )
}

/**
 * The estimate sent with an application, while it's being calculated or when it couldn't be.
 * Renders `children` (the report) once it's done.
 */
export function EstimateState({
  applicationId,
  analysis,
  children,
}: {
  applicationId: number
  analysis: Analysis | null | undefined
  children: (run: Analysis) => ReactNode
}) {
  const retry = useRetryEstimate()
  if (!analysis) {
    return <p className="text-sm text-slate-500">No estimate was made for this application.</p>
  }
  if (analysis.status === 'queued' || analysis.status === 'running') {
    return (
      <WorkingCard
        title={
          <>
            Calculating the <em className="text-gradient pr-1">estimate</em>
          </>
        }
        steps={['Reading the resume that was sent', 'Checking each of the job’s requirements', 'Explaining the result with quotes']}
      >
        <p className="mt-4 text-xs text-white/45">The application itself has been sent. This part only adds the evidence view.</p>
      </WorkingCard>
    )
  }
  if (analysis.status === 'failed') {
    const message = retry.error instanceof ApiError ? retry.error.message : null
    return (
      <div className={`flex flex-col items-start gap-5 p-6 sm:flex-row sm:p-8 ${card}`}>
        <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-amber-50 text-amber-600 ring-1 ring-amber-200">
          <Icon name="info" />
        </span>
        <div className="space-y-4">
          <div>
            <h3 className="font-display text-2xl text-ink-900">No estimate yet</h3>
            <p className="mt-1 max-w-2xl text-slate-600">{analysis.error_message ?? 'The estimate couldn’t be calculated.'}</p>
            <p className="mt-1 text-sm text-slate-500">The application and its resume are not affected. The resume can be read as it is.</p>
          </div>
          <button className={btn.primary} disabled={retry.isPending} onClick={() => retry.mutate(applicationId)}>
            <Icon name="refresh" className="size-4" /> {retry.isPending ? 'Starting…' : 'Try again'}
          </button>
          {message && (
            <p role="alert" className="text-xs text-red-600">
              {message}
            </p>
          )}
        </div>
      </div>
    )
  }
  return <>{children(analysis)}</>
}

/** Candidate panel on a job page: apply with a read resume, or see the application already sent. */
export function ApplyPanel({ job }: { job: Job }) {
  const navigate = useNavigate()
  const { data: resumes, isLoading } = useResumes()
  const apply = useApply()
  const [chosen, setChosen] = useState<number | null>(null)

  if (job.is_personal) return null

  const mine = job.my_application
  if (mine) {
    return (
      <div className={`p-5 ${card}`}>
        <p className="flex items-center gap-2 font-semibold text-ink-900">
          <Icon name="check" className="size-4 text-match-500" /> You applied
        </p>
        <div className="mt-2 flex flex-wrap items-center gap-2 text-sm text-slate-500">
          <StageBadge stage={mine.stage} viewer="candidate" /> on {formatDate(mine.applied_at)}
        </div>
        <Link to={`/candidate/applications/${mine.id}`} className={`${btn.secondary} mt-4 w-full`}>
          View application <Icon name="arrowRight" className="size-4" />
        </Link>
      </div>
    )
  }
  if (job.status !== 'published') return null

  const ready = resumes?.filter((r) => r.parse_status === 'parsed') ?? []
  const reading = resumes?.some(isReading) ?? false
  const resumeId = chosen ?? ready[0]?.id
  const error =
    apply.error instanceof ApiError
      ? (apply.error.messagesFor('resume_id')[0] ?? apply.error.messagesFor('job')[0] ?? apply.error.message)
      : null
  const org = job.organization?.name ?? 'The hiring team'

  return (
    <div className={`p-5 ${card}`}>
      <p className="flex items-center gap-2 font-semibold text-ink-900">
        <Icon name="briefcase" className="size-4 text-brand-500" /> Apply for this job
      </p>
      {isLoading ? (
        <Skeleton className="mt-4 h-10 w-full" />
      ) : ready.length === 0 ? (
        <p className="mt-3 text-sm text-slate-500">
          {reading ? (
            'Your resume is still being read. You can apply once it shows “Ready”.'
          ) : (
            <>
              You need a resume that has been read first.{' '}
              <Link to="/candidate/resumes" className={btn.link}>
                Upload one
              </Link>
            </>
          )}
        </p>
      ) : (
        <div className="mt-3 space-y-3">
          {ready.length > 1 ? (
            <label className="block text-xs font-medium text-slate-600">
              Resume to send
              <select
                className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:border-brand-400 focus:outline-none"
                value={resumeId}
                onChange={(e) => setChosen(Number(e.target.value))}
              >
                {ready.map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.original_filename}
                  </option>
                ))}
              </select>
            </label>
          ) : (
            <p className="truncate text-sm text-slate-600">
              Resume: <span className="font-medium text-slate-800">{ready[0].original_filename}</span>
            </p>
          )}
          <p className="text-xs leading-relaxed text-slate-500">
            {org} will see your name, email, a copy of this resume, and the estimated match for this job with its evidence. You can
            withdraw at any time.
          </p>
          <button
            className={`${btn.primary} w-full`}
            disabled={apply.isPending || !resumeId}
            onClick={() =>
              resumeId &&
              apply.mutate(
                { jobId: job.id, resumeId },
                { onSuccess: (a) => navigate(`/candidate/applications/${a.id}`) },
              )
            }
          >
            {apply.isPending ? 'Sending…' : 'Apply with this resume'}
          </button>
          {error && (
            <p role="alert" className="text-xs text-red-600">
              {error}
            </p>
          )}
        </div>
      )}
    </div>
  )
}
