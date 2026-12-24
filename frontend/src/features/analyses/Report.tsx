import type { ReactNode } from 'react'
import Reveal from '../../components/Reveal'
import { Icon } from '../../components/icons'
import { card } from '../../lib/styles'
import { BreakdownMeters, FindingCard, ScoreRing } from './components'
import type { Analysis, Finding } from './hooks'

/** Who is reading: the wording changes ("your resume" vs "the candidate's"), the evidence doesn't. */
export type Audience = 'candidate' | 'recruiter'

/** Which matched skill met an either/or requirement, for findings that weren't found themselves. */
function coveredBy(f: Finding, all: Finding[]): string | undefined {
  return all.find((o) => f.alternatives.includes(o.skill) && (o.status === 'matched' || o.status === 'weak'))?.skill
}

export interface ReportParts {
  gaps: Finding[]
  listedOnly: Finding[]
}

/**
 * The explained estimate: score and breakdown, every job skill with its evidence, the closest
 * experience lines and how it is calculated. `aside` (split layout) adds a side column, for
 * example next steps for a candidate; without it the report is a single column.
 */
export function AnalysisReport({
  run,
  audience,
  aside,
}: {
  run: Analysis
  audience: Audience
  aside?: (parts: ReportParts) => ReactNode
}) {
  const findings = run.findings ?? []
  const required = findings.filter((f) => f.requirement === 'required')
  const preferred = findings.filter((f) => f.requirement === 'preferred')
  const gaps = required.filter((f) => (f.status === 'missing' || f.status === 'unclear') && !coveredBy(f, findings))
  const listedOnly = findings.filter((f) => f.status === 'weak')
  const count = (status: Finding['status']) => required.filter((f) => f.status === status).length
  // The "never a pass or fail" disclaimer always sits under the score; other notes are listed below it.
  const disclaimer =
    run.notes.find((n) => /pass or fail/i.test(n)) ?? 'This is an estimate to help a person decide. It is never a pass or fail.'
  const otherNotes = run.notes.filter((n) => n !== disclaimer)

  const groups = (
    <div className="space-y-10">
      <FindingGroup title="Required skills" findings={required} all={findings} />
      {preferred.length > 0 && <FindingGroup title="Preferred skills" findings={preferred} all={findings} />}
    </div>
  )
  const extras = (
    <>
      {run.relevance_pairs.length > 0 && <ClosestLines run={run} />}
      <HowCalculated run={run} audience={audience} />
    </>
  )

  return (
    <div className="space-y-10">
      <Reveal>
        <section
          className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 p-6 text-white shadow-[0_40px_100px_-40px_rgb(57_37_139/0.75)] sm:p-9"
          aria-label="Estimated match"
        >
          <div
            className="absolute inset-0 -z-10 bg-[radial-gradient(45%_70%_at_15%_30%,rgb(118_89_255/0.38),transparent_70%),radial-gradient(40%_60%_at_100%_100%,rgb(45_212_191/0.16),transparent_70%)]"
            aria-hidden="true"
          />
          <div className="relative z-10 grid items-center gap-10 md:grid-cols-[auto_1fr]">
            <div className="text-center">
              <ScoreRing score={run.score} />
              <p className="mt-4 text-xs text-white/50">out of 100</p>
            </div>
            <div>
              <BreakdownMeters items={run.breakdown} />
            </div>
          </div>
          <div className="relative z-10 mt-8 flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-white/10 pt-5 text-sm text-white/70">
            <span className="flex items-center gap-2">
              <span className="size-2 rounded-full bg-match-400" /> {count('matched')} required shown with evidence
            </span>
            <span className="flex items-center gap-2">
              <span className="size-2 rounded-full bg-brand-400" /> {count('weak')} listed only
            </span>
            <span className="flex items-center gap-2">
              <span className="size-2 rounded-full bg-gap-400" /> {gaps.length} not found
            </span>
          </div>
          <p className="relative z-10 mt-4 flex items-center gap-2 text-xs text-white/55">
            <Icon name="scale" className="size-4 shrink-0 text-match-300" />
            {disclaimer}
          </p>
        </section>
      </Reveal>

      {otherNotes.length > 0 && (
        <ul className="space-y-2">
          {otherNotes.map((n) => (
            <li key={n} className="flex gap-2 rounded-xl border border-brand-200/70 bg-brand-50/60 px-3.5 py-2.5 text-sm text-brand-900">
              <Icon name="info" className="mt-0.5 size-4 shrink-0 text-brand-500" />
              {n}
            </li>
          ))}
        </ul>
      )}

      {aside ? (
        <div className="grid gap-10 lg:grid-cols-[1.35fr_1fr]">
          {groups}
          <aside className="space-y-6 lg:sticky lg:top-24 lg:h-fit">
            {aside({ gaps, listedOnly })}
            {extras}
          </aside>
        </div>
      ) : (
        <>
          {groups}
          <div className="grid gap-6 md:grid-cols-2">{extras}</div>
        </>
      )}
    </div>
  )
}

function FindingGroup({ title, findings, all }: { title: string; findings: Finding[]; all: Finding[] }) {
  return (
    <section>
      <h2 className="mb-4 flex items-center gap-3 text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
        {title}
        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] tracking-normal text-slate-500">{findings.length}</span>
      </h2>
      {findings.length === 0 ? (
        <p className="text-sm text-slate-500">The job lists none.</p>
      ) : (
        <div className="space-y-3" role="list">
          {findings.map((f, i) => (
            <Reveal key={f.skill} delay={Math.min(i, 6) * 60}>
              <FindingCard finding={f} coveredBy={coveredBy(f, all)} />
            </Reveal>
          ))}
        </div>
      )}
    </section>
  )
}

function ClosestLines({ run }: { run: Analysis }) {
  return (
    <section className={`h-fit p-5 sm:p-6 ${card}`}>
      <h2 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Closest experience</h2>
      <p className="mt-1 text-xs text-slate-500">The job’s responsibilities next to the resume lines most like them.</p>
      <ul className="mt-4 space-y-4">
        {run.relevance_pairs.slice(0, 3).map((p) => (
          <li key={p.responsibility + p.resume_line} className="space-y-1.5 text-sm">
            <p className="text-slate-500">Job: {p.responsibility}</p>
            <p className="border-l-2 border-match-400 pl-3 text-slate-800">“{p.resume_line}”</p>
            <div className="flex items-center gap-2 text-[11px] text-slate-400">
              <span className="h-1 w-24 overflow-hidden rounded-full bg-slate-100">
                <span
                  className="block h-full rounded-full bg-linear-to-r from-match-400 to-brand-500"
                  style={{ width: `${Math.round(Math.min(1, p.similarity / 0.45) * 100)}%` }}
                />
              </span>
              word overlap {p.similarity.toFixed(2)}
            </div>
          </li>
        ))}
      </ul>
    </section>
  )
}

function HowCalculated({ run, audience }: { run: Analysis; audience: Audience }) {
  const mine = audience === 'candidate'
  return (
    <details className={`group h-fit p-5 sm:p-6 ${card}`}>
      <summary className="flex cursor-pointer list-none items-center justify-between gap-3 font-semibold text-ink-900">
        How this estimate is calculated
        <Icon name="chevronDown" className="size-4 text-slate-400 transition group-open:rotate-180" />
      </summary>
      <div className="mt-4 space-y-3 text-sm leading-relaxed text-slate-600">
        <p>Four parts, each worth a share of 100:</p>
        <ul className="space-y-1.5">
          {run.breakdown.map((b) => (
            <li key={b.signal} className="flex justify-between gap-3">
              <span>{b.label}</span>
              <span className="tabular-nums text-slate-500">
                {Math.round(b.weight * 100)}%
                {b.included && Math.abs(b.applied_weight - b.weight) > 0.005 && ` → ${Math.round(b.applied_weight * 100)}%`}
                {!b.included && ' → not used'}
              </span>
            </li>
          ))}
        </ul>
        <p>When a part can’t be checked (for example, the job asks for no education), it’s left out and its share is spread over the others.</p>
        <p>
          A skill shown in work experience, a project or a certification counts fully. A skill that only appears in a list or
          summary counts half. Skills {mine ? 'you' : 'the candidate'} added {mine ? 'yourself' : 'themselves'} count as listed.
          When the job accepts one of several skills, the best one counts, once.
        </p>
        <p>
          {mine ? 'Your' : 'The candidate’s'} name, contact details and personal information are never part of the calculation.
        </p>
        <p className="font-medium text-slate-700">
          {mine
            ? 'It’s an estimate to help you decide. It is never a pass or fail.'
            : 'It’s an estimate to help you review. It is never a pass or fail, and HireSense doesn’t rank applicants.'}
        </p>
        <p className="text-xs text-slate-400">
          Scoring {run.versions.score ?? '—'} · skill list {run.versions.taxonomy ?? '—'} · reader {run.versions.parser ?? '—'}
        </p>
      </div>
    </details>
  )
}
