import { useState, type CSSProperties, type ReactNode } from 'react'
import { Link, useNavigate } from 'react-router'
import { Icon, type IconName } from '../../components/icons'
import Orb from '../../components/Orb'
import { Skeleton } from '../../components/ui'
import { ApiError } from '../../lib/api'
import { formatDate } from '../../lib/format'
import { btn } from '../../lib/styles'
import { useCountUp } from '../../lib/useCountUp'
import { SECTION_LABEL, isReading, useResumes, type Evidence } from '../resumes/hooks'
import { useAnalyses, useStartAnalysis, type BreakdownItem, type Finding, type FindingStatus } from './hooks'

/** The estimate as a ring. Animates when its <Reveal> parent scrolls into view. */
export function ScoreRing({ score, className = 'size-44' }: { score: number | null; className?: string }) {
  const shown = useCountUp(score ?? undefined)
  const len = 2 * Math.PI * 46
  return (
    <div className={`relative mx-auto ${className}`}>
      <svg viewBox="0 0 110 110" className="size-full -rotate-90" aria-hidden="true">
        <defs>
          <linearGradient id="report-score-grad" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0" stopColor="#5eead4" />
            <stop offset="1" stopColor="#7659ff" />
          </linearGradient>
        </defs>
        <circle cx="55" cy="55" r="46" fill="none" stroke="rgb(255 255 255 / 0.08)" strokeWidth="9" />
        {score !== null && (
          <circle
            cx="55"
            cy="55"
            r="46"
            fill="none"
            stroke="url(#report-score-grad)"
            strokeWidth="9"
            strokeLinecap="round"
            className="score-arc"
            style={{ '--arc-len': len.toFixed(2), '--arc-off': (len * (1 - score / 100)).toFixed(2) } as CSSProperties}
          />
        )}
      </svg>
      <div className="absolute inset-0 grid place-items-center text-center">
        <div>
          <div className="font-display text-6xl leading-none tabular-nums" aria-hidden="true">
            {score === null ? '—' : shown}
          </div>
          <div className="mt-1 text-[9px] uppercase leading-tight tracking-[0.16em] text-white/50">
            Estimated
            <br />
            match
          </div>
          <span className="sr-only">{score === null ? 'No estimate' : `Estimated match ${score} out of 100`}</span>
        </div>
      </div>
    </div>
  )
}

const round = (n: number) => (Math.abs(n - Math.round(n)) < 0.05 ? Math.round(n).toString() : n.toFixed(1))

/** Breakdown meters: points out of the (re-shared) maximum for each signal. */
export function BreakdownMeters({ items }: { items: BreakdownItem[] }) {
  return (
    <ul className="space-y-4">
      {items.map((b, i) => (
        <li key={b.signal} className={b.included ? '' : 'opacity-55'}>
          <div className="flex items-baseline justify-between gap-3 text-sm">
            <span className="font-medium text-white/85">{b.label}</span>
            <span className="shrink-0 tabular-nums text-white/60">
              {b.included ? (
                <>
                  {round(b.points)}
                  <span className="text-white/35"> / {round(b.max_points)}</span>
                </>
              ) : (
                'not used'
              )}
            </span>
          </div>
          <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-white/[0.07]">
            {b.included && (
              <div
                className="meter-fill h-full rounded-full bg-linear-to-r from-match-400 to-brand-500"
                style={{ '--fill': b.max_points > 0 ? b.points / b.max_points : 0, '--i': i } as CSSProperties}
              />
            )}
          </div>
          <p className="mt-1.5 text-xs leading-relaxed text-white/45">{b.detail}</p>
        </li>
      ))}
    </ul>
  )
}

const STATUS: Record<FindingStatus, { icon: IconName; label: string; chip: string; quote: string }> = {
  matched: { icon: 'check', label: 'Shown with evidence', chip: 'bg-match-400/15 text-match-600', quote: 'border-match-400' },
  weak: { icon: 'text', label: 'Listed only', chip: 'bg-brand-400/15 text-brand-600', quote: 'border-brand-300' },
  missing: { icon: 'minusCircle', label: 'Not found', chip: 'bg-gap-400/20 text-amber-700', quote: 'border-gap-400' },
  unclear: { icon: 'help', label: 'Check by hand', chip: 'bg-slate-200/70 text-slate-600', quote: 'border-slate-300' },
}

export function EvidenceQuote({ evidence, tone = 'border-match-400' }: { evidence: Evidence; tone?: string }) {
  return (
    <figure className={`border-l-2 pl-3 ${tone}`}>
      <blockquote className="text-sm leading-relaxed text-slate-700">“{evidence.text}”</blockquote>
      <figcaption className="mt-0.5 text-[11px] uppercase tracking-[0.12em] text-slate-400">
        {SECTION_LABEL[evidence.section] ?? evidence.section}
        {evidence.page ? ` · page ${evidence.page}` : ''}
      </figcaption>
    </figure>
  )
}

/** One job skill: whether the resume shows it, the quote that shows it, and why. */
export function FindingCard({ finding, coveredBy }: { finding: Finding; coveredBy?: string }) {
  const [open, setOpen] = useState(false)
  const s = STATUS[finding.status]
  const covered = coveredBy !== undefined && (finding.status === 'missing' || finding.status === 'unclear')
  const [first, ...more] = finding.evidence

  return (
    <div
      role="listitem"
      className="rounded-2xl border border-slate-200/80 bg-white/90 p-4 shadow-[0_1px_2px_rgb(15_23_42/0.04)] transition duration-300 hover:border-slate-300 sm:p-5"
    >
      <div className="flex items-start gap-3">
        <span
          className={`mt-0.5 grid size-7 shrink-0 place-items-center rounded-full ${covered ? 'bg-slate-100 text-slate-500' : s.chip}`}
        >
          <Icon name={covered ? 'check' : s.icon} className="size-3.5" />
        </span>
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <h3 className="font-semibold text-ink-900">{finding.skill}</h3>
            <span className="text-[11px] font-medium uppercase tracking-[0.12em] text-slate-400">
              {covered ? `Either/or · met by ${coveredBy}` : s.label}
            </span>
            {!finding.recognized && (
              <span
                className="rounded-md border border-dashed border-slate-300 px-1.5 py-0.5 text-[10px] text-slate-500"
                title="Not in the HireSense skill list; checked word for word"
              >
                exact words
              </span>
            )}
          </div>
          {finding.note && <p className="mt-1 text-sm text-slate-600">{finding.note}</p>}
          {finding.alternatives.length > 0 && !covered && (
            <p className="mt-1 text-xs text-slate-500">Either/or with {finding.alternatives.join(', ')}: one of them is enough.</p>
          )}
          {first && (
            <div className="mt-3">
              <EvidenceQuote evidence={first} tone={s.quote} />
              {more.length > 0 && (
                <>
                  <div className="expand" data-open={open} aria-hidden={!open}>
                    <div>
                      <div className="space-y-3 pt-3">
                        {more.map((e) => (
                          <EvidenceQuote key={e.text} evidence={e} tone={s.quote} />
                        ))}
                      </div>
                    </div>
                  </div>
                  <button
                    type="button"
                    className={`${btn.link} mt-2 inline-flex items-center gap-1 text-xs!`}
                    aria-expanded={open}
                    onClick={() => setOpen((o) => !o)}
                  >
                    {open ? 'Show less' : `${more.length} more ${more.length === 1 ? 'quote' : 'quotes'}`}
                    <Icon name="chevronDown" className={`size-3.5 transition ${open ? 'rotate-180' : ''}`} />
                  </button>
                </>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  )
}

/** Dark "working on it" card with the 3D orb and a sweeping progress light. */
export function WorkingCard({ title, steps, children }: { title: ReactNode; steps: string[]; children?: ReactNode }) {
  return (
    <div
      className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 px-7 py-10 text-white shadow-[0_30px_80px_-40px_rgb(57_37_139/0.7)] sm:px-10"
      role="status"
      aria-live="polite"
    >
      <div
        className="absolute inset-0 -z-10 bg-[radial-gradient(50%_80%_at_80%_40%,rgb(118_89_255/0.4),transparent_70%),radial-gradient(35%_60%_at_5%_100%,rgb(45_212_191/0.2),transparent_70%)]"
        aria-hidden="true"
      />
      <div className="relative z-10 flex flex-col items-center gap-10 md:flex-row">
        <Orb className="size-36 shrink-0 sm:size-44" />
        <div className="w-full max-w-lg">
          <h2 className="font-display text-3xl leading-tight sm:text-4xl">{title}</h2>
          <ol className="mt-6 space-y-3">
            {steps.map((step, i) => (
              <li key={step} className="flex items-center gap-3 text-sm text-white/70">
                <span
                  className="size-2 shrink-0 animate-pulse rounded-full bg-match-400"
                  style={{ animationDelay: `${i * 300}ms` }}
                  aria-hidden="true"
                />
                {step}
              </li>
            ))}
          </ol>
          <div className="mt-7 h-1 overflow-hidden rounded-full bg-white/10" aria-hidden="true">
            <div className="sweep h-full w-1/3 rounded-full bg-linear-to-r from-transparent via-match-300 to-transparent" />
          </div>
          {children}
        </div>
      </div>
    </div>
  )
}

/** Candidate panel on a job page: pick a read resume and start an analysis. */
export function AnalyzePanel({ jobId }: { jobId: number }) {
  const navigate = useNavigate()
  const { data: resumes, isLoading } = useResumes()
  const { data: history } = useAnalyses({ job_id: jobId })
  const start = useStartAnalysis()
  const [chosen, setChosen] = useState<number | null>(null)

  const ready = resumes?.filter((r) => r.parse_status === 'parsed') ?? []
  const reading = resumes?.some(isReading) ?? false
  const resumeId = chosen ?? ready[0]?.id
  const last = history?.data.find((a) => a.status === 'completed')
  const error = start.error instanceof ApiError ? (start.error.messagesFor('resume_id')[0] ?? start.error.message) : null

  return (
    <div className="grain relative overflow-hidden rounded-2xl bg-ink-950 p-5 text-white">
      <div
        className="pointer-events-none absolute -right-10 -top-10 size-32 rounded-full bg-brand-500/45 blur-2xl"
        aria-hidden="true"
      />
      <div className="relative z-10">
        <p className="flex items-center gap-1.5 font-semibold">
          <Icon name="sparkles" className="size-4 text-match-300" /> Check your match
        </p>
        <p className="mt-1 text-xs leading-relaxed text-white/60">
          See which of these skills your resume shows, the quotes behind them, and what’s missing.
        </p>

        {isLoading ? (
          <Skeleton className="mt-4 h-10 w-full" />
        ) : ready.length === 0 ? (
          <p className="mt-4 rounded-xl border border-white/10 bg-white/5 p-3 text-xs text-white/70">
            {reading ? (
              'Your resume is still being read. This usually takes a few seconds.'
            ) : (
              <>
                You need a resume that has been read first.{' '}
                <Link to="/candidate/resumes" className="font-semibold text-match-300 underline-offset-4 hover:underline">
                  Upload one
                </Link>
              </>
            )}
          </p>
        ) : (
          <div className="mt-4 space-y-3">
            {ready.length > 1 && (
              <label className="block text-xs text-white/60">
                Resume
                <select
                  className="mt-1 w-full rounded-xl border border-white/15 bg-white/5 px-3 py-2 text-sm text-white focus:border-match-300 focus:outline-none [&>option]:text-ink-900"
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
            )}
            <button
              className={`${btn.glow} w-full px-4! py-2.5!`}
              disabled={start.isPending || !resumeId}
              onClick={() =>
                resumeId &&
                start.mutate({ resume_id: resumeId, job_id: jobId }, { onSuccess: (a) => navigate(`/candidate/analyses/${a.id}`) })
              }
            >
              {start.isPending ? 'Starting…' : 'Analyse my resume'}
              <Icon name="arrowRight" className="size-4" />
            </button>
            {error && (
              <p role="alert" className="text-xs text-red-300">
                {error}
              </p>
            )}
          </div>
        )}

        {last && (
          <Link
            to={`/candidate/analyses/${last.id}`}
            className="mt-4 flex items-center justify-between rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-xs text-white/70 transition hover:border-white/25 hover:text-white"
          >
            <span>
              Last estimate <span className="font-semibold text-white">{last.score ?? '—'}</span> · {formatDate(last.completed_at)}
            </span>
            <Icon name="arrowRight" className="size-3.5" />
          </Link>
        )}
        <p className="mt-3 text-[11px] text-white/40">An estimate with evidence, never a pass or fail.</p>
      </div>
    </div>
  )
}
