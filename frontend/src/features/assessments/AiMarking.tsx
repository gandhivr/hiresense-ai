import { Icon } from '../../components/icons'
import { btn, card } from '../../lib/styles'
import { AiFailedNote, AiLabel, AiNotReady, AiWriting } from '../ai/components'
import {
  aiErrorMessage,
  isWritingAi,
  useAiStatus,
  useCreateGeneration,
  useGeneration,
  type AssessmentNotes,
  type MarkSuggestion,
  type SuggestedPoint,
} from '../ai/hooks'
import { formatMarks, sameMarks } from './format'
import { useMarkAnswer, type AttemptReview, type ReviewedQuestion } from './hooks'
import type { useMarkSuggestions } from './useMarkSuggestions'

const VERDICT: Record<SuggestedPoint['verdict'], { label: string; tone: string }> = {
  covered: { label: 'Covered', tone: 'bg-emerald-50 text-emerald-800 ring-emerald-200' },
  partly: { label: 'Partly', tone: 'bg-amber-50 text-amber-800 ring-amber-200' },
  not_covered: { label: 'Not covered', tone: 'bg-slate-100 text-slate-600 ring-slate-200' },
  unclear: { label: 'Check by hand', tone: 'bg-brand-50 text-brand-700 ring-brand-200' },
}

/** Asks an AI model to compare the written answers with the marking guide. Hidden when AI is off and it never ran. */
export function MarkingHelp({ marking: m }: { marking: ReturnType<typeof useMarkSuggestions> }) {
  if (!m.status || m.markable.length === 0) return null
  if (!m.status.enabled && !m.generation) return null
  const running = isWritingAi(m.generation)
  const progress = m.generation?.mark_suggestions
  const toMark = m.markable.filter((q) => q.answer.marks_awarded === null).length

  return (
    <section className={`overflow-hidden ${card}`} aria-labelledby="marking-help-title">
      <div className="flex flex-wrap items-start justify-between gap-3 bg-linear-to-r from-brand-50/70 via-white to-match-200/10 px-5 py-4 sm:px-6">
        <div className="min-w-0 flex-1 basis-72">
          <h3 id="marking-help-title" className="flex items-center gap-2 font-semibold text-ink-900">
            <Icon name="sparkles" className="size-4 text-brand-500" /> Suggested marks
          </h3>
          <p className="mt-1 max-w-2xl text-sm text-slate-600">
            An AI model compares each written answer with your marking guide and shows the line it found. <strong>Nothing counts until you
            choose the mark.</strong> It is often too strict when a right answer uses other words, and it can miss mistakes in code, so read the
            answer first.
          </p>
        </div>
        {m.status.ready && !running && (
          <button className={m.generation ? btn.secondary : btn.primary} disabled={m.starting} onClick={m.start}>
            <Icon name={m.generation ? 'refresh' : 'sparkles'} className="size-4" />
            {m.starting ? 'Starting…' : m.generation ? 'Suggest again' : toMark > 0 ? 'Suggest marks' : 'Get a second opinion'}
          </button>
        )}
      </div>
      {(running || m.error || m.generation || !m.status.ready) && (
        <div className="space-y-3 border-t border-slate-100 px-5 py-4 sm:px-6">
          {m.status.enabled && !m.status.ready && <AiNotReady status={m.status} />}
          {m.error && (
            <p role="alert" className="text-sm text-red-600">
              {m.error}
            </p>
          )}
          {running && progress && (
            <AiWriting title={`Reading the answers: ${progress.items.length} of ${progress.total} done`} note="Suggestions appear under each answer as they are ready. You can start marking now, or leave this page and come back." />
          )}
          {m.generation?.status === 'failed' && <AiFailedNote message={m.generation.error_message} />}
          {m.generation?.status === 'completed' && <AiLabel generation={m.generation} />}
        </div>
      )}
    </section>
  )
}

/** The suggestion for one answer: each key point, what the model found, and a button to use the mark. */
export function SuggestedMark({ attemptId, question: q, suggestion: s }: { attemptId: number; question: ReviewedQuestion; suggestion: MarkSuggestion }) {
  const mark = useMarkAnswer(attemptId)
  const title = `suggestion-${q.position}`
  if (s.error || !s.points) {
    return (
      <p className="mt-4 flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-sm text-slate-600">
        <Icon name="info" className="mt-0.5 size-4 shrink-0" /> No AI suggestion: {s.error}
      </p>
    )
  }
  const marks = s.marks ?? 0
  // Points the model couldn't settle could be worth anything up to their marks, so the total is a range
  // and there is no one-click mark: a person has to decide them.
  const unclear = s.points.filter((p) => p.verdict === 'unclear')
  const most = Math.min(q.marks, marks + unclear.reduce((sum, p) => sum + p.max, 0))

  return (
    <section className="mt-4 rounded-2xl border border-brand-200/70 bg-brand-50/40 p-4" aria-labelledby={title}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h4 id={title} className="flex items-center gap-2 text-sm font-semibold text-ink-900">
          <Icon name="sparkles" className="size-4 text-brand-500" />
          AI suggestion: {most > marks ? `${formatMarks(marks)} to ${formatMarks(most)}` : formatMarks(marks)} of {formatMarks(q.marks)}
        </h4>
        {unclear.length > 0 ? null : sameMarks(q.answer.marks_awarded, marks) ? (
          <span className="text-sm text-slate-500">Same as the mark given</span>
        ) : (
          <button type="button" className={`${btn.secondary} px-3 py-1.5`} disabled={mark.isPending} onClick={() => mark.mutate({ position: q.position, marks })}>
            {mark.isPending ? 'Saving…' : `Use this mark (${formatMarks(marks)})`}
          </button>
        )}
      </div>
      {(s.hidden_parts ?? 0) > 0 && (
        <p className="mt-3 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
          <Icon name="info" className="mt-0.5 size-4 shrink-0" />
          <span>
            {s.hidden_parts === 1 ? 'One part' : `${s.hidden_parts} parts`} of this answer looked like instructions to an AI, so the model
            didn’t see {s.hidden_parts === 1 ? 'it' : 'them'}. Please read it yourself.
          </span>
        </p>
      )}
      <ul className="mt-3 space-y-3">
        {s.points.map((p, i) => (
          <li key={i} className="rounded-xl bg-white p-3 text-sm ring-1 ring-slate-200/70">
            <div className="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
              <p className="min-w-0 flex-1 basis-48 text-slate-800">{p.text}</p>
              <p className="flex shrink-0 items-center gap-2">
                <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset ${VERDICT[p.verdict].tone}`}>{VERDICT[p.verdict].label}</span>
                <span className="text-slate-500">
                  {p.verdict === 'unclear' ? '?' : formatMarks(p.marks)} of {formatMarks(p.max)}
                </span>
              </p>
            </div>
            {p.quote && (
              <blockquote className={`mt-2 whitespace-pre-wrap break-words border-l-2 border-brand-300 pl-3 text-slate-600 ${q.type === 'code' ? 'font-mono text-[13px]' : ''}`}>
                {p.quote}
              </blockquote>
            )}
            {p.note && <p className="mt-1.5 text-xs text-slate-500">{p.note}</p>}
          </li>
        ))}
      </ul>
      {unclear.length > 0 && (
        <p className="mt-3 text-sm text-slate-700">
          The model couldn’t settle {unclear.length === 1 ? 'one point' : `${unclear.length} points`}. Read the answer, decide{' '}
          {unclear.length === 1 ? 'it' : 'them'} yourself, and enter the mark above.
        </p>
      )}
      {mark.isError && (
        <p role="alert" className="mt-2 text-sm text-red-600">
          The mark wasn’t saved. Please try again.
        </p>
      )}
    </section>
  )
}

/** Short notes on how the test went, once every answer has its mark. */
export function AssessmentNotesCard({ attempt: a }: { attempt: AttemptReview }) {
  const { data: status } = useAiStatus()
  const create = useCreateGeneration()
  const latest = create.data ?? a.ai?.summary
  const { data: generation } = useGeneration(latest?.id, latest)
  const error = aiErrorMessage(create.error)

  if (!status || !a.marks) return null
  if (!status.enabled && !generation) return null
  const writing = isWritingAi(generation)
  const toMark = a.marks.to_mark
  const notes = generation?.status === 'completed' ? generation.assessment_summary : undefined

  return (
    <section className={`overflow-hidden ${card}`} aria-labelledby="ai-notes-title">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 bg-linear-to-r from-brand-50/70 via-white to-match-200/10 px-5 py-4 sm:px-6">
        <div className="min-w-0 flex-1 basis-72">
          <h2 id="ai-notes-title" className="flex items-center gap-2 font-semibold text-ink-900">
            <Icon name="sparkles" className="size-4 text-brand-500" /> How the test went
          </h2>
          <p className="mt-1 max-w-2xl text-xs text-slate-500">
            The marks and where they were lost come straight from your team’s marking. The rest is written by an AI model from the answers. It
            isn’t given the candidate’s name or the monitoring record, and it doesn’t say who to choose. That’s your team’s decision.
          </p>
        </div>
        {status.ready && !writing && toMark === 0 && (
          <button className={generation ? btn.secondary : btn.primary} disabled={create.isPending} onClick={() => create.mutate({ kind: 'assessment_summary', attemptId: a.id })}>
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
        {toMark > 0 && !writing && (
          <p className="text-sm text-slate-600">
            {toMark === 1 ? 'One answer still needs a mark.' : `${toMark} answers still need marks.`} Mark {toMark === 1 ? 'it' : 'them'} below
            first, so the summary matches the marks.
          </p>
        )}
        {toMark === 0 && !generation && status.ready && (
          <p className="text-sm text-slate-500">Where marks were lost, what went well, and questions to ask the candidate next.</p>
        )}
        {writing && <AiWriting title="Writing notes on the answers…" />}
        {generation?.status === 'failed' && <AiFailedNote message={generation.error_message} />}
        {notes && generation && (
          <>
            {!sameMarks(notes.marks_awarded, a.marks.awarded) && (
              <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Marks have changed since this was written. Write it again to update it.</p>
            )}
            <div className="rounded-xl border border-slate-200/80 bg-slate-50/70 p-4">
              <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Overview · from the marks</p>
              <p className="mt-1.5 max-w-3xl text-sm leading-relaxed text-slate-700">{notes.overview}</p>
              {notes.missed.length > 0 && (
                <div className="mt-4 border-t border-slate-200/80 pt-4">
                  <Notes title="Where marks were lost" tone="text-amber-700" notes={notes.missed} />
                </div>
              )}
            </div>
            <AiLabel generation={generation} />
            <Notes title="What went well" tone="text-match-600" notes={notes.went_well} />
            {notes.to_ask.length > 0 && (
              <div className="rounded-xl bg-slate-50 p-4">
                <h3 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Worth asking next</h3>
                <ul className="mt-2 space-y-1.5 text-sm text-slate-700">
                  {notes.to_ask.map((t) => (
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
                {generation.dropped === 1 ? 'it' : 'they'} judged the person or didn’t match the marks.
              </p>
            )}
          </>
        )}
      </div>
    </section>
  )
}

function Notes({ title, tone, notes }: { title: string; tone: string; notes: AssessmentNotes['went_well'] }) {
  if (notes.length === 0) return null
  return (
    <div>
      <h3 className={`text-xs font-semibold uppercase tracking-[0.16em] ${tone}`}>{title}</h3>
      <ul className="mt-3 space-y-3 text-sm">
        {notes.map((n) => (
          <li key={n.position}>
            <a href={`#question-${n.position + 1}`} className="font-semibold text-brand-700 underline-offset-2 hover:underline">
              Question {n.position + 1}
            </a>
            <span className="text-slate-600"> · {n.point}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}
