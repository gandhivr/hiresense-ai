import { useState } from 'react'
import { Link } from 'react-router'
import { ApiError } from '../../lib/api'
import { formatDate, formatDateTime } from '../../lib/format'
import { btn, card, input } from '../../lib/styles'
import type { Stage } from '../applications/hooks'
import { AttemptStatusChip } from './components'
import { marksSummary } from './format'
import { useApplicantAssessments, useCancelInvite, useInvite, type ApplicantAssessments, type AttemptReview } from './hooks'

const DAYS = [1, 2, 3, 5, 7, 14]

/** The applicant's assessment rounds, on their page in the hiring team's view: invite, cancel, open results. */
export default function ApplicantAssessmentsCard({ applicationId, jobId, stage }: { applicationId: number; jobId?: number; stage: Stage }) {
  const { data, isLoading, error } = useApplicantAssessments(applicationId)
  const closed = stage === 'withdrawn' || stage === 'rejected'

  return (
    <section className={`p-5 ${card}`} aria-labelledby="assessments-heading">
      <div className="flex items-center justify-between gap-3">
        <h2 id="assessments-heading" className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
          Assessments
        </h2>
        {jobId && (
          <Link to={`/recruiter/jobs/${jobId}/assessment`} className="text-xs font-semibold text-brand-600 hover:underline">
            Set up rounds
          </Link>
        )}
      </div>
      {isLoading && <p className="mt-3 text-sm text-slate-500">Loading…</p>}
      {error && <p className="mt-3 text-sm text-red-600">{error.message}</p>}
      {data && data.rounds.length === 0 && (
        <p className="mt-3 text-sm text-slate-500">This job has no assessment rounds yet.</p>
      )}
      {data && data.rounds.length > 0 && (
        <ol className="mt-4 space-y-3">
          {data.rounds.map((round, i) => (
            <RoundStatus
              key={round.id}
              step={i + 1}
              round={round}
              attempt={data.attempts.find((a) => a.round_id === round.id)}
              applicationId={applicationId}
              closed={closed}
            />
          ))}
        </ol>
      )}
      {data && data.rounds.length > 0 && (
        <p className="mt-4 text-xs text-slate-400">Invitations are emailed to the candidate. Results never move the application on their own.</p>
      )}
    </section>
  )
}

function RoundStatus({
  step,
  round,
  attempt,
  applicationId,
  closed,
}: {
  step: number
  round: ApplicantAssessments['rounds'][number]
  attempt?: AttemptReview
  applicationId: number
  closed: boolean
}) {
  const [inviting, setInviting] = useState(false)
  const cancel = useCancelInvite()
  const canInvite = !closed && (!attempt || attempt.status === 'expired')

  return (
    <li className="rounded-xl bg-slate-50/80 p-3">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-400">
            {step} · {round.type_label}
          </p>
          <p className="truncate text-sm font-semibold text-ink-900">{round.title}</p>
        </div>
        {attempt && <AttemptStatusChip status={attempt.status} viewer="team" />}
      </div>

      {attempt?.status === 'invited' && (
        <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
          <span>
            Start by {formatDate(attempt.available_until)}
            {attempt.round.extra_minutes > 0 && ` · +${attempt.round.extra_minutes} min`}
          </span>
          <button
            className="font-semibold text-red-600 hover:underline disabled:opacity-50"
            disabled={cancel.isPending}
            onClick={() => window.confirm('Cancel this invitation? The candidate’s link stops working.') && cancel.mutate(attempt.id)}
          >
            Cancel invitation
          </button>
        </div>
      )}
      {attempt?.status === 'in_progress' && (
        <p className="mt-2 text-xs text-slate-500">Started {formatDateTime(attempt.started_at)} · time ends {formatDateTime(attempt.deadline_at)}</p>
      )}
      {attempt?.status === 'submitted' && attempt.marks && (
        <div className="mt-2 space-y-2 text-xs">
          <p className="text-slate-600">
            {marksSummary(attempt.marks.awarded, attempt.marks.available)}
            {attempt.marks.to_mark > 0 && <span className="font-semibold text-amber-700"> · {attempt.marks.to_mark} to mark</span>}
          </p>
          <Link to={`/recruiter/assessments/${attempt.id}`} className={`${btn.secondary} w-full px-3 py-1.5`}>
            {attempt.marks.to_mark > 0 ? 'Read and mark answers' : 'Read answers'}
          </Link>
        </div>
      )}
      {attempt?.status === 'expired' && <p className="mt-2 text-xs text-slate-500">Not started by {formatDate(attempt.available_until)}.</p>}

      {canInvite && !inviting && (
        <button
          className={`${btn.primary} mt-3 w-full px-3 py-1.5`}
          disabled={round.questions === 0}
          title={round.questions === 0 ? 'Add questions to this round first' : undefined}
          onClick={() => setInviting(true)}
        >
          {attempt ? 'Invite again' : 'Invite'}
        </button>
      )}
      {canInvite && inviting && <InviteForm applicationId={applicationId} round={round} onDone={() => setInviting(false)} />}
      <ErrorText error={cancel.error} />
    </li>
  )
}

function InviteForm({
  applicationId,
  round,
  onDone,
}: {
  applicationId: number
  round: ApplicantAssessments['rounds'][number]
  onDone: () => void
}) {
  const [days, setDays] = useState(3)
  const [extra, setExtra] = useState('0')
  const invite = useInvite(applicationId)

  return (
    <form
      className="mt-3 space-y-2 border-t border-slate-200 pt-3"
      onSubmit={(e) => {
        e.preventDefault()
        invite.mutate({ round_id: round.id, days, extra_minutes: Number(extra) || 0 }, { onSuccess: onDone })
      }}
    >
      <p className="text-xs text-slate-600">
        {round.questions} questions in {round.duration_minutes} minutes. The timer starts when the candidate presses Start.
      </p>
      <div className="grid grid-cols-2 gap-2">
        <label className="text-xs font-medium text-slate-600">
          Start within
          <select className={`${input} mt-1 py-1.5`} value={days} onChange={(e) => setDays(Number(e.target.value))}>
            {DAYS.map((d) => (
              <option key={d} value={d}>
                {d} {d === 1 ? 'day' : 'days'}
              </option>
            ))}
          </select>
        </label>
        <label className="text-xs font-medium text-slate-600">
          Extra time (min)
          <input className={`${input} mt-1 py-1.5`} type="number" min={0} max={240} value={extra} onChange={(e) => setExtra(e.target.value)} />
        </label>
      </div>
      <p className="text-[11px] text-slate-400">Extra time is for adjustments a candidate has asked for.</p>
      <div className="flex gap-2">
        <button type="button" className={`${btn.secondary} flex-1 px-3 py-1.5`} onClick={onDone}>
          Cancel
        </button>
        <button type="submit" className={`${btn.primary} flex-1 px-3 py-1.5`} disabled={invite.isPending}>
          {invite.isPending ? 'Sending…' : 'Send invitation'}
        </button>
      </div>
      <ErrorText error={invite.error} />
    </form>
  )
}

function ErrorText({ error }: { error: unknown }) {
  if (!error) return null
  const message = error instanceof ApiError ? (Object.values(error.fieldErrors)[0]?.[0] ?? error.message) : 'Something went wrong.'
  return (
    <p role="alert" className="mt-2 text-xs text-red-600">
      {message}
    </p>
  )
}
