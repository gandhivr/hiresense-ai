import { Link, useNavigate, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { WorkingCard } from '../../features/analyses/components'
import {
  isWorking,
  useAnalysis,
  useDeleteAnalysis,
  useStartAnalysis,
  type Analysis,
  type Finding,
} from '../../features/analyses/hooks'
import { AnalysisReport } from '../../features/analyses/Report'
import PreparePanel from '../../features/ai/PreparePanel'
import { ApiError } from '../../lib/api'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** Analysis report (/candidate/analyses/:id): follows a queued analysis, then explains the estimate. */
export default function AnalysisPage() {
  const id = Number(useParams().id)
  const { data: run, isLoading, error } = useAnalysis(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-2/3" />
        <Skeleton className="h-72 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This analysis isn’t available">It may have been deleted, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!run) return null

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow="Match analysis"
        title={run.job.title}
        subtitle={
          <>
            Resume: <span className="font-medium text-slate-800">{run.resume.filename}</span> ·{' '}
            {formatDate(run.completed_at ?? run.created_at)}
          </>
        }
        actions={<Actions run={run} />}
      />
      {isWorking(run) ? (
        <WorkingCard
          title={
            <>
              Comparing your resume with <em className="text-gradient pr-1">this job</em>
            </>
          }
          steps={['Gathering your skills and the quotes behind them', 'Checking each of the job’s requirements', 'Calculating an explained estimate']}
        >
          <p className="mt-4 text-xs text-white/45">This usually takes a few seconds. The page updates by itself.</p>
        </WorkingCard>
      ) : run.status === 'failed' ? (
        <Failed run={run} />
      ) : (
        <>
          <AnalysisReport
            run={run}
            audience="candidate"
            aside={({ gaps, listedOnly }) => <NextSteps run={run} gaps={gaps} listedOnly={listedOnly} />}
          />
          <PreparePanel run={run} />
        </>
      )}
    </article>
  )
}

function Actions({ run }: { run: Analysis }) {
  const navigate = useNavigate()
  const remove = useDeleteAnalysis()
  return (
    <>
      <Link to={`/candidate/jobs/${run.job.id}`} className={btn.secondary}>
        View job
      </Link>
      <Link to="/candidate/analyses" className={btn.secondary}>
        <Icon name="history" className="size-4" /> History
      </Link>
      {!isWorking(run) && (
        <button
          className={btn.danger}
          disabled={remove.isPending}
          onClick={() =>
            window.confirm('Delete this analysis? Its quotes from your resume are removed too.') &&
            remove.mutate(run.id, { onSuccess: () => navigate('/candidate/analyses') })
          }
        >
          <Icon name="trash" className="size-4" /> Delete
        </button>
      )}
    </>
  )
}

function RunAgain({ run, label = 'Run again', className = btn.primary }: { run: Analysis; label?: string; className?: string }) {
  const navigate = useNavigate()
  const start = useStartAnalysis()
  const resumeId = run.resume.id
  const message = start.error instanceof ApiError ? (start.error.messagesFor('resume_id')[0] ?? start.error.message) : null
  if (resumeId === null) return null
  return (
    <span className="inline-flex flex-col gap-1">
      <button
        className={className}
        disabled={start.isPending}
        onClick={() =>
          start.mutate(
            { resume_id: resumeId, job_id: run.job.id },
            { onSuccess: (a) => navigate(`/candidate/analyses/${a.id}`) },
          )
        }
      >
        <Icon name="refresh" className="size-4" /> {start.isPending ? 'Starting…' : label}
      </button>
      {message && (
        <span role="alert" className="text-xs text-red-600">
          {message}
        </span>
      )}
    </span>
  )
}

function Failed({ run }: { run: Analysis }) {
  return (
    <div className={`flex flex-col items-start gap-5 p-6 sm:flex-row sm:p-8 ${card}`}>
      <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-amber-50 text-amber-600 ring-1 ring-amber-200">
        <Icon name="info" />
      </span>
      <div className="space-y-4">
        <div>
          <h2 className="font-display text-2xl text-ink-900">No estimate this time</h2>
          <p className="mt-1 max-w-2xl text-slate-600">{run.error_message ?? 'Something went wrong while analysing.'}</p>
          <p className="mt-1 text-sm text-slate-500">Nothing about your resume was changed.</p>
        </div>
        <RunAgain run={run} label="Try again" />
      </div>
    </div>
  )
}

function NextSteps({ run, gaps, listedOnly }: { run: Analysis; gaps: Finding[]; listedOnly: Finding[] }) {
  return (
    <section className={`p-5 sm:p-6 ${card}`}>
      <h2 className="font-display text-2xl text-ink-900">What you could do next</h2>
      <ul className="mt-4 space-y-4 text-sm text-slate-600">
        {gaps.length > 0 && (
          <li>
            <p className="font-medium text-ink-900">If you do have these, say so in your resume</p>
            <p className="mt-1">
              {gaps.map((g) => g.skill).join(', ')}. Mention each one in a sentence about work or a project, so it counts as
              evidence.
            </p>
          </li>
        )}
        {listedOnly.length > 0 && (
          <li>
            <p className="font-medium text-ink-900">Show what’s only listed</p>
            <p className="mt-1">
              {listedOnly.map((g) => g.skill).join(', ')} {listedOnly.length === 1 ? 'appears' : 'appear'} only in a list. A line
              describing where you used {listedOnly.length === 1 ? 'it' : 'them'} doubles the credit.
            </p>
          </li>
        )}
        {gaps.length === 0 && listedOnly.length === 0 && (
          <li>Every required skill is shown with evidence. Read the quotes once to check they say what you mean.</li>
        )}
        {run.resume.id !== null && (
          <li>
            <p className="font-medium text-ink-900">Something read wrongly?</p>
            <p className="mt-1">
              Correct the skills found in your resume, then run the analysis again.{' '}
              <Link to={`/candidate/resumes/${run.resume.id}`} className={btn.link}>
                Review skills
              </Link>
            </p>
          </li>
        )}
      </ul>
      <div className="mt-5">
        <RunAgain run={run} className={btn.secondary} />
      </div>
    </section>
  )
}
