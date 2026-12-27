import { useId, useState } from 'react'
import { Icon } from '../../components/icons'
import { ErrorNote } from '../../components/ui'
import { ApiError } from '../../lib/api'
import { btn, card, input } from '../../lib/styles'
import { AiFailedNote, AiLabel, AiNotReady, AiWriting } from '../ai/components'
import { aiErrorMessage, isWritingAi, PROVIDER_NAME, useAiStatus, type AiGeneration, type DraftedQuestion, type DraftLevel } from '../ai/hooks'
import { AnswerKey, QuestionBasis, SourceNote } from './components'
import { formatMarks, INTERVIEW_TYPES, isChoice, QUESTION_TYPE_LABEL, ROUND_TYPE_LABEL, suggestedMinutes } from './format'
import type { QuestionInput, QuestionType } from './hooks'
import QuestionEditor from './QuestionEditor'
import {
  useApproveRound,
  useDiscardRound,
  useEditDrafted,
  useKeepQuestion,
  useRoundDrafts,
  useStartRoundDraft,
  type DraftableRound,
} from './roundDrafts'

const KINDS: Record<DraftableRound, { hint: string; title: string; counts: number[]; usual: number }> = {
  technical: { hint: 'Questions on the skills the job requires.', title: 'Technical test', counts: [4, 6, 8, 10, 12], usual: 8 },
  interview: { hint: 'Written questions on the job’s duties, the same for everyone.', title: 'Written interview', counts: [4, 5, 6, 8], usual: 5 },
}

const optionId = (i: number) => String.fromCharCode(97 + i)

/**
 * Whole rounds drafted from the job: ask for one, read it, change or remove questions, approve it
 * once. Nothing here reaches an applicant before that. `room` is false when the job has all the
 * rounds it can have.
 */
export default function RoundBuilder({ jobId, publishedAt, room }: { jobId: number; publishedAt?: string | null; room: boolean }) {
  const { data: status } = useAiStatus()
  const { data: drafts } = useRoundDrafts(jobId, publishedAt)
  const start = useStartRoundDraft(jobId)
  const ids = useId()
  const [type, setType] = useState<DraftableRound>('technical')
  const [count, setCount] = useState(KINDS.technical.usual)
  const [level, setLevel] = useState<DraftLevel | ''>('')

  const writer = status?.question_writer
  const waiting = drafts ?? []
  // Drafts that are already there stay readable when the model is switched off later.
  if (!writer || (!writer.enabled && waiting.length === 0)) return null
  const current = waiting.find((d) => d.round?.type === type)

  return (
    <section className={card} aria-labelledby={`${ids}-heading`}>
      <div className="flex items-start gap-3 p-4 sm:p-5">
        <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-600">
          <Icon name="sparkles" className="size-4" />
        </span>
        <div>
          <h2 id={`${ids}-heading`} className="text-sm font-semibold text-ink-900">
            Draft a whole round with AI
          </h2>
          <p className="mt-0.5 text-sm text-slate-600">
            It reads this job, uses questions from your bank first and writes the rest. You read them and approve the round once; until then
            no applicant can get any of them.
          </p>
        </div>
      </div>

      {writer.enabled && room && (
        <div className="space-y-3 border-t border-slate-100 p-4 sm:p-5">
          <form
            className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1.6fr_1fr_1fr_auto] lg:items-end"
            aria-label="Draft a whole round with AI"
            onSubmit={(e) => {
              e.preventDefault()
              if (current && !isWritingAi(current) && !window.confirm('Write new questions? They replace the draft below, with any changes you made to it.')) return
              start.mutate({ type, count, ...(type === 'technical' && level && { level }) })
            }}
          >
            <label className="block text-sm font-medium text-slate-700">
              Kind of round
              <select
                className={`${input} mt-1`}
                value={type}
                onChange={(e) => {
                  const next = e.target.value as DraftableRound
                  setType(next)
                  setCount(KINDS[next].usual)
                }}
              >
                {(Object.keys(KINDS) as DraftableRound[]).map((k) => (
                  <option key={k} value={k}>
                    {ROUND_TYPE_LABEL[k]}
                  </option>
                ))}
              </select>
            </label>
            <label className="block text-sm font-medium text-slate-700">
              How many questions
              <select className={`${input} mt-1`} value={count} onChange={(e) => setCount(Number(e.target.value))}>
                {KINDS[type].counts.map((n) => (
                  <option key={n}>{n}</option>
                ))}
              </select>
            </label>
            {type === 'technical' ? (
              <label className="block text-sm font-medium text-slate-700">
                Level
                <select className={`${input} mt-1`} value={level} onChange={(e) => setLevel(e.target.value as DraftLevel | '')}>
                  <option value="">From the job</option>
                  <option value="basic">Basic</option>
                  <option value="intermediate">Intermediate</option>
                  <option value="advanced">Advanced</option>
                </select>
              </label>
            ) : (
              <span className="hidden lg:block" />
            )}
            <button type="submit" className={btn.primary} disabled={start.isPending || isWritingAi(current) || !writer.ready}>
              <Icon name="sparkles" className="size-4" /> {isWritingAi(current) ? 'Writing…' : 'Draft this round'}
            </button>
          </form>
          <p className="text-xs text-slate-500">
            {KINDS[type].hint}{' '}
            {writer.runs_locally
              ? 'The model runs on this computer.'
              : `The job’s title, skills and duties are sent to ${PROVIDER_NAME[writer.provider ?? ''] ?? 'the model’s provider'}, and nothing about any applicant.`}
          </p>
          {start.error && (
            <p role="alert" className="text-sm text-red-600">
              {aiErrorMessage(start.error)}
            </p>
          )}
          {!writer.ready && <AiNotReady status={writer} />}
        </div>
      )}

      {waiting.map((draft) => (
        <DraftedRound key={draft.id} jobId={jobId} draft={draft} room={room} local={writer.runs_locally} />
      ))}
    </section>
  )
}

function DraftedRound({ jobId, draft, room, local }: { jobId: number; draft: AiGeneration; room: boolean; local: boolean }) {
  const discard = useDiscardRound(jobId, draft.id)
  const keep = useKeepQuestion(jobId, draft.id)
  const edit = useEditDrafted(jobId, draft.id)
  const [editing, setEditing] = useState<number | null>(null)
  const headingId = useId()

  const type = draft.round?.type ?? 'technical'
  const questions = draft.drafts?.questions ?? []
  const kept = questions.filter((q) => q.state !== 'dismissed')
  const writing = isWritingAi(draft)
  const missing = (draft.round?.wanted ?? questions.length) - questions.length

  const throwAway = (
    <button
      className={`${btn.secondary} px-3 py-1.5`}
      disabled={discard.isPending}
      onClick={() => (questions.length === 0 || window.confirm('Throw this draft away? Its questions are not kept.')) && discard.mutate()}
    >
      {writing ? 'Stop and throw away' : 'Throw away'}
    </button>
  )

  return (
    <section className="space-y-4 border-t border-slate-100 p-4 sm:p-5" aria-labelledby={headingId}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 id={headingId} className="font-display text-xl text-ink-900">
          {ROUND_TYPE_LABEL[type]} round, {writing ? 'being written' : draft.status === 'failed' ? 'not written' : 'waiting for you'}
        </h3>
        <div className="flex flex-wrap items-center gap-2">
          {!writing && draft.model && <AiLabel generation={draft} />}
          {draft.status !== 'failed' && throwAway}
        </div>
      </div>

      {writing && (
        <AiWriting
          title={`Writing questions: ${questions.length} of ${draft.round?.wanted ?? '?'} so far…`}
          note={
            local
              ? 'A model on this computer needs a few minutes for a whole round. It carries on in the background: you can leave this page and come back.'
              : 'It carries on in the background: you can leave this page and come back.'
          }
        />
      )}
      {draft.status === 'failed' && <AiFailedNote message={draft.error_message} action={throwAway} />}
      {draft.status === 'completed' && (
        <>
          {draft.error_message && <AiFailedNote message={draft.error_message} />}
          <p className="flex items-start gap-2 text-sm text-slate-600">
            <Icon name="info" className="mt-0.5 size-4 shrink-0 text-slate-400" />
            <span>
              {type === 'technical'
                ? 'An AI can give a wrong answer with confidence, and candidates would lose marks for a right one. Read every question and its answer; edit or remove what isn’t right.'
                : 'Read every question. Edit or remove what doesn’t fit the job.'}
              {missing > 0 && ` ${missing} fewer than you asked for: the rest didn’t pass the checks.`}
            </span>
          </p>
        </>
      )}

      {questions.length > 0 && (
        <ol className="space-y-3" aria-label="Drafted questions">
          {questions.map((q, i) =>
            editing === q.index ? (
              <li key={q.index}>
                <QuestionEditor
                  draft={asInput(q)}
                  save={{ ...edit, mutate: (v, options) => edit.mutate({ ...v, id: q.index }, options) }}
                  types={type === 'interview' ? INTERVIEW_TYPES : undefined}
                  topics={[...new Set(questions.flatMap((x) => (x.topic ? [x.topic] : [])))]}
                  addLabel="Save my version"
                  onDone={() => setEditing(null)}
                />
              </li>
            ) : (
              <DraftedQuestionCard
                key={q.index}
                number={i + 1}
                question={q}
                interview={type === 'interview'}
                locked={writing}
                busy={keep.isPending}
                onEdit={() => {
                  edit.reset()
                  setEditing(q.index)
                }}
                onKeep={(yes) => keep.mutate({ index: q.index, dismissed: !yes })}
              />
            ),
          )}
        </ol>
      )}
      <ErrorNote error={keep.error ?? discard.error} />

      {draft.status === 'completed' && <Approve jobId={jobId} draft={draft} type={type} kept={kept} room={room} blocked={editing !== null} />}
    </section>
  )
}

const asInput = (q: DraftedQuestion): QuestionInput => ({
  type: q.type,
  topic: q.topic,
  body: q.body,
  marks: q.marks,
  options: q.options,
  correct: q.correct,
  key_points: q.key_points,
  code_language: q.code_language,
})

function DraftedQuestionCard({
  number,
  question: q,
  interview,
  locked,
  busy,
  onEdit,
  onKeep,
}: {
  number: number
  question: DraftedQuestion
  interview: boolean
  locked: boolean
  busy: boolean
  onEdit: () => void
  onKeep: (keep: boolean) => void
}) {
  if (q.state === 'dismissed') {
    return (
      <li className="flex items-center justify-between gap-3 rounded-2xl border border-dashed border-slate-200 px-4 py-2.5 text-sm text-slate-500">
        <span className="min-w-0 truncate">
          <span className="font-semibold">Removed:</span> {q.body}
        </span>
        <button className={`${btn.link} shrink-0`} onClick={() => onKeep(true)} disabled={busy}>
          Bring back
        </button>
      </li>
    )
  }

  return (
    <li className="rounded-2xl border border-slate-200 bg-white p-4">
      <div className="flex flex-wrap items-center gap-2 text-xs">
        <span className="font-semibold text-slate-500">{number}</span>
        <span className="rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">{QUESTION_TYPE_LABEL[q.type]}</span>
        {q.topic && <span className="rounded-full bg-slate-100 px-2 py-0.5 font-medium text-slate-600">{q.topic}</span>}
        <span className="text-slate-500">
          {formatMarks(q.marks)} {q.marks === 1 ? 'mark' : 'marks'}
        </span>
        {q.question_id && <span className="rounded-full bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700">From your question bank</span>}
      </div>
      <p className="mt-2 whitespace-pre-line text-[15px] text-ink-900">{q.body}</p>
      <QuestionBasis about={q.about} />
      <AnswerKey
        question={{
          type: q.type,
          options: q.options.map((text, i) => ({ id: optionId(i), text })),
          correct_options: q.correct.map(optionId),
          key_points: q.key_points,
          code_language: q.code_language,
        }}
      />
      {!q.question_id && !interview && <Checks question={q} />}
      {!locked && (
        <div className="mt-3 flex flex-wrap gap-2">
          {!q.question_id && (
            <button className={`${btn.secondary} px-3 py-1.5`} onClick={onEdit}>
              Edit
            </button>
          )}
          <button className={`${btn.secondary} px-3 py-1.5`} onClick={() => onKeep(false)} disabled={busy}>
            Remove
          </button>
        </div>
      )}
    </li>
  )
}

/** What was checked about a drafted answer, and what is left to a person. */
function Checks({ question: q }: { question: DraftedQuestion }) {
  if (q.edited) return <p className="mt-3 text-xs text-slate-500">You changed this question, so nothing has checked this version but you.</p>
  return (
    <div className="mt-3 space-y-1.5">
      {q.reason && isChoice(q.type) && (
        <p className="text-sm text-slate-600">
          <span className="font-semibold">The AI’s reason:</span> {q.reason}
        </p>
      )}
      {q.source?.result === 'supported' ? (
        <SourceNote source={q.source} />
      ) : (
        <p className="flex items-start gap-1.5 text-xs text-amber-800">
          <Icon name="info" className="mt-px size-3.5 shrink-0" />
          {q.checked === 'agreed'
            ? 'No documentation page was found for this answer, only the AI agreeing with itself. Check it yourself.'
            : 'No documentation page was found for this answer. Check it yourself.'}
        </p>
      )}
    </div>
  )
}

function Approve({
  jobId,
  draft,
  type,
  kept,
  room,
  blocked,
}: {
  jobId: number
  draft: AiGeneration
  type: DraftableRound
  kept: DraftedQuestion[]
  room: boolean
  blocked: boolean
}) {
  const approve = useApproveRound(jobId, draft.id)
  const [title, setTitle] = useState(KINDS[type].title)
  const [typed, setTyped] = useState<string | null>(null)
  const [monitored, setMonitored] = useState(true)
  const [camera, setCamera] = useState(true)
  // Follows the questions until someone types a time.
  const minutes = typed ?? String(suggestedMinutes(kept.map((q) => q.type as QuestionType)))
  const marks = kept.reduce((sum, q) => sum + q.marks, 0)
  const err = (field: string) => (approve.error instanceof ApiError ? approve.error.messagesFor(field)[0] : undefined)
  const problem = err('title') ?? err('duration_minutes') ?? err('draft') ?? err('type')

  return (
    <form
      className="space-y-4 rounded-2xl bg-slate-50 p-4 ring-1 ring-slate-200"
      aria-label={`Approve the ${ROUND_TYPE_LABEL[type].toLowerCase()} round`}
      onSubmit={(e) => {
        e.preventDefault()
        approve.mutate({ title: title.trim(), duration_minutes: Number(minutes), monitored, camera: monitored && camera })
      }}
    >
      <div className="grid gap-4 sm:grid-cols-[1fr_9rem]">
        <label className="block text-sm font-medium text-slate-700">
          Title
          <input className={`${input} mt-1`} value={title} maxLength={120} required onChange={(e) => setTitle(e.target.value)} />
        </label>
        <label className="block text-sm font-medium text-slate-700">
          Time (minutes)
          <input
            className={`${input} mt-1`}
            type="number"
            min={5}
            max={240}
            required
            value={minutes}
            onChange={(e) => setTyped(e.target.value)}
          />
        </label>
      </div>
      <div className="flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-700">
        <label className="flex items-center gap-2">
          <input type="checkbox" className="size-4 accent-brand-600" checked={monitored} onChange={(e) => setMonitored(e.target.checked)} />
          Monitor the test
        </label>
        <label className={`flex items-center gap-2 ${monitored ? '' : 'opacity-50'}`}>
          <input
            type="checkbox"
            className="size-4 accent-brand-600"
            checked={monitored && camera}
            disabled={!monitored}
            onChange={(e) => setCamera(e.target.checked)}
          />
          The camera must be on
        </label>
      </div>
      {problem && (
        <p role="alert" className="text-sm text-red-600">
          {problem}
        </p>
      )}
      {approve.error && !problem && <ErrorNote error={approve.error} />}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-slate-600">
          {kept.length} {kept.length === 1 ? 'question' : 'questions'}, {formatMarks(marks)} {marks === 1 ? 'mark' : 'marks'}. New ones go into
          your question bank. You still invite each applicant yourself.
        </p>
        <button type="submit" className={btn.primary} disabled={approve.isPending || kept.length === 0 || !room || blocked}>
          <Icon name="check" className="size-4" /> {approve.isPending ? 'Adding…' : 'Approve and add this round'}
        </button>
      </div>
      {!room && <p className="text-sm text-amber-800">This job has all the rounds it can have. Remove one to add this.</p>}
      {blocked && <p className="text-xs text-slate-500">Save or cancel the question you’re editing first.</p>}
    </form>
  )
}
