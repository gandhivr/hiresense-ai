import { Link, useParams } from 'react-router'
import { useMe } from '../auth/useAuth'
import { EmptyState, ErrorNote, PageHeader, SkillChips, Skeleton, StatusBadge } from '../components/ui'
import { formatDate } from '../lib/format'
import { btn, card } from '../lib/styles'
import { Icon } from '../components/icons'
import { AnalyzePanel } from '../features/analyses/components'
import { ApplyPanel } from '../features/applications/components'
import { useJob } from '../features/jobs/hooks'
import { LOCATION_LABELS } from '../features/jobs/types'
import { ApiError } from '../lib/api'

/** Job detail for candidates (/candidate/jobs/:id) and recruiters (/recruiter/jobs/:id). */
export default function JobDetailPage() {
  const id = Number(useParams().id)
  const { data: user } = useMe()
  const { data: job, isLoading, error } = useJob(id)
  const backTo = user?.role === 'recruiter' ? '/recruiter/jobs' : job?.is_personal ? '/candidate/targets' : '/candidate/jobs'

  if (isLoading) {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-12 w-2/3" />
        <Skeleton className="h-4 w-1/3" />
        <Skeleton className="mt-8 h-64 w-full rounded-2xl" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This job isn’t available">It may have closed, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!job) return null

  const facts = [
    job.organization?.name,
    job.location_type && LOCATION_LABELS[job.location_type],
    job.location,
    job.experience_min_years !== null && `${job.experience_min_years}+ years`,
  ].filter(Boolean)

  return (
    <article className="space-y-6">
      <PageHeader
        title={job.title}
        subtitle={facts.join(' · ') || undefined}
        actions={
          <>
            <Link to={backTo} className={btn.secondary}>
              Back
            </Link>
            {job.can.update && (
              <Link to={`/recruiter/jobs/${job.id}/edit`} className={btn.secondary}>
                Edit
              </Link>
            )}
            {job.can.update && user?.role === 'recruiter' && (
              <Link to={`/recruiter/jobs/${job.id}/assessment`} className={btn.secondary}>
                <Icon name="layers" className="size-4" /> Assessment
              </Link>
            )}
            {job.can.update && job.status !== 'draft' && (
              <Link to={`/recruiter/jobs/${job.id}/applicants`} className={btn.primary}>
                <Icon name="users" className="size-4" /> Applicants
              </Link>
            )}
          </>
        }
      />
      <div className="flex items-center gap-3 text-sm text-slate-500">
        <StatusBadge status={job.status} />
        {job.published_at && <span>Published {formatDate(job.published_at)}</span>}
      </div>

      <div className="grid gap-6 md:grid-cols-3">
        <section className={`p-6 sm:p-8 md:col-span-2 ${card}`}>
          <h2 className="mb-4 text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Description</h2>
          <p className="whitespace-pre-line text-[15px] leading-7 text-slate-700">{job.description}</p>
        </section>
        <aside className={`h-fit space-y-6 p-6 md:sticky md:top-24 ${card}`}>
          <div>
            <h2 className="mb-3 flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
              <span className="size-1.5 rounded-full bg-brand-500" aria-hidden="true" />
              Required skills
            </h2>
            <SkillChips skills={job.required_skills} />
          </div>
          <div>
            <h2 className="mb-3 flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
              <span className="size-1.5 rounded-full bg-slate-400" aria-hidden="true" />
              Preferred skills
            </h2>
            <SkillChips skills={job.preferred_skills} tone="slate" />
          </div>
          {user?.role === 'candidate' && (
            <>
              <ApplyPanel job={job} />
              <AnalyzePanel jobId={job.id} />
            </>
          )}
        </aside>
      </div>
    </article>
  )
}
