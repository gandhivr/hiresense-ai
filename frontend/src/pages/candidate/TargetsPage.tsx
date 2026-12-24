import { useState } from 'react'
import { Link } from 'react-router'
import { EmptyState, ErrorNote, PageHeader, SkillChips } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { btn } from '../../lib/styles'
import JobForm from '../../features/jobs/JobForm'
import { useCreateTarget, useDeleteTarget, useJobTargets } from '../../features/jobs/hooks'

/** Private job descriptions the candidate pasted from elsewhere. */
export default function TargetsPage() {
  const { data: targets, isLoading, error } = useJobTargets()
  const create = useCreateTarget()
  const remove = useDeleteTarget()
  const [showForm, setShowForm] = useState(false)
  const [formKey, setFormKey] = useState(0)

  return (
    <section className="space-y-6">
      <PageHeader
        title="My job targets"
        subtitle="Paste job descriptions from other sites to compare them with your resume. Only you can see these."
        actions={
          !showForm && (
            <button className={btn.primary} onClick={() => setShowForm(true)}>
              Add a job description
            </button>
          )
        }
      />

      {showForm && (
        <div className="space-y-2">
          <JobForm
            key={formKey}
            variant="target"
            submitLabel="Save target"
            onSubmit={(input) =>
              create.mutateAsync(input).then(() => {
                setShowForm(false)
                setFormKey((k) => k + 1)
              })
            }
          />
          <button className={btn.link} onClick={() => setShowForm(false)}>
            Cancel
          </button>
        </div>
      )}

      <ErrorNote error={error ?? remove.error} />
      {isLoading && <p className="text-slate-500">Loading…</p>}
      {targets && targets.length === 0 && !showForm && (
        <EmptyState title="No job targets yet">Add a job description you found elsewhere to analyse it later.</EmptyState>
      )}

      <ul className="space-y-3">
        {targets?.map((t) => (
          <li key={t.id} className="flex flex-wrap items-start justify-between gap-3 rounded-2xl border border-slate-200/80 bg-white/90 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_8px_24px_-12px_rgb(15_23_42/0.08)] p-4">
            <div className="space-y-2">
              <Link to={`/candidate/jobs/${t.id}`} className="font-semibold hover:underline">
                {t.title}
              </Link>
              <p className="text-xs text-slate-500">Added {formatDate(t.created_at)}</p>
              <SkillChips skills={t.required_skills} />
            </div>
            <div className="flex flex-wrap gap-2">
              <Link to={`/candidate/jobs/${t.id}`} className={btn.primary}>
                Check my match
              </Link>
              <button
                className={btn.danger}
                disabled={remove.isPending}
                onClick={() =>
                  window.confirm(`Delete "${t.title}"? Analyses against it are deleted too.`) && remove.mutate(t.id)
                }
              >
                Delete
              </button>
            </div>
          </li>
        ))}
      </ul>
    </section>
  )
}
