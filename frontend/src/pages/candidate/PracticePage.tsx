import { useState } from 'react'
import { Link } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton, StatusBadge } from '../../components/ui'
import { isWritingAi, useAiStatus, useInterviewSets } from '../../features/ai/hooks'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** The candidate's saved interview practice sets (/candidate/practice). */
export default function PracticePage() {
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useInterviewSets(page)
  const { data: status } = useAiStatus()

  return (
    <div className="space-y-8">
      <PageHeader
        eyebrow="Interview practice"
        title="Practice sets"
        subtitle="Questions written for one job at a time, from your match analysis. Answer out loud, then compare with what a strong answer covers."
        actions={
          <Link to="/candidate/analyses" className={btn.secondary}>
            <Icon name="history" className="size-4" /> Your analyses
          </Link>
        }
      />
      {status && !status.enabled && (
        <p className="flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-sm text-slate-600">
          <Icon name="info" className="mt-0.5 size-4 shrink-0" />
          AI writing is switched off on this HireSense, so new sets can’t be written. Saved sets stay here.
        </p>
      )}
      {error && <ErrorNote error={error} />}
      {isLoading ? (
        <div className="grid gap-4 md:grid-cols-2">
          <Skeleton className="h-32 w-full rounded-2xl" />
          <Skeleton className="h-32 w-full rounded-2xl" />
        </div>
      ) : data && data.data.length === 0 ? (
        <EmptyState title="No practice sets yet">
          Open one of your analyses and choose “Write practice questions”.{' '}
          <Link to="/candidate/analyses" className={btn.link}>
            Go to analyses
          </Link>
        </EmptyState>
      ) : (
        <ul className="grid gap-4 md:grid-cols-2">
          {data?.data.map((s) => {
            const total = s.questions_count ?? 0
            const done = s.practiced_count ?? 0
            return (
              <li key={s.id}>
                <Link
                  to={`/candidate/practice/${s.id}`}
                  className={`group block h-full p-5 transition duration-300 hover:-translate-y-0.5 hover:border-slate-300 ${card}`}
                >
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="truncate font-semibold text-ink-900">{s.job_title ?? 'A job'}</p>
                      <p className="mt-0.5 text-xs text-slate-500">Written {formatDate(s.created_at)}</p>
                    </div>
                    {isWritingAi(s) ? (
                      <StatusBadge status="running" label="Being written" />
                    ) : s.status === 'failed' ? (
                      <StatusBadge status="failed" label="Nothing written" />
                    ) : (
                      <Icon name="arrowRight" className="size-4 shrink-0 text-slate-400 transition group-hover:translate-x-0.5 group-hover:text-brand-600" />
                    )}
                  </div>
                  {s.status === 'completed' && total > 0 && (
                    <div className="mt-5">
                      <div className="flex items-baseline justify-between text-xs text-slate-500">
                        <span>Practised</span>
                        <span className="tabular-nums">
                          <span className="font-semibold text-ink-900">{done}</span> of {total}
                        </span>
                      </div>
                      <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-slate-100">
                        <div
                          className="h-full rounded-full bg-linear-to-r from-match-400 to-brand-500 transition-[width] duration-700"
                          style={{ width: `${(done / total) * 100}%` }}
                        />
                      </div>
                    </div>
                  )}
                </Link>
              </li>
            )
          })}
        </ul>
      )}
      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={setPage} />}
    </div>
  )
}
