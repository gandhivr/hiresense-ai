import { Link } from 'react-router'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { AttemptStatusChip } from '../../features/assessments/components'
import { useMyAssessments, type Attempt } from '../../features/assessments/hooks'
import { formatDate, formatDateTime } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** Assessments hiring teams have invited this candidate to (/candidate/assessments). */
export default function AssessmentsPage() {
  const { data, isLoading, error } = useMyAssessments()
  const open = (data ?? []).filter((a) => a.status === 'invited' || a.status === 'in_progress')
  const rest = (data ?? []).filter((a) => a.status === 'submitted' || a.status === 'expired')

  return (
    <section className="space-y-8">
      <PageHeader
        title="Assessments"
        subtitle="Tests and written interviews hiring teams have invited you to. Each one is timed from the moment you press Start."
      />
      <ErrorNote error={error} />
      {isLoading && <Skeleton className="h-32 w-full rounded-2xl" />}
      {data && data.length === 0 && (
        <EmptyState title="No assessments yet">
          When a hiring team invites you to an assessment for one of your applications, it appears here and you get an email.
        </EmptyState>
      )}
      {open.length > 0 && (
        <div className="space-y-3">
          <h2 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">To do</h2>
          <ul className="space-y-3">
            {open.map((a) => (
              <AttemptRow key={a.id} attempt={a} />
            ))}
          </ul>
        </div>
      )}
      {rest.length > 0 && (
        <div className="space-y-3">
          <h2 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Earlier</h2>
          <ul className="space-y-3">
            {rest.map((a) => (
              <AttemptRow key={a.id} attempt={a} />
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}

function AttemptRow({ attempt: a }: { attempt: Attempt }) {
  const when =
    a.status === 'invited'
      ? `Start by ${formatDateTime(a.available_until)}`
      : a.status === 'in_progress'
        ? `Time ends ${formatDateTime(a.deadline_at)}`
        : a.status === 'submitted'
          ? `Submitted ${formatDate(a.submitted_at)}`
          : `Expired ${formatDate(a.available_until)}`

  return (
    <li className={`flex flex-wrap items-center justify-between gap-4 p-5 ${card}`}>
      <div className="min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <p className="font-semibold text-ink-900">{a.round.title}</p>
          {a.try_number > 1 && <span className="text-sm text-slate-500">Retest · try {a.try_number}</span>}
          <AttemptStatusChip status={a.status} viewer="candidate" />
        </div>
        <p className="mt-1 text-sm text-slate-500">
          {[a.job?.title, a.job?.organization].filter(Boolean).join(' · ')} · {a.round.type_label} · {a.round.minutes} minutes
          {a.question_count ? ` · ${a.question_count} questions` : ''}
        </p>
        <p className={`mt-1 text-sm ${a.status === 'invited' || a.status === 'in_progress' ? 'font-medium text-brand-700' : 'text-slate-400'}`}>{when}</p>
      </div>
      {a.status === 'in_progress' ? (
        <Link to={`/candidate/assessments/${a.id}/take`} className={btn.primary}>
          Continue
        </Link>
      ) : (
        <Link to={`/candidate/assessments/${a.id}`} className={a.status === 'invited' ? btn.primary : btn.secondary}>
          {a.status === 'invited' ? 'Read and start' : 'Details'}
        </Link>
      )}
    </li>
  )
}
