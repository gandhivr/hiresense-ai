import { useState } from 'react'
import { Link, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { useDeleteRound, useReorderRounds, useRounds, type Round } from '../../features/assessments/hooks'
import RoundBuilder from '../../features/assessments/RoundBuilder'
import RoundEditor from '../../features/assessments/RoundEditor'
import { useJob } from '../../features/jobs/hooks'
import { ApiError } from '../../lib/api'
import { btn, card } from '../../lib/styles'

const MAX_ROUNDS = 6

const TYPE_TONE: Record<Round['type'], string> = {
  aptitude: 'from-match-400 to-match-600',
  technical: 'from-brand-400 to-brand-700',
  interview: 'from-gap-300 to-gap-500',
}

/** A job's assessment rounds (/recruiter/jobs/:id/assessment), in the order candidates meet them. */
export default function JobAssessmentPage() {
  const jobId = Number(useParams().id)
  const { data: job, error: jobError } = useJob(jobId)
  const { data: rounds, isLoading, error } = useRounds(jobId)
  const [editing, setEditing] = useState<number | 'new' | null>(null)
  const reorder = useReorderRounds(jobId)
  const list = rounds ?? []

  const move = (index: number, by: -1 | 1) => {
    const ids = list.map((r) => r.id)
    const [id] = ids.splice(index, 1)
    ids.splice(index + by, 0, id)
    reorder.mutate(ids)
  }

  if (jobError || error) {
    const e = jobError ?? error
    return e instanceof ApiError && e.status === 404 ? (
      <EmptyState title="This job isn’t available">It may belong to another organization, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={e} />
    )
  }

  return (
    <section className="space-y-8">
      <PageHeader
        eyebrow={job ? `Assessment · ${job.title}` : 'Assessment'}
        title="Assessment rounds"
        subtitle="The rounds for this job, for example aptitude, then technical, then a written interview. You invite each applicant to a round from their page; nobody is invited, moved on or turned down automatically."
        actions={
          <>
            <Link to={`/recruiter/jobs/${jobId}`} className={btn.secondary}>
              Back to job
            </Link>
            <Link to="/recruiter/questions" className={btn.secondary}>
              Question bank
            </Link>
            {list.length < MAX_ROUNDS && (
              <button className={btn.primary} onClick={() => setEditing('new')} disabled={editing === 'new'}>
                <Icon name="plus" className="size-4" /> Add a round
              </button>
            )}
          </>
        }
      />

      {editing === 'new' && <RoundEditor jobId={jobId} onDone={() => setEditing(null)} />}
      {rounds && job && <RoundBuilder jobId={jobId} publishedAt={job.published_at} room={list.length < MAX_ROUNDS} />}

      {isLoading && <Skeleton className="h-40 w-full rounded-2xl" />}
      {rounds && list.length === 0 && editing !== 'new' && (
        <EmptyState title="No rounds yet">
          <p className="mx-auto max-w-md">
            Add the first round. Each one is a timed set of questions, from your question bank or prepared for each applicant.
          </p>
          <button className={`${btn.primary} mt-4`} onClick={() => setEditing('new')}>
            <Icon name="plus" className="size-4" /> Add a round
          </button>
        </EmptyState>
      )}

      <ol className="relative space-y-4">
        {list.map((round, i) =>
          editing === round.id ? (
            <li key={round.id}>
              <RoundEditor jobId={jobId} round={round} onDone={() => setEditing(null)} />
            </li>
          ) : (
            <RoundRow
              key={round.id}
              round={round}
              step={i + 1}
              onEdit={() => setEditing(round.id)}
              onUp={i > 0 ? () => move(i, -1) : undefined}
              onDown={i < list.length - 1 ? () => move(i, 1) : undefined}
              busy={reorder.isPending}
            />
          ),
        )}
      </ol>
      <ErrorNote error={reorder.error} />
    </section>
  )
}

function RoundRow({
  round: r,
  step,
  onEdit,
  onUp,
  onDown,
  busy,
}: {
  round: Round
  step: number
  onEdit: () => void
  onUp?: () => void
  onDown?: () => void
  busy: boolean
}) {
  const remove = useDeleteRound()
  const invited = r.attempts_count ?? 0
  const pool = r.pool ?? { questions: 0, marks: 0, draw: 0 }

  return (
    <li className={`flex gap-4 p-5 ${card}`}>
      <div
        className={`grid size-11 shrink-0 place-items-center rounded-2xl bg-linear-to-br ${TYPE_TONE[r.type]} font-display text-xl text-white shadow-md`}
        aria-hidden="true"
      >
        {step}
      </div>
      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
              Round {step} · {r.type_label}
            </p>
            <h2 className="mt-0.5 text-lg font-semibold text-ink-900">{r.title}</h2>
          </div>
          <div className="flex gap-1">
            <button className={`${btn.secondary} px-2.5 py-1.5`} onClick={onUp} disabled={!onUp || busy} aria-label={`Move ${r.title} earlier`}>
              <Icon name="arrowDown" className="size-4 rotate-180" />
            </button>
            <button className={`${btn.secondary} px-2.5 py-1.5`} onClick={onDown} disabled={!onDown || busy} aria-label={`Move ${r.title} later`}>
              <Icon name="arrowDown" className="size-4" />
            </button>
            <button className={`${btn.secondary} px-3 py-1.5`} onClick={onEdit}>
              Edit
            </button>
            <button
              className={`${btn.danger} px-3 py-1.5`}
              disabled={remove.isPending || invited > 0}
              title={invited > 0 ? 'Applicants have been invited to this round, so it stays. You can still edit it.' : undefined}
              onClick={() => window.confirm(`Remove the round “${r.title}”?`) && remove.mutate(r.id)}
              aria-label={`Remove ${r.title}`}
            >
              <Icon name="trash" className="size-4" />
            </button>
          </div>
        </div>
        <dl className="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-sm text-slate-600">
          <div>
            <dt className="sr-only">Time</dt>
            <dd>{r.duration_minutes} minutes</dd>
          </div>
          <div>
            <dt className="sr-only">Questions</dt>
            <dd className={pool.questions === 0 && r.type !== 'interview' ? 'font-medium text-amber-700' : ''}>
              {pool.questions === 0
                ? r.type === 'interview'
                  ? 'Questions prepared for each applicant'
                  : 'No questions yet'
                : pool.draw < pool.questions
                  ? `${pool.draw} of ${pool.questions} questions per candidate`
                  : `${pool.questions} ${pool.questions === 1 ? 'question' : 'questions'}, ${pool.marks} marks`}
              {pool.questions > 0 && r.type === 'interview' && ', plus those prepared for each applicant'}
            </dd>
          </div>
          {r.shuffle && <dd>Shuffled</dd>}
          <dd>{r.monitored ? (r.camera ? 'Monitored, camera on' : 'Monitored') : 'Not monitored'}</dd>
          {r.pass_mark && <dd>Pass mark guide {r.pass_mark}%</dd>}
          <dd className="text-slate-400">
            {invited} {invited === 1 ? 'applicant' : 'applicants'} invited
          </dd>
        </dl>
        {r.instructions && <p className="mt-2 line-clamp-2 text-sm text-slate-500">{r.instructions}</p>}
        <ErrorNote error={remove.error} />
      </div>
    </li>
  )
}
