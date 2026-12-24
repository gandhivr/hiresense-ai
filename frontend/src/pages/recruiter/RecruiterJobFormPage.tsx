import { Link, useNavigate, useParams } from 'react-router'
import { ErrorNote, PageHeader } from '../../components/ui'
import { btn } from '../../lib/styles'
import JobForm from '../../features/jobs/JobForm'
import { useJob, useSaveJob } from '../../features/jobs/hooks'

/** /recruiter/jobs/new and /recruiter/jobs/:id/edit */
export default function RecruiterJobFormPage() {
  const params = useParams()
  const id = params.id ? Number(params.id) : undefined
  const navigate = useNavigate()
  const save = useSaveJob(id)
  const existing = useJob(id ?? NaN)

  const back = (
    <Link to="/recruiter/jobs" className={btn.secondary}>
      Back to jobs
    </Link>
  )

  if (id && existing.isLoading) return <p className="text-slate-500">Loading…</p>
  if (id && existing.error) return <ErrorNote error={existing.error} />

  return (
    <section className="space-y-6">
      <PageHeader
        title={id ? 'Edit job' : 'New job'}
        subtitle={id ? undefined : 'New jobs start as drafts. Publish when you are ready for candidates to see it.'}
        actions={back}
      />
      <JobForm
        key={existing.data?.updated_at ?? 'new'}
        initial={existing.data}
        submitLabel={id ? 'Save changes' : 'Save draft'}
        onSubmit={(input) => save.mutateAsync(input).then(() => navigate('/recruiter/jobs'))}
      />
    </section>
  )
}
