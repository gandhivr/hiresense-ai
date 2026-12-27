import { useState } from 'react'
import { Link } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, SkillChips, StatusBadge } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { btn } from '../../lib/styles'
import { useAiStatus } from '../../features/ai/hooks'
import { useJobAction, useRecruiterJobs } from '../../features/jobs/hooks'
import type { Job, JobStatus } from '../../features/jobs/types'
import { ApiError } from '../../lib/api'

const TABS: { value: JobStatus | ''; label: string }[] = [
  { value: '', label: 'All' },
  { value: 'draft', label: 'Drafts' },
  { value: 'published', label: 'Published' },
  { value: 'closed', label: 'Closed' },
]

export default function RecruiterJobsPage() {
  const [status, setStatus] = useState<JobStatus | ''>('')
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useRecruiterJobs(status, page)
  const { data: ai } = useAiStatus()
  const [published, setPublished] = useState<Job | null>(null)

  return (
    <section className="space-y-6">
      <PageHeader
        title="Jobs"
        subtitle="Create drafts, publish them for candidates, review who applied, and close them when hiring ends."
        actions={
          <Link to="/recruiter/jobs/new" className={btn.primary}>
            New job
          </Link>
        }
      />

      <div className="flex gap-1 border-b border-slate-200" role="tablist">
        {TABS.map((t) => (
          <button
            key={t.value}
            role="tab"
            aria-selected={status === t.value}
            className={`-mb-px border-b-2 px-3 py-2 text-sm ${
              status === t.value ? 'border-brand-600 font-medium text-brand-700' : 'border-transparent text-slate-600 hover:text-slate-900'
            }`}
            onClick={() => {
              setStatus(t.value)
              setPage(1)
            }}
          >
            {t.label}
          </button>
        ))}
      </div>

      {published && ai?.auto_draft_rounds && ai.question_writer.ready && (
        <p role="status" className="flex items-start gap-2 rounded-2xl border border-brand-200/70 bg-brand-50/50 p-4 text-sm text-brand-800">
          <Icon name="sparkles" className="mt-0.5 size-4 shrink-0" />
          <span>
            “{published.title}” is published. If it has no assessment rounds yet, the AI is now drafting a technical test and an interview for
            it.{' '}
            <Link to={`/recruiter/jobs/${published.id}/assessment`} className={btn.link}>
              Read and approve them
            </Link>
          </span>
        </p>
      )}
      <ErrorNote error={error} />
      {isLoading && <p className="text-slate-500">Loading jobs…</p>}
      {data && data.data.length === 0 && (
        <EmptyState title="No jobs here yet">
          <Link to="/recruiter/jobs/new" className={btn.link}>
            Create your first job
          </Link>
        </EmptyState>
      )}

      <ul className="space-y-3">
        {data?.data.map((job) => <RecruiterJobRow key={job.id} job={job} onFirstPublish={setPublished} />)}
      </ul>
      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={setPage} />}
    </section>
  )
}

function RecruiterJobRow({ job, onFirstPublish }: { job: Job; onFirstPublish: (job: Job) => void }) {
  const action = useJobAction()
  const [error, setError] = useState<string | null>(null)

  const run = (kind: 'publish' | 'close' | 'delete') => {
    if (kind === 'delete' && !window.confirm(`Delete the draft "${job.title}"? This cannot be undone.`)) return
    if (kind === 'close' && !window.confirm(`Close "${job.title}"? Candidates will no longer see it.`)) return
    setError(null)
    action.mutate(
      { id: job.id, action: kind },
      {
        onSuccess: () => kind === 'publish' && job.status === 'draft' && onFirstPublish(job),
        onError: (e) => setError(e instanceof ApiError ? (Object.values(e.fieldErrors)[0]?.[0] ?? e.message) : 'Action failed.'),
      },
    )
  }

  return (
    <li className="space-y-3 rounded-2xl border border-slate-200/80 bg-white/90 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_8px_24px_-12px_rgb(15_23_42/0.08)] p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <div className="flex items-center gap-2">
            <Link to={`/recruiter/jobs/${job.id}`} className="font-semibold hover:underline">
              {job.title}
            </Link>
            <StatusBadge status={job.status} />
          </div>
          <p className="text-sm text-slate-500">
            {job.status === 'published' ? `Published ${formatDate(job.published_at)}` : `Updated ${formatDate(job.updated_at)}`}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {job.status !== 'draft' && (
            <Link to={`/recruiter/jobs/${job.id}/applicants`} className={btn.secondary}>
              <Icon name="users" className="size-4" />
              {job.applications_count ?? 0} {job.applications_count === 1 ? 'applicant' : 'applicants'}
              {(job.new_applications_count ?? 0) > 0 && (
                <span className="rounded-full bg-brand-600 px-1.5 text-[11px] font-semibold text-white">
                  {job.new_applications_count} new
                </span>
              )}
            </Link>
          )}
          {job.can.update && (
            <Link to={`/recruiter/jobs/${job.id}/edit`} className={btn.secondary}>
              Edit
            </Link>
          )}
          {job.status !== 'published' && job.can.update && (
            <button className={btn.primary} disabled={action.isPending} onClick={() => run('publish')}>
              {job.status === 'closed' ? 'Reopen' : 'Publish'}
            </button>
          )}
          {job.status === 'published' && (
            <button className={btn.secondary} disabled={action.isPending} onClick={() => run('close')}>
              Close
            </button>
          )}
          {job.can.delete && (
            <button className={btn.danger} disabled={action.isPending} onClick={() => run('delete')}>
              Delete
            </button>
          )}
        </div>
      </div>
      <SkillChips skills={job.required_skills} />
      {error && (
        <p role="alert" className="text-sm text-red-600">
          {error}
        </p>
      )}
    </li>
  )
}
