import { useState } from 'react'
import { Link } from 'react-router'
import Reveal from '../../components/Reveal'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton } from '../../components/ui'
import { StageBadge, StageTrack } from '../../features/applications/components'
import { useMyApplications } from '../../features/applications/hooks'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** The candidate's applications (/candidate/applications), newest first. */
export default function ApplicationsPage() {
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useMyApplications(page)

  return (
    <section className="space-y-6">
      <PageHeader
        title="Applications"
        subtitle="Where each application stands. The hiring team moves it through its stages; you can withdraw at any time."
        actions={
          <Link to="/candidate/jobs" className={btn.secondary}>
            Browse jobs
          </Link>
        }
      />
      <ErrorNote error={error} />
      {isLoading && (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-28 w-full rounded-2xl" />
          <Skeleton className="h-28 w-full rounded-2xl" />
        </div>
      )}
      {data && data.data.length === 0 && (
        <EmptyState title="No applications yet">
          Open a job and choose “Apply with this resume”.{' '}
          <Link to="/candidate/jobs" className={btn.link}>
            Browse jobs
          </Link>
        </EmptyState>
      )}
      <ul className="space-y-3">
        {data?.data.map((a, i) => (
          <li key={a.id}>
            <Reveal delay={Math.min(i, 6) * 50}>
              <Link
                to={`/candidate/applications/${a.id}`}
                className={`group grid gap-5 p-5 transition duration-300 hover:-translate-y-0.5 hover:border-brand-200 md:grid-cols-[1fr_minmax(0,22rem)] md:items-center ${card}`}
              >
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="truncate font-semibold text-ink-900 group-hover:underline">{a.job?.title}</span>
                    <StageBadge stage={a.stage} viewer="candidate" />
                  </div>
                  <p className="mt-1 text-sm text-slate-500">
                    {[a.job?.organization, `Applied ${formatDate(a.applied_at)}`].filter(Boolean).join(' · ')}
                    {a.stage_changed_at !== a.applied_at && ` · Updated ${formatDate(a.stage_changed_at)}`}
                  </p>
                  <p className="mt-2 flex items-center gap-1.5 text-xs text-slate-400">
                    <Icon name="file" className="size-3.5" /> {a.resume.filename}
                  </p>
                </div>
                <StageTrack stage={a.stage} viewer="candidate" />
              </Link>
            </Reveal>
          </li>
        ))}
      </ul>
      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={setPage} />}
    </section>
  )
}
