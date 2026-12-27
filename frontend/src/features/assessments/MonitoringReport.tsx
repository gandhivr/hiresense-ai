import { formatDuration } from '../../lib/format'
import { card } from '../../lib/styles'
import type { AttemptReview, MonitoringFact } from './hooks'
import { countFacts } from './monitoring'

const detail = (e: MonitoringFact) =>
  [
    e.position !== null && `on question ${e.position + 1}`,
    e.seconds !== null && `${e.type === 'left_page' ? 'away ' : ''}for ${formatDuration(e.seconds)}`,
    e.characters !== null && `${e.characters.toLocaleString()} characters`,
  ]
    .filter(Boolean)
    .join(' · ')

/** What the test page noticed, for the hiring team: totals, then the timeline. Facts, never a verdict. */
export default function MonitoringReport({ attempt: a, monitoring: m }: { attempt: AttemptReview; monitoring: NonNullable<AttemptReview['monitoring']> }) {
  const started = a.started_at ? new Date(a.started_at).getTime() : 0
  const into = (iso: string | null) => (iso ? formatDuration((new Date(iso).getTime() - started) / 1000) : '')
  // Turning the camera on is what they were asked to do: it belongs in the timeline, not the totals.
  const noticed = m.events.filter((e) => e.type !== 'camera_on')
  const cameraNeverOn = m.connected && a.camera && a.status === 'submitted' && noticed.length === m.events.length

  return (
    <section className={`p-5 sm:p-6 ${card}`} aria-labelledby="monitoring-heading">
      <h2 id="monitoring-heading" className="font-display text-3xl text-ink-900">
        During the test
      </h2>
      <p className="mt-2 max-w-3xl text-sm text-slate-600">
        What the candidate’s test page noticed. These are facts, not proof: a notification or a dropped connection can cause them, and a
        phone or a second computer out of the camera’s view can’t be seen. Ask the candidate before drawing a conclusion. Nothing here
        changes the marks.
        {a.camera &&
          ' The camera picture was checked by a program in the candidate’s browser, which can miss a phone or take something else for one. No picture was kept.'}
      </p>

      {!m.connected && (
        <p className="mt-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
          The page never connected to monitoring, so nothing could be recorded.
        </p>
      )}
      {cameraNeverOn && (
        <p className="mt-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
          This test needed the camera, but the page never reported it on.
        </p>
      )}
      {m.connected && noticed.length === 0 && !cameraNeverOn && (
        <p className="mt-4 rounded-xl bg-slate-50 p-3 text-sm text-slate-600">Nothing was noticed.</p>
      )}
      {m.events.length > 0 && (
        <>
          <ul className="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            {countFacts(noticed).map((f) => (
              <li key={f.type} className="flex items-baseline gap-3 rounded-xl bg-slate-50 px-3 py-2.5">
                <span className="font-display text-2xl leading-none text-ink-900">{f.count}×</span>
                <span className="text-sm text-slate-700">
                  {f.label}
                  {f.seconds > 0 && <span className="block text-xs text-slate-500">{formatDuration(f.seconds)} in total</span>}
                </span>
              </li>
            ))}
          </ul>
          <details className="mt-4">
            <summary className="cursor-pointer text-sm font-semibold text-brand-700">Timeline</summary>
            <ol className="mt-3 max-h-96 space-y-2 overflow-y-auto border-l-2 border-slate-200 pl-4 text-sm">
              {m.events.map((e) => (
                <li key={e.id} className="flex flex-wrap gap-x-3">
                  <span className="w-28 shrink-0 tabular-nums text-slate-500">{into(e.occurred_at)} in</span>
                  <span className="text-ink-900">{e.label}</span>
                  <span className="text-slate-500">{detail(e)}</span>
                </li>
              ))}
            </ol>
          </details>
        </>
      )}
    </section>
  )
}
