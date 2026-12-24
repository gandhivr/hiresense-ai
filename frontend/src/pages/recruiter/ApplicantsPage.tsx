import { useState } from 'react'
import { Link, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton, StatusBadge } from '../../components/ui'
import { CoverageBar, StageBadge } from '../../features/applications/components'
import { stageLabel, useApplicants, type Applicant, type Stage } from '../../features/applications/hooks'
import { useJob } from '../../features/jobs/hooks'
import { ApiError } from '../../lib/api'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'

const TABS: Stage[] = ['applied', 'reviewing', 'interview', 'offer', 'rejected', 'withdrawn']

/** Applicants for one job (/recruiter/jobs/:id/applicants), in the order they applied. */
export default function ApplicantsPage() {
  const jobId = Number(useParams().id)
  const { data: job } = useJob(jobId)
  const [stage, setStage] = useState<Stage | ''>('')
  const [order, setOrder] = useState<'oldest' | 'newest'>('oldest')
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useApplicants(jobId, { stage, order, page })
  const counts = data?.meta.stage_counts
  const total = counts ? Object.values(counts).reduce((a, b) => a + b, 0) : undefined

  if (error instanceof ApiError && error.status === 404) {
    return <EmptyState title="This job isn’t available">It may belong to another organization, or the link may be wrong.</EmptyState>
  }

  return (
    <section className="space-y-6">
      <PageHeader
        eyebrow="Applicants"
        title={job?.title ?? 'Applicants'}
        subtitle="Listed in the order they applied. HireSense doesn’t rank people: open each application to read the evidence and decide."
        actions={
          <>
            <Link to="/recruiter/jobs" className={btn.secondary}>
              All jobs
            </Link>
            <Link to={`/recruiter/jobs/${jobId}`} className={btn.secondary}>
              View job
            </Link>
          </>
        }
      />
      {job && job.status !== 'published' && (
        <p className="flex items-center gap-2 text-sm text-slate-500">
          <StatusBadge status={job.status} /> Candidates can’t apply right now. Existing applications stay here.
        </p>
      )}

      <div className="flex flex-wrap items-end justify-between gap-3 border-b border-slate-200">
        <div className="-mb-px flex gap-1 overflow-x-auto" role="tablist" aria-label="Filter by stage">
          {[{ value: '' as const, label: 'All', n: total }, ...TABS.map((s) => ({ value: s, label: stageLabel(s, 'team'), n: counts?.[s] }))].map(
            (t) => (
              <button
                key={t.value}
                role="tab"
                aria-selected={stage === t.value}
                className={`flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2 text-sm ${
                  stage === t.value ? 'border-brand-600 font-medium text-brand-700' : 'border-transparent text-slate-600 hover:text-slate-900'
                }`}
                onClick={() => {
                  setStage(t.value)
                  setPage(1)
                }}
              >
                {t.label}
                {t.n !== undefined && (
                  <span className="rounded-full bg-slate-100 px-1.5 text-[11px] tabular-nums text-slate-500">{t.n}</span>
                )}
              </button>
            ),
          )}
        </div>
        <label className="mb-2 flex items-center gap-2 text-sm text-slate-500">
          Order
          <select
            className="rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm text-slate-700"
            value={order}
            onChange={(e) => {
              setOrder(e.target.value as 'oldest' | 'newest')
              setPage(1)
            }}
          >
            <option value="oldest">Oldest first</option>
            <option value="newest">Newest first</option>
          </select>
        </label>
      </div>

      <ErrorNote error={error instanceof ApiError && error.status === 404 ? null : error} />
      {isLoading && (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-24 w-full rounded-2xl" />
          <Skeleton className="h-24 w-full rounded-2xl" />
        </div>
      )}
      {data && data.data.length === 0 && (
        <EmptyState title={stage ? `No one in “${stageLabel(stage, 'team')}”` : 'No applicants yet'}>
          {stage ? 'Try another stage.' : 'Applications appear here as candidates apply.'}
        </EmptyState>
      )}

      <ul className="space-y-3">
        {data?.data.map((a) => (
          <ApplicantRow key={a.id} applicant={a} />
        ))}
      </ul>
      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={setPage} />}
    </section>
  )
}

function ApplicantRow({ applicant: a }: { applicant: Applicant }) {
  const coverage = a.summary?.coverage
  const working = a.summary?.status === 'queued' || a.summary?.status === 'running'
  return (
    <li>
      <Link
        to={`/recruiter/applications/${a.id}`}
        className={`group grid gap-4 p-5 transition duration-300 hover:-translate-y-0.5 hover:border-brand-200 md:grid-cols-[minmax(0,1fr)_minmax(0,24rem)_auto] md:items-center ${card}`}
      >
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <span className="font-semibold text-ink-900 group-hover:underline">{a.candidate?.name}</span>
            <StageBadge stage={a.stage} viewer="team" />
          </div>
          <p className="mt-1 truncate text-sm text-slate-500">
            {a.candidate?.email} · Applied {formatDate(a.applied_at)}
          </p>
        </div>
        <div className="space-y-2.5">
          {coverage ? (
            <>
              <CoverageBar label="Required" coverage={coverage.required} />
              <CoverageBar label="Preferred" coverage={coverage.preferred} />
            </>
          ) : (
            <p className="text-xs text-slate-400">
              {working ? 'Calculating the evidence summary…' : a.summary?.status === 'failed' ? 'No estimate yet; open to try again.' : '—'}
            </p>
          )}
        </div>
        <span className="hidden items-center gap-1 text-sm font-semibold text-brand-600 md:flex">
          Review <Icon name="arrowRight" className="size-4 transition group-hover:translate-x-0.5" />
        </span>
      </Link>
    </li>
  )
}
