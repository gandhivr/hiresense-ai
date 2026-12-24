import { useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { EmptyState, ErrorNote, PageHeader, Pagination, SkillChips } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { btn } from '../../lib/styles'
import { usePublishedJobs } from '../../features/jobs/hooks'
import { LOCATION_LABELS } from '../../features/jobs/types'

export default function JobsBrowsePage() {
  const [input, setInput] = useState('')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const { data, isLoading, isFetching, error } = usePublishedJobs(q, page)

  const search = (e: FormEvent) => {
    e.preventDefault()
    setQ(input.trim())
    setPage(1)
  }

  return (
    <section className="space-y-6">
      <PageHeader
        title="Open jobs"
        subtitle={
          <>
            Found a job somewhere else?{' '}
            <Link to="/candidate/targets" className={btn.link}>
              Add it as a personal target
            </Link>
          </>
        }
      />

      <form onSubmit={search} className="flex gap-2" role="search">
        <label htmlFor="job-search" className="sr-only">
          Search jobs
        </label>
        <input
          id="job-search"
          value={input}
          onChange={(e) => setInput(e.target.value)}
          placeholder="Search by title or location"
          className="min-w-0 flex-1 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm transition placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-4 focus:ring-brand-500/15 aria-invalid:border-red-400"
        />
        <button className={btn.primary} type="submit">
          Search
        </button>
      </form>

      <ErrorNote error={error} />
      {isLoading && <p className="text-slate-500">Loading jobs…</p>}
      {data && data.data.length === 0 && (
        <EmptyState title={q ? `No open jobs match "${q}"` : 'No open jobs yet'}>Check back later.</EmptyState>
      )}

      <ul className={`space-y-3 ${isFetching ? 'opacity-60' : ''}`}>
        {data?.data.map((job) => (
          <li key={job.id} className="rounded-2xl border border-slate-200/80 bg-white/90 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_8px_24px_-12px_rgb(15_23_42/0.08)] p-4 transition duration-300 hover:-translate-y-0.5 hover:border-brand-300 hover:shadow-[0_20px_40px_-24px_rgb(100_64_246/0.45)]">
            <Link to={`/candidate/jobs/${job.id}`} className="block space-y-2">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="font-semibold">{job.title}</h2>
                <span className="text-xs text-slate-500">{formatDate(job.published_at)}</span>
              </div>
              <p className="text-sm text-slate-600">
                {[job.organization?.name, job.location_type && LOCATION_LABELS[job.location_type], job.location]
                  .filter(Boolean)
                  .join(' · ')}
              </p>
              <SkillChips skills={job.required_skills} />
            </Link>
          </li>
        ))}
      </ul>
      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={setPage} />}
    </section>
  )
}
