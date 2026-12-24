import { Icon } from '../../components/icons'
import { btn, card } from '../../lib/styles'
import { EvidenceQuote } from '../analyses/components'
import type { Analysis } from '../analyses/hooks'
import { AiFailedNote, AiLabel, AiNotReady, AiWriting } from './components'
import { aiErrorMessage, isWritingAi, useAiStatus, useCreateGeneration, useGeneration, type AiGeneration, type Summary } from './hooks'

const GAP_LABEL = { missing: 'Not found', weak: 'Listed only', unclear: 'Check by hand' } as const

/**
 * A short, AI-written summary of the evidence for the hiring team. It words the estimate's findings
 * and quotes; it doesn't rank, score or recommend. Hidden when AI writing is off and none was written.
 */
export default function SummaryCard({
  applicationId,
  analysis,
  latest,
}: {
  applicationId: number
  analysis: Analysis | null | undefined
  latest: AiGeneration | null | undefined
}) {
  const { data: status } = useAiStatus()
  const create = useCreateGeneration()
  const id = create.data?.id ?? latest?.id
  const { data: generation } = useGeneration(id, create.data ?? latest)
  const error = aiErrorMessage(create.error)

  if (!status || analysis?.status !== 'completed') return null
  if (!status.enabled && !generation) return null

  const writing = isWritingAi(generation)
  const start = () => create.mutate({ kind: 'recruiter_summary', applicationId })

  return (
    <section className={`overflow-hidden ${card}`} aria-labelledby="ai-summary-title">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 bg-linear-to-r from-brand-50/70 via-white to-match-200/10 px-5 py-4 sm:px-6">
        <div>
          <h2 id="ai-summary-title" className="flex items-center gap-2 font-semibold text-ink-900">
            <Icon name="sparkles" className="size-4 text-brand-500" /> Summary of the evidence
          </h2>
          <p className="mt-1 max-w-2xl text-xs text-slate-500">
            The overview comes straight from the estimate below; the notes under it are written by an AI model and checked against
            it. Nothing here ranks, scores or recommends. Read the quotes and the resume before you decide.
          </p>
        </div>
        {status.ready && !writing && (
          <button className={generation ? btn.secondary : btn.primary} disabled={create.isPending} onClick={start}>
            <Icon name={generation ? 'refresh' : 'sparkles'} className="size-4" />
            {create.isPending ? 'Starting…' : generation ? 'Write again' : 'Write summary'}
          </button>
        )}
      </div>

      <div className="space-y-4 px-5 py-5 sm:px-6">
        {status.enabled && !status.ready && <AiNotReady status={status} />}
        {error && (
          <p role="alert" className="text-sm text-red-600">
            {error}
          </p>
        )}
        {!generation && status.ready && (
          <p className="text-sm text-slate-500">
            An overview of what the resume shows for this job and what it doesn’t, short notes tied to quotes, and questions to ask in
            an interview.
          </p>
        )}
        {writing && <AiWriting title="Summarising the evidence…" />}
        {generation?.status === 'failed' && <AiFailedNote message={generation.error_message} />}
        {generation?.status === 'completed' && generation.summary && <SummaryBody generation={generation} summary={generation.summary} />}
      </div>
    </section>
  )
}

function SummaryBody({ generation, summary }: { generation: AiGeneration; summary: Summary }) {
  return (
    <div className="space-y-5">
      {summary.text && (
        <div className="rounded-xl border border-slate-200/80 bg-slate-50/70 p-4">
          <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Overview · from the estimate</p>
          <p className="mt-1.5 max-w-3xl text-sm leading-relaxed text-slate-700">{summary.text}</p>
        </div>
      )}
      <AiLabel generation={generation} />
      <div className="grid gap-5 md:grid-cols-2">
        {summary.strengths.length > 0 && (
          <div>
            <h3 className="text-xs font-semibold uppercase tracking-[0.16em] text-match-600">Shown in the resume</h3>
            <ul className="mt-3 space-y-4">
              {summary.strengths.map((s) => (
                <li key={s.skill + s.point}>
                  <p className="text-sm">
                    <span className="font-semibold text-ink-900">{s.skill}</span>
                    {s.point && <span className="text-slate-600"> · {s.point}</span>}
                  </p>
                  {s.evidence && (
                    <div className="mt-2">
                      <EvidenceQuote evidence={s.evidence} />
                    </div>
                  )}
                </li>
              ))}
            </ul>
          </div>
        )}
        {summary.gaps.length > 0 && (
          <div>
            <h3 className="text-xs font-semibold uppercase tracking-[0.16em] text-amber-700">Not shown, or unclear</h3>
            <ul className="mt-3 space-y-3">
              {summary.gaps.map((g) => (
                <li key={g.skill + g.point} className="text-sm">
                  <p>
                    <span className="font-semibold text-ink-900">{g.skill}</span>{' '}
                    <span className="ml-1 rounded-md bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wider text-amber-800 ring-1 ring-inset ring-amber-200">
                      {GAP_LABEL[g.status]}
                    </span>
                  </p>
                  {g.point && <p className="mt-1 text-slate-600">{g.point}</p>}
                </li>
              ))}
            </ul>
            <p className="mt-3 text-xs text-slate-400">
              “Not found” means the words weren’t in the resume. People describe the same skill in different ways.
            </p>
          </div>
        )}
      </div>
      {summary.to_check.length > 0 && (
        <div className="rounded-xl bg-slate-50 p-4">
          <h3 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Worth checking in an interview</h3>
          <ul className="mt-2 space-y-1.5 text-sm text-slate-700">
            {summary.to_check.map((t) => (
              <li key={t} className="flex gap-2">
                <Icon name="help" className="mt-0.5 size-4 shrink-0 text-slate-400" />
                {t}
              </li>
            ))}
          </ul>
        </div>
      )}
      {(generation.dropped ?? 0) > 0 && (
        <p className="text-xs text-slate-400">
          {generation.dropped} AI-written {generation.dropped === 1 ? 'note was' : 'notes were'} left out because{' '}
          {generation.dropped === 1 ? 'it' : 'they'} didn’t match the evidence or passed a judgement.
        </p>
      )}
    </div>
  )
}
