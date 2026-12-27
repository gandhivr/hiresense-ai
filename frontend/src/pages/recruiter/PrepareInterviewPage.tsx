import { useState } from 'react'
import { Link, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { AiNotReady } from '../../features/ai/components'
import { aiErrorMessage, isWritingAi, useAiStatus, useCreateGeneration, useGeneration } from '../../features/ai/hooks'
import { AnswerKey, QuestionBasis } from '../../features/assessments/components'
import { INTERVIEW_TYPES, minutesEach, QUESTION_TYPE_LABEL } from '../../features/assessments/format'
import {
  useDeletePrepared,
  useInterviewPlan,
  useReorderPrepared,
  useSavePrepared,
  type AttemptStatus,
  type InterviewPlan,
  type PreparedQuestion,
} from '../../features/assessments/hooks'
import QuestionDrafts from '../../features/assessments/QuestionDrafts'
import QuestionEditor from '../../features/assessments/QuestionEditor'
import { ApiError } from '../../lib/api'
import { btn, card, input } from '../../lib/styles'

/** Below this, most people can't read a question, think and write an answer. */
const SHORT_MINUTES = 3

/** Why changing the list now doesn't change the invitation that's already out. */
const INVITED_NOTE: Record<AttemptStatus, string> = {
  invited: 'They have already been invited, with the questions as they were then. To send this list instead, cancel the invitation on their page and invite them again.',
  in_progress: 'They are taking the interview now, with the questions as they were when you invited them. Changes here are for a retest.',
  submitted: 'They have already taken this interview. Changes here are for a retest.',
  expired: 'Their last invitation ended before they started. Invite them again to send the questions as they are now.',
}

/** The questions for one applicant's interview round (/recruiter/applications/:id/interview/:roundId). */
export default function PrepareInterviewPage() {
  const params = useParams()
  const applicationId = Number(params.id)
  const roundId = Number(params.roundId)
  const { data: plan, isLoading, error } = useInterviewPlan(applicationId, roundId)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-1/2" />
        <Skeleton className="h-48 w-full rounded-2xl" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This interview isn’t available">It may belong to another organization, or the round was removed.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!plan) return null

  return (
    <section className="space-y-8">
      <PageHeader
        eyebrow={`Interview · ${plan.job.title}`}
        title={`Questions for ${plan.candidate ?? 'this applicant'}`}
        subtitle={`${plan.round.title}: they answer in writing, one question at a time, in ${plan.round.duration_minutes} minutes.`}
        actions={
          <Link to={`/recruiter/applications/${applicationId}`} className={btn.secondary}>
            Back to applicant
          </Link>
        }
      />
      {plan.latest_attempt && (
        <p className="flex items-start gap-2 rounded-2xl border border-amber-200 bg-amber-50/70 p-4 text-sm text-amber-900">
          <Icon name="info" className="mt-0.5 size-4 shrink-0" />
          {INVITED_NOTE[plan.latest_attempt]}
        </p>
      )}
      <PreparedList plan={plan} applicationId={applicationId} />
      <InterviewDrafts plan={plan} applicationId={applicationId} />
    </section>
  )
}

function PreparedList({ plan, applicationId }: { plan: InterviewPlan; applicationId: number }) {
  const [editing, setEditing] = useState<number | 'new' | null>(null)
  const save = useSavePrepared(applicationId, plan.round.id)
  const reorder = useReorderPrepared(applicationId, plan.round.id)
  const { questions, round } = plan
  const total = questions.length + round.common_questions
  const each = minutesEach(round.duration_minutes, total)
  const edit = (id: number | 'new') => {
    save.reset()
    setEditing(id)
  }

  const move = (index: number, by: -1 | 1) => {
    const ids = questions.map((q) => q.id)
    const [id] = ids.splice(index, 1)
    ids.splice(index + by, 0, id)
    reorder.mutate(ids)
  }

  return (
    <section className="space-y-4" aria-labelledby="prepared-heading">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 id="prepared-heading" className="font-display text-3xl text-ink-900">
            What you’ll ask
          </h2>
          <p className="mt-1 text-sm text-slate-600">
            {total === 0
              ? 'Nothing yet. Write a question, or start from an AI draft below.'
              : `${total} ${total === 1 ? 'question' : 'questions'}, about ${each} ${each === 1 ? 'minute' : 'minutes'} each.`}
            {round.common_questions > 0 &&
              ` ${round.common_questions === 1 ? '1 comes' : `${round.common_questions} come`} from the round itself and ${
                round.common_questions === 1 ? 'is' : 'are'
              } asked first.`}
          </p>
          {each !== null && each < SHORT_MINUTES && (
            <p className="mt-1 text-sm font-medium text-amber-700">
              That’s short for written answers. Ask fewer questions, or give the round more time.
            </p>
          )}
        </div>
        {questions.length < plan.max && (
          <button className={btn.primary} onClick={() => edit('new')} disabled={editing === 'new'}>
            <Icon name="plus" className="size-4" /> Write a question
          </button>
        )}
      </div>

      {editing === 'new' && (
        <QuestionEditor save={save} types={INTERVIEW_TYPES} topics={[]} addLabel="Add question" onDone={() => setEditing(null)} />
      )}

      {questions.length > 0 && (
        <ol className="space-y-3" aria-label="Prepared questions">
          {questions.map((q, i) =>
            editing === q.id ? (
              <li key={q.id}>
                <QuestionEditor question={q} save={save} types={INTERVIEW_TYPES} topics={[]} onDone={() => setEditing(null)} />
              </li>
            ) : (
              <PreparedRow
                key={q.id}
                question={q}
                number={round.common_questions + i + 1}
                busy={reorder.isPending}
                onEdit={() => edit(q.id)}
                onUp={i > 0 ? () => move(i, -1) : undefined}
                onDown={i < questions.length - 1 ? () => move(i, 1) : undefined}
              />
            ),
          )}
        </ol>
      )}
      <ErrorNote error={reorder.error} />
      {total > 0 && !plan.latest_attempt && (
        <p className="text-sm text-slate-600">
          Ready?{' '}
          <Link to={`/recruiter/applications/${applicationId}`} className={btn.link}>
            Invite them from their page
          </Link>
          . They get this list as it is at that moment.
        </p>
      )}
    </section>
  )
}

function PreparedRow({
  question: q,
  number,
  busy,
  onEdit,
  onUp,
  onDown,
}: {
  question: PreparedQuestion
  number: number
  busy: boolean
  onEdit: () => void
  onUp?: () => void
  onDown?: () => void
}) {
  const remove = useDeletePrepared()
  return (
    <li className={`p-4 sm:p-5 ${card}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-64">
          <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
            Question {number} · {QUESTION_TYPE_LABEL[q.type]} · {q.marks} {q.marks === 1 ? 'mark' : 'marks'}
          </p>
          <p className="mt-2 whitespace-pre-line text-[15px] text-ink-900">{q.body}</p>
          <QuestionBasis about={q.about} aiDrafted={q.ai_drafted} />
        </div>
        <div className="flex shrink-0 gap-1">
          <button className={`${btn.secondary} px-2.5 py-1.5`} onClick={onUp} disabled={!onUp || busy} aria-label={`Move question ${number} earlier`}>
            <Icon name="arrowDown" className="size-4 rotate-180" />
          </button>
          <button className={`${btn.secondary} px-2.5 py-1.5`} onClick={onDown} disabled={!onDown || busy} aria-label={`Move question ${number} later`}>
            <Icon name="arrowDown" className="size-4" />
          </button>
          <button className={`${btn.secondary} px-3 py-1.5`} onClick={onEdit} aria-label={`Edit question ${number}`}>
            Edit
          </button>
          <button
            className={`${btn.danger} px-3 py-1.5`}
            disabled={remove.isPending}
            onClick={() => window.confirm('Remove this question?') && remove.mutate(q.id)}
            aria-label={`Remove question ${number}`}
          >
            <Icon name="trash" className="size-4" />
          </button>
        </div>
      </div>
      <AnswerKey question={{ ...q, options: null, correct_options: null }} />
      <ErrorNote error={remove.error} />
    </li>
  )
}

/** Drafts from this resume and this job. Hidden while AI writing is switched off. */
function InterviewDrafts({ plan, applicationId }: { plan: InterviewPlan; applicationId: number }) {
  const { data: status } = useAiStatus()
  const { data: generation } = useGeneration(plan.draft?.id, plan.draft)
  const create = useCreateGeneration()
  const save = useSavePrepared(applicationId, plan.round.id)
  const [count, setCount] = useState(5)
  if (!status?.enabled) return null
  const writing = isWritingAi(generation)

  return (
    <section className={`space-y-4 p-5 sm:p-6 ${card}`} aria-labelledby="drafts-heading">
      <div>
        <h2 id="drafts-heading" className="flex items-center gap-2 text-lg font-semibold text-ink-900">
          <Icon name="sparkles" className="size-4 text-brand-600" /> Draft questions with AI
        </h2>
        <p className="mt-1 max-w-3xl text-sm text-slate-600">
          The AI writes questions about lines in their resume, skills the job asks for and the job’s duties. It isn’t given their name or
          contact details. Check each draft: some are too general, and nothing is asked until you add it.
        </p>
      </div>
      {plan.can_draft ? (
        <form
          className="flex flex-wrap items-end gap-3"
          aria-label="Draft interview questions"
          onSubmit={(e) => {
            e.preventDefault()
            create.mutate({ kind: 'interview_draft', applicationId, roundId: plan.round.id, request: { count } })
          }}
        >
          <label className="w-32 text-sm font-medium text-slate-700">
            How many
            <select className={`${input} mt-1`} value={count} onChange={(e) => setCount(Number(e.target.value))}>
              {[1, 2, 3, 4, 5, 6, 7, 8].map((n) => (
                <option key={n}>{n}</option>
              ))}
            </select>
          </label>
          <button type="submit" className={btn.primary} disabled={writing || create.isPending || !status.ready}>
            <Icon name="sparkles" className="size-4" /> {writing ? 'Drafting…' : generation ? 'Draft new ones' : 'Draft questions'}
          </button>
          {generation && !writing && <p className="pb-2.5 text-xs text-slate-500">New drafts replace the ones below. Questions you added stay.</p>}
        </form>
      ) : (
        <p className="text-sm text-slate-500">The estimate for this application isn’t ready, so there is nothing to draft from yet.</p>
      )}
      {create.error && (
        <p role="alert" className="text-sm text-red-600">
          {aiErrorMessage(create.error)}
        </p>
      )}
      {!status.ready && <AiNotReady status={status} />}
      {generation && (
        <QuestionDrafts
          key={generation.id}
          generation={generation}
          save={save}
          types={INTERVIEW_TYPES}
          topics={[]}
          addLabel="Add question"
        />
      )}
    </section>
  )
}
