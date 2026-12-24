import { useState } from 'react'
import { Link } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton, StatusBadge } from '../../components/ui'
import { useAnalyses } from '../../features/analyses/hooks'
import { formatDate } from '../../lib/format'
import { btn } from '../../lib/styles'

/** Every analysis the candidate has run, newest first. */
export default function AnalysesPage() {
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useAnalyses({ page })

  return (
    <section className="space-y-6">
      <PageHeader
        title="My analyses"
        subtitle="Each one compares a resume with a job, with the evidence behind every skill. Only you can see them."
        actions={
          <Link to="/candidate/jobs" className={btn.primary}>
            Analyse a job
          </Link>
        }
      />
      <ErrorNote error={error} />
      {isLoading && (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-20 w-full rounded-2xl" />
          <Skeleton className="h-20 w-full rounded-2xl" />
        </div>
      )}
      {data && data.data.length === 0 && (
        <EmptyState title="No analyses yet">
          Open a job or one of your job targets and choose “Analyse my resume”.
        </EmptyState>
      )}
      <ul className="space-y-3">
        {data?.data.map((a) => (
          <li key={a.id}>
            <Link
              to={`/candidate/analyses/${a.id}`}
              className="group flex items-center gap-4 rounded-2xl border border-slate-200/80 bg-white/90 p-4 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_8px_24px_-12px_rgb(15_23_42/0.08)] transition duration-300 hover:-translate-y-0.5 hover:border-brand-200 sm:p-5"
            >
              <span
                className={`grid size-14 shrink-0 place-items-center rounded-2xl font-display text-2xl tabular-nums ${
                  a.status === 'completed' && a.score !== null
                    ? 'bg-ink-950 text-white shadow-lg shadow-brand-900/20'
                    : 'bg-slate-100 text-slate-400'
                }`}
                aria-label={a.score !== null ? `Estimated match ${a.score}` : 'No estimate'}
              >
                {a.status === 'completed' ? (a.score ?? '—') : '·'}
              </span>
              <div className="min-w-0 flex-1">
                <p className="truncate font-semibold text-ink-900">
                  {a.job.title}
                  {a.job.is_personal && <span className="ml-2 text-xs font-normal text-slate-400">job target</span>}
                </p>
                <p className="truncate text-sm text-slate-500">
                  {a.resume.filename} · {formatDate(a.completed_at ?? a.created_at)}
                </p>
              </div>
              {a.status !== 'completed' && (
                <StatusBadge status={a.status} label={a.status === 'failed' ? 'No estimate' : undefined} />
              )}
              <Icon
                name="arrowRight"
                className="size-4 shrink-0 text-slate-300 transition duration-300 ease-out-expo group-hover:translate-x-1 group-hover:text-brand-500"
              />
            </Link>
          </li>
        ))}
      </ul>
      {data && <Pagination page={page} lastPage={data.meta.last_page} onChange={setPage} />}
    </section>
  )
}
