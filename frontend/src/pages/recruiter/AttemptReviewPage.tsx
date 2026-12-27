import { useState } from 'react'
import { Link, useParams } from 'react-router'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import type { MarkSuggestion } from '../../features/ai/hooks'
import { AssessmentNotesCard, MarkingHelp, SuggestedMark } from '../../features/assessments/AiMarking'
import { AnswerKey, AttemptStatusChip, QuestionBasis } from '../../features/assessments/components'
import { formatMarks, isChoice, QUESTION_TYPE_LABEL } from '../../features/assessments/format'
import MonitoringReport from '../../features/assessments/MonitoringReport'
import { useAttemptReview, useMarkAnswer, type AttemptReview, type ReviewedQuestion } from '../../features/assessments/hooks'
import { useMarkSuggestions } from '../../features/assessments/useMarkSuggestions'
import { ApiError } from '../../lib/api'
import { formatDateTime, formatDuration } from '../../lib/format'
import { btn, card, input } from '../../lib/styles'

/** One submitted assessment, for the hiring team (/recruiter/assessments/:id): every answer next to its key, and marking. */
export default function AttemptReviewPage() {
  const id = Number(useParams().id)
  const { data: a, isLoading, error } = useAttemptReview(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-1/2" />
        <Skeleton className="h-48 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This assessment isn’t available">It may belong to another organization, or the invitation was cancelled.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!a) return null

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow={a.job ? `Assessment · ${a.job.title}` : 'Assessment'}
        title={`${a.candidate?.name ?? 'Applicant'}: ${a.round.title}`}
        subtitle={<AttemptStatusChip status={a.status} viewer="team" />}
        actions={
          <Link to={`/recruiter/applications/${a.application_id}`} className={btn.secondary}>
            Back to applicant
          </Link>
        }
      />

      {a.tries && a.tries.length > 1 && <Tries attempt={a} tries={a.tries} />}

      <Summary attempt={a} />

      {a.status === 'submitted' && <AssessmentNotesCard key={`notes-${a.id}`} attempt={a} />}

      {a.started_at && a.monitoring && <MonitoringReport attempt={a} monitoring={a.monitoring} />}

      {a.status === 'submitted' && a.questions ? (
        <Answers key={`answers-${a.id}`} attempt={a} questions={a.questions} />
      ) : (
        <EmptyState title={a.status === 'in_progress' ? 'The candidate is taking it now' : 'Not taken yet'}>
          Answers appear here once the assessment is submitted, by the candidate or when its time runs out.
        </EmptyState>
      )}
    </article>
  )
}

function Answers({ attempt: a, questions }: { attempt: AttemptReview; questions: ReviewedQuestion[] }) {
  const marking = useMarkSuggestions(a)
  return (
    <section className="space-y-4" aria-label="Answers">
      <h2 className="font-display text-3xl text-ink-900">Answers</h2>
      <p className="max-w-2xl text-slate-600">
        Choice answers were marked automatically: full marks only for exactly the right options. Mark written and code answers against the
        guide; you can change any mark, including automatic ones.
      </p>
      <MarkingHelp marking={marking} />
      <ol className="space-y-4">
        {questions.map((q) => (
          <AnswerCard key={q.position} attemptId={a.id} question={q} suggestion={marking.suggestionFor(q.position)} />
        ))}
      </ol>
    </section>
  )
}

/** Links between the tries at a round, when the team allowed a retest. */
function Tries({ attempt: a, tries }: { attempt: AttemptReview; tries: NonNullable<AttemptReview['tries']> }) {
  return (
    <nav className="flex flex-wrap items-center gap-2" aria-label="Tries">
      {tries.map((t) => (
        <Link
          key={t.id}
          to={`/recruiter/assessments/${t.id}`}
          aria-current={t.id === a.id ? 'page' : undefined}
          className={`rounded-full px-4 py-1.5 text-sm font-semibold ring-1 ${
            t.id === a.id ? 'bg-ink-950 text-white ring-ink-950' : 'bg-white text-slate-700 ring-slate-200 hover:bg-slate-50'
          }`}
        >
          Try {t.try_number}
        </Link>
      ))}
      {a.retest_reason && <span className="min-w-0 break-words text-sm text-slate-500">Retest because: {a.retest_reason}</span>}
    </nav>
  )
}

function Summary({ attempt: a }: { attempt: AttemptReview }) {
  const percent = a.marks && a.marks.available > 0 ? Math.round((a.marks.awarded / a.marks.available) * 100) : null
  const took =
    a.started_at && a.submitted_at ? formatDuration((new Date(a.submitted_at).getTime() - new Date(a.started_at).getTime()) / 1000) : null

  return (
    <section
      className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 px-6 py-8 text-white shadow-[0_30px_80px_-40px_rgb(57_37_139/0.7)] sm:px-10"
      aria-label="Summary"
    >
      <div
        className="absolute inset-0 -z-10 bg-[radial-gradient(50%_80%_at_90%_20%,rgb(118_89_255/0.4),transparent_70%),radial-gradient(35%_60%_at_0%_100%,rgb(45_212_191/0.18),transparent_70%)]"
        aria-hidden="true"
      />
      <div className="relative z-10 grid gap-8 md:grid-cols-[1fr_1.3fr] md:items-center">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-match-300">{a.round.type_label} round</p>
          {a.marks ? (
            <>
              <p className="mt-2 font-display text-6xl leading-none">
                {formatMarks(a.marks.awarded)}
                <span className="text-3xl text-white/50"> / {formatMarks(a.marks.available)}</span>
              </p>
              <p className="mt-2 text-white/70">
                {percent}% of the marks so far
                {a.round.pass_mark ? ` · pass mark guide ${a.round.pass_mark}%` : ''}
              </p>
              {a.marks.to_mark > 0 && (
                <p className="mt-3 inline-block rounded-full bg-amber-400/15 px-3 py-1 text-sm text-amber-200 ring-1 ring-amber-300/30">
                  {a.marks.to_mark} {a.marks.to_mark === 1 ? 'answer' : 'answers'} to mark: counted as 0 until you do
                </p>
              )}
            </>
          ) : (
            <p className="mt-2 font-display text-4xl leading-tight">No marks yet</p>
          )}
        </div>
        <dl className="grid grid-cols-2 gap-4 text-sm">
          <Fact label="Questions" value={a.question_count ?? '—'} />
          <Fact label="Time allowed" value={`${a.round.minutes} min${a.round.extra_minutes ? ` (incl. ${a.round.extra_minutes} extra)` : ''}`} />
          <Fact label="Started" value={formatDateTime(a.started_at)} />
          <Fact
            label="Submitted"
            value={a.submitted_at ? `${formatDateTime(a.submitted_at)}${a.submitted_by === 'time_up' ? ' · time ran out' : ''}` : '—'}
          />
          {took && <Fact label="Time taken" value={took} />}
          <Fact label="Monitoring" value={a.monitored ? (a.camera ? 'On, with the camera' : 'On') : 'Off'} />
          <Fact label="Invited by" value={a.invited_by ?? 'A former team member'} />
        </dl>
      </div>
      <p className="relative z-10 mt-6 text-xs text-white/45">
        Marks are a record for your team to read alongside everything else. Nothing moves the application automatically.
      </p>
    </section>
  )
}

function Fact({ label, value }: { label: string; value: string | number }) {
  return (
    <div className="rounded-2xl bg-white/5 p-3 ring-1 ring-white/10">
      <dt className="text-[11px] uppercase tracking-[0.16em] text-white/45">{label}</dt>
      <dd className="mt-1 text-white/90">{value}</dd>
    </div>
  )
}

function AnswerCard({ attemptId, question: q, suggestion }: { attemptId: number; question: ReviewedQuestion; suggestion?: MarkSuggestion }) {
  const answered = isChoice(q.type) ? q.answer.selected_options.length > 0 : q.answer.text.trim() !== ''

  return (
    <li id={`question-${q.position + 1}`} className={`scroll-mt-28 p-5 sm:p-6 ${card}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1">
          <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
            Question {q.position + 1} · {QUESTION_TYPE_LABEL[q.type]}
            {q.topic ? ` · ${q.topic}` : ''}
          </p>
          <p className="mt-2 whitespace-pre-line text-[15px] text-ink-900">{q.body}</p>
          <QuestionBasis about={q.about} aiDrafted={q.ai_drafted} />
        </div>
        <MarkControl key={`${q.answer.marks_awarded}`} attemptId={attemptId} question={q} />
      </div>

      {isChoice(q.type) ? (
        <>
          <AnswerKey question={q} chosen={q.answer.selected_options} />
          {!answered && <p className="mt-2 text-sm text-slate-500">Not answered.</p>}
        </>
      ) : (
        <div className="mt-4 grid gap-4 lg:grid-cols-[1.4fr_1fr]">
          <div>
            <p className="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Their answer</p>
            {answered ? (
              <pre
                className={`mt-2 max-h-96 overflow-auto whitespace-pre-wrap rounded-xl border border-slate-200 bg-white p-3 text-sm text-slate-800 ${q.type === 'code' ? 'font-mono text-[13px]' : 'font-sans'}`}
              >
                {q.answer.text}
              </pre>
            ) : (
              <p className="mt-2 rounded-xl bg-slate-50 p-3 text-sm text-slate-500">Left blank.</p>
            )}
          </div>
          <AnswerKey question={q} />
        </div>
      )}
      {suggestion && <SuggestedMark attemptId={attemptId} question={q} suggestion={suggestion} />}
    </li>
  )
}

/** The marks for one answer: shows who gave them, and lets a person set them (in half marks). */
function MarkControl({ attemptId, question: q }: { attemptId: number; question: ReviewedQuestion }) {
  const mark = useMarkAnswer(attemptId)
  const [value, setValue] = useState(q.answer.marks_awarded === null ? '' : String(q.answer.marks_awarded))
  const unchanged = value === (q.answer.marks_awarded === null ? '' : String(q.answer.marks_awarded))
  const error = mark.error instanceof ApiError ? (mark.error.messagesFor('marks')[0] ?? mark.error.message) : null

  return (
    <form
      className="w-full shrink-0 rounded-2xl border border-slate-200 bg-slate-50/70 p-3 sm:w-56"
      onSubmit={(e) => {
        e.preventDefault()
        if (value !== '') mark.mutate({ position: q.position, marks: Number(value) })
      }}
    >
      <label className="block text-xs font-semibold text-slate-600" htmlFor={`marks-${q.position}`}>
        Marks (out of {q.marks})
      </label>
      <div className="mt-1 flex gap-2">
        <input
          id={`marks-${q.position}`}
          className={`${input} py-1.5`}
          type="number"
          min={0}
          max={q.marks}
          step={0.5}
          value={value}
          placeholder="To mark"
          aria-invalid={!!error}
          onChange={(e) => setValue(e.target.value)}
        />
        <button type="submit" className={`${btn.primary} px-3 py-1.5`} disabled={mark.isPending || unchanged || value === ''}>
          {mark.isPending ? '…' : 'Save'}
        </button>
      </div>
      {q.answer.marks_awarded !== null && q.answer.marks_awarded < q.marks && (
        <p className="mt-1.5 text-xs font-medium text-amber-700">
          {formatMarks(q.answer.marks_awarded)} of {formatMarks(q.marks)} marks given
        </p>
      )}
      {!isChoice(q.type) && q.answer.marks_awarded !== q.marks && (
        <button
          type="button"
          className="mt-1.5 text-xs font-semibold text-violet-700 underline-offset-2 hover:underline disabled:opacity-50"
          disabled={mark.isPending}
          onClick={() => mark.mutate({ position: q.position, marks: q.marks })}
        >
          Give full marks ({formatMarks(q.marks)})
        </button>
      )}
      <p className="mt-1.5 text-[11px] text-slate-500">
        {q.answer.marked_by === 'auto'
          ? 'Marked automatically'
          : q.answer.marked_by === 'recruiter'
            ? `Marked by ${q.answer.marker} · ${formatDateTime(q.answer.marked_at)}`
            : 'Not marked yet'}
      </p>
      {error && (
        <p role="alert" className="mt-1 text-xs text-red-600">
          {error}
        </p>
      )}
    </form>
  )
}
