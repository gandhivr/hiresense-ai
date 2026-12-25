import { useState } from 'react'
import { Link, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import SummaryCard from '../../features/ai/SummaryCard'
import { AnalysisReport } from '../../features/analyses/Report'
import { EstimateState, StageBadge, StageTrack, Timeline } from '../../features/applications/components'
import ApplicantAssessmentsCard from '../../features/assessments/ApplicantAssessments'
import {
  RECRUITER_STAGES,
  stageLabel,
  useAddNote,
  useApplicant,
  useMoveStage,
  type Applicant,
  type Stage,
} from '../../features/applications/hooks'
import { ApiError } from '../../lib/api'
import { formatDate } from '../../lib/format'
import { btn, card, input } from '../../lib/styles'

/** One application, for the hiring team (/recruiter/applications/:id): evidence, resume, stage and notes. */
export default function ApplicantPage() {
  const id = Number(useParams().id)
  const { data: a, isLoading, error } = useApplicant(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-1/2" />
        <Skeleton className="h-72 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This application isn’t available">It may belong to another organization, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!a) return null

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow={a.job ? `Applicant · ${a.job.title}` : 'Applicant'}
        title={a.candidate?.name ?? 'Applicant'}
        subtitle={
          <>
            <a href={`mailto:${a.candidate?.email}`} className="hover:underline">
              {a.candidate?.email}
            </a>{' '}
            · Applied {formatDate(a.applied_at)}
          </>
        }
        actions={
          <>
            {a.job && (
              <Link to={`/recruiter/jobs/${a.job.id}/applicants`} className={btn.secondary}>
                All applicants
              </Link>
            )}
            <a href={a.resume.file_url} target="_blank" rel="noopener" referrerPolicy="same-origin" className={btn.primary}>
              <Icon name="file" className="size-4" /> Open resume
            </a>
          </>
        }
      />

      <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <section className="min-w-0 space-y-5">
          <div>
            <h2 className="font-display text-3xl text-ink-900">Estimate and evidence</h2>
            <p className="mt-1 max-w-2xl text-slate-600">
              Calculated from the resume as it was sent ({a.resume.filename}). Read the quotes, and check anything marked “not found”
              in the resume itself: people describe the same skill in different words.
            </p>
          </div>
          <SummaryCard applicationId={a.id} analysis={a.analysis} latest={a.ai_summary} />
          <EstimateState applicationId={a.id} analysis={a.analysis}>
            {(run) => <AnalysisReport run={run} audience="recruiter" />}
          </EstimateState>
        </section>

        <aside className="space-y-6">
          <StageCard key={a.stage} applicant={a} />
          <ApplicantAssessmentsCard applicationId={a.id} jobId={a.job?.id} stage={a.stage} />
          <NotesCard applicant={a} />
          <section className={`p-5 ${card}`}>
            <h2 className="mb-4 text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Activity</h2>
            <Timeline entries={a.timeline ?? []} viewer="team" />
          </section>
        </aside>
      </div>
    </article>
  )
}

/** Move the application to another stage, optionally saying why. Keyed by stage, so it resets after a move. */
function StageCard({ applicant: a }: { applicant: Applicant }) {
  const move = useMoveStage()
  const [stage, setStage] = useState<Stage>(a.stage)
  const [note, setNote] = useState('')
  const changed = stage !== a.stage
  const error = move.error instanceof ApiError ? (move.error.messagesFor('stage')[0] ?? move.error.message) : null

  const save = () => {
    if (
      changed &&
      stage === 'rejected' &&
      !window.confirm('Mark as not selected? The candidate will see “Not moving forward”. Nothing is sent to them automatically.')
    ) {
      return
    }
    move.mutate({ id: a.id, stage, note: note.trim() }, { onSuccess: () => setNote('') })
  }

  return (
    <section className={`p-5 ${card}`}>
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Stage</h2>
        <StageBadge stage={a.stage} viewer="team" />
      </div>
      <div className="mt-5">
        <StageTrack stage={a.stage} timeline={a.timeline} viewer="team" />
      </div>

      {a.can_change_stage ? (
        <form
          className="mt-6 space-y-3"
          onSubmit={(e) => {
            e.preventDefault()
            save()
          }}
        >
          <label className="block text-sm font-medium text-slate-700">
            Move to
            <select className={`${input} mt-1`} value={stage} onChange={(e) => setStage(e.target.value as Stage)}>
              {RECRUITER_STAGES.map((s) => (
                <option key={s} value={s}>
                  {stageLabel(s, 'team')}
                  {s === a.stage ? ' (current)' : ''}
                </option>
              ))}
            </select>
          </label>
          {changed && (
            <p className="text-xs text-slate-500">
              The candidate will see “{stageLabel(stage, 'candidate')}”.
            </p>
          )}
          <label className="block text-sm font-medium text-slate-700">
            Why? <span className="font-normal text-slate-400">(optional, saved as a note)</span>
            <textarea
              className={`${input} mt-1 min-h-20`}
              maxLength={2000}
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder="For example: strong Django evidence; ask about testing in the interview."
            />
          </label>
          <button type="submit" className={`${btn.primary} w-full`} disabled={move.isPending || (!changed && note.trim() === '')}>
            {move.isPending ? 'Saving…' : changed ? `Move to ${stageLabel(stage, 'team')}` : 'Save note'}
          </button>
          {error && (
            <p role="alert" className="text-xs text-red-600">
              {error}
            </p>
          )}
        </form>
      ) : (
        <p className="mt-6 rounded-xl bg-slate-50 p-3 text-sm text-slate-600">
          The candidate withdrew on {formatDate(a.stage_changed_at)}, so the stage can’t change. You can still add notes.
        </p>
      )}
    </section>
  )
}

function NotesCard({ applicant: a }: { applicant: Applicant }) {
  const add = useAddNote()
  const [body, setBody] = useState('')
  const notes = a.notes ?? []
  const error = add.error instanceof ApiError ? (add.error.messagesFor('body')[0] ?? add.error.message) : null

  return (
    <section className={`p-5 ${card}`}>
      <h2 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Notes</h2>
      <p className="mt-1 text-xs text-slate-400">Only your hiring team sees these. Notes are kept as written.</p>
      {notes.length > 0 ? (
        <ul className="mt-4 space-y-3">
          {notes.map((n) => (
            <li key={n.id} className={`rounded-xl p-3 text-sm ${n.is_mine ? 'bg-brand-50/70' : 'bg-slate-50'}`}>
              <p className="whitespace-pre-line text-slate-800">{n.body}</p>
              <p className="mt-1.5 text-xs text-slate-400">
                {n.is_mine ? 'You' : (n.author?.name ?? 'A former team member')} · {formatDate(n.created_at)}
              </p>
            </li>
          ))}
        </ul>
      ) : (
        <p className="mt-4 text-sm text-slate-500">No notes yet.</p>
      )}
      <form
        className="mt-4 space-y-2"
        onSubmit={(e) => {
          e.preventDefault()
          if (body.trim()) add.mutate({ id: a.id, body: body.trim() }, { onSuccess: () => setBody('') })
        }}
      >
        <label className="sr-only" htmlFor="new-note">
          New note
        </label>
        <textarea
          id="new-note"
          className={`${input} min-h-20`}
          maxLength={2000}
          value={body}
          onChange={(e) => setBody(e.target.value)}
          placeholder="What did you notice? What should a colleague check?"
        />
        <button type="submit" className={`${btn.secondary} w-full`} disabled={add.isPending || body.trim() === ''}>
          {add.isPending ? 'Adding…' : 'Add note'}
        </button>
        {error && (
          <p role="alert" className="text-xs text-red-600">
            {error}
          </p>
        )}
      </form>
    </section>
  )
}
