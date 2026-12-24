import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { WorkingCard } from '../../features/analyses/components'
import { AiFailedNote, AiLabel } from '../../features/ai/components'
import {
  CATEGORY_LABEL,
  aiErrorMessage,
  isWritingAi,
  useAiStatus,
  useCreateGeneration,
  useDeleteGeneration,
  useGeneration,
  usePractice,
  type AiGeneration,
  type InterviewQuestion,
  type QuestionCategory,
} from '../../features/ai/hooks'
import { ApiError } from '../../lib/api'
import { btn, card } from '../../lib/styles'

const ORDER: QuestionCategory[] = ['technical', 'behavioural', 'scenario']

/** One practice set (/candidate/practice/:id): follows it while it's written, then the questions to practise. */
export default function PracticeSetPage() {
  const id = Number(useParams().id)
  const { data: set, isLoading, error } = useGeneration(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-2/3" />
        <Skeleton className="h-64 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This practice set isn’t available">It may have been deleted, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!set || set.kind !== 'interview_questions') return null

  const questions = set.questions ?? []
  const done = questions.filter((q) => q.practiced).length

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow="Interview practice"
        title={set.job_title ?? 'Practice set'}
        subtitle={set.status === 'completed' ? <AiLabel generation={set} /> : undefined}
        actions={<Actions set={set} />}
      />

      {isWritingAi(set) ? (
        <WorkingCard
          title={
            <>
              Writing questions for <em className="text-gradient pr-1">this job</em>
            </>
          }
          steps={['Reading what the job asks for', 'Aiming at your strengths and your gaps', 'Noting what a strong answer covers']}
        >
          <p className="mt-4 text-xs text-white/45">
            A model running on this computer can take a minute or two. It carries on in the background: you can leave this page
            and find the set under Practice.
          </p>
        </WorkingCard>
      ) : set.status === 'failed' ? (
        <AiFailedNote message={set.error_message} action={<WriteAgain set={set} />} />
      ) : (
        <>
          <div className={`flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-6 ${card}`}>
            <div className="max-w-2xl">
              <p className="font-semibold text-ink-900">How to use these</p>
              <p className="mt-1 text-sm text-slate-600">
                Answer each one out loud, as you would in the interview. Then open “What a strong answer covers” and compare. Tick a
                question once you’ve practised it.
              </p>
            </div>
            <div className="w-full shrink-0 sm:w-48" aria-label={`${done} of ${questions.length} practised`}>
              <div className="flex items-baseline justify-between text-xs text-slate-500">
                <span>Practised</span>
                <span className="tabular-nums">
                  <span className="font-semibold text-ink-900">{done}</span> of {questions.length}
                </span>
              </div>
              <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100">
                <div
                  className="h-full rounded-full bg-linear-to-r from-match-400 to-brand-500 transition-[width] duration-700"
                  style={{ width: `${questions.length ? (done / questions.length) * 100 : 0}%` }}
                />
              </div>
            </div>
          </div>

          {ORDER.map((category) => {
            const items = questions.filter((q) => q.category === category)
            if (items.length === 0) return null
            return (
              <section key={category} aria-labelledby={`cat-${category}`} className="space-y-4">
                <h2 id={`cat-${category}`} className="font-display text-2xl text-ink-900">
                  {CATEGORY_LABEL[category]}{' '}
                  <span className="text-base text-slate-400">
                    · {items.length} {items.length === 1 ? 'question' : 'questions'}
                  </span>
                </h2>
                <ol className="space-y-4">
                  {items.map((q) => (
                    <QuestionCard key={q.id} setId={set.id} question={q} number={questions.indexOf(q) + 1} />
                  ))}
                </ol>
              </section>
            )
          })}

          <p className="text-xs leading-relaxed text-slate-500">
            Written by an AI model from this job’s requirements and your analysis. Real interviews will differ: use these to
            practise, not as a script. They don’t predict what you’ll be asked or how you’ll do.
          </p>
        </>
      )}
    </article>
  )
}

function Actions({ set }: { set: AiGeneration }) {
  const navigate = useNavigate()
  const remove = useDeleteGeneration()
  return (
    <>
      <Link to="/candidate/practice" className={btn.secondary}>
        All sets
      </Link>
      {set.analysis_id !== null && (
        <Link to={`/candidate/analyses/${set.analysis_id}`} className={btn.secondary}>
          View analysis
        </Link>
      )}
      {!isWritingAi(set) && (
        <button
          className={btn.danger}
          disabled={remove.isPending}
          onClick={() =>
            window.confirm('Delete this practice set?') && remove.mutate(set.id, { onSuccess: () => navigate('/candidate/practice') })
          }
        >
          <Icon name="trash" className="size-4" /> Delete
        </button>
      )}
    </>
  )
}

function WriteAgain({ set }: { set: AiGeneration }) {
  const navigate = useNavigate()
  const { data: status } = useAiStatus()
  const create = useCreateGeneration()
  const error = aiErrorMessage(create.error)
  const analysisId = set.analysis_id
  if (analysisId === null || !status?.ready) return null
  return (
    <span className="inline-flex flex-col items-end gap-1">
      <button
        className={btn.primary}
        disabled={create.isPending}
        onClick={() =>
          create.mutate({ kind: 'interview_questions', analysisId }, { onSuccess: (g) => navigate(`/candidate/practice/${g.id}`) })
        }
      >
        <Icon name="refresh" className="size-4" /> {create.isPending ? 'Starting…' : 'Try again'}
      </button>
      {error && (
        <span role="alert" className="text-xs text-red-600">
          {error}
        </span>
      )}
    </span>
  )
}

function QuestionCard({ setId, question: q, number }: { setId: number; question: InterviewQuestion; number: number }) {
  const [open, setOpen] = useState(false)
  const practice = usePractice(setId)
  const focus =
    q.focus_type === 'skill' && q.focus ? `About ${q.focus}` : q.focus_type === 'responsibility' && q.focus ? `From the job: ${q.focus}` : null

  return (
    <li
      className={`p-5 transition duration-300 sm:p-6 ${card} ${q.practiced ? 'border-match-400/50! bg-match-200/15!' : ''}`}
    >
      <div className="flex items-start gap-4">
        <span
          className={`grid size-9 shrink-0 place-items-center rounded-full font-display text-lg ${
            q.practiced ? 'bg-match-400/20 text-match-600' : 'bg-brand-50 text-brand-700'
          }`}
          aria-hidden="true"
        >
          {q.practiced ? <Icon name="check" className="size-4" /> : number}
        </span>
        <div className="min-w-0 flex-1">
          {focus && <p className="text-[11px] font-medium uppercase tracking-[0.12em] text-slate-400">{focus}</p>}
          <p className="mt-1 text-lg leading-snug text-ink-900">{q.question}</p>
          {q.why && <p className="mt-2 text-sm text-slate-500">Why it’s asked: {q.why}</p>}

          {q.strong_answer.length > 0 && (
            <>
              <button
                type="button"
                className={`${btn.link} mt-3 inline-flex items-center gap-1`}
                aria-expanded={open}
                onClick={() => setOpen((o) => !o)}
              >
                What a strong answer covers
                <Icon name="chevronDown" className={`size-4 transition ${open ? 'rotate-180' : ''}`} />
              </button>
              <div className="expand" data-open={open} aria-hidden={!open}>
                <div>
                  <ul className="mt-3 space-y-1.5 border-l-2 border-brand-200 pl-4 text-sm text-slate-700">
                    {q.strong_answer.map((point) => (
                      <li key={point} className="list-disc marker:text-brand-300">
                        {point}
                      </li>
                    ))}
                  </ul>
                </div>
              </div>
            </>
          )}
        </div>
        <button
          type="button"
          className={`shrink-0 rounded-full border px-3 py-1.5 text-xs font-semibold transition ${
            q.practiced
              ? 'border-match-400/60 bg-white text-match-600 hover:bg-match-200/20'
              : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:text-ink-900'
          }`}
          aria-pressed={q.practiced}
          disabled={practice.isPending}
          onClick={() => practice.mutate({ questionId: q.id, practiced: !q.practiced })}
        >
          {q.practiced ? 'Practised' : 'Mark practised'}
        </button>
      </div>
    </li>
  )
}
