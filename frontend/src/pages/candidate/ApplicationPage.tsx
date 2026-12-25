import { Link, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { InterviewPrep } from '../../features/ai/PreparePanel'
import { AnalysisReport } from '../../features/analyses/Report'
import { EstimateState, StageTrack, Timeline } from '../../features/applications/components'
import { stageLabel, useMyApplication, useWithdraw, type MyApplication, type Stage } from '../../features/applications/hooks'
import { AttemptStatusChip } from '../../features/assessments/components'
import { ApiError } from '../../lib/api'
import { formatBytes, formatDate, formatDateTime } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** What each stage means for the candidate, in plain words. */
const MEANING: Record<Stage, string> = {
  applied: 'Your application is with the hiring team.',
  reviewing: 'The hiring team is reviewing your application.',
  interview: 'The hiring team has moved you to the interview stage. Expect them to get in touch.',
  offer: 'The hiring team has moved you to the offer stage. Expect them to get in touch.',
  rejected: 'The hiring team has decided not to move forward with this application.',
  withdrawn: 'You withdrew this application. The hiring team can still see that you applied.',
}

/** One application (/candidate/applications/:id): where it stands, and exactly what the hiring team sees. */
export default function ApplicationPage() {
  const id = Number(useParams().id)
  const { data: app, isLoading, error } = useMyApplication(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-2/3" />
        <Skeleton className="h-56 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This application isn’t available">The link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!app) return null

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow="Application"
        title={app.job?.title ?? 'Application'}
        subtitle={[app.job?.organization, `Applied ${formatDate(app.applied_at)}`].filter(Boolean).join(' · ')}
        actions={
          <>
            <Link to="/candidate/applications" className={btn.secondary}>
              All applications
            </Link>
            {app.job && app.job.status === 'published' && (
              <Link to={`/candidate/jobs/${app.job.id}`} className={btn.secondary}>
                View job
              </Link>
            )}
            {app.can_withdraw && <WithdrawButton app={app} />}
          </>
        }
      />

      <section
        className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 px-6 py-8 text-white shadow-[0_30px_80px_-40px_rgb(57_37_139/0.7)] sm:px-10"
        aria-label="Where it stands"
      >
        <div
          className="absolute inset-0 -z-10 bg-[radial-gradient(50%_80%_at_90%_20%,rgb(118_89_255/0.4),transparent_70%),radial-gradient(35%_60%_at_0%_100%,rgb(45_212_191/0.18),transparent_70%)]"
          aria-hidden="true"
        />
        <div className="relative z-10 grid gap-8 md:grid-cols-[1fr_1.2fr] md:items-center">
          <div>
            <p className="text-xs font-semibold uppercase tracking-[0.2em] text-match-300">Where it stands</p>
            <p className="mt-2 font-display text-4xl leading-tight">{stageLabel(app.stage, 'candidate')}</p>
            <p className="mt-2 text-white/65">{MEANING[app.stage]}</p>
            <p className="mt-3 text-xs text-white/40">Last change {formatDate(app.stage_changed_at)}</p>
          </div>
          <StageTrack stage={app.stage} timeline={app.timeline} viewer="candidate" dark />
        </div>
      </section>

      {(app.assessments ?? []).length > 0 && <AssessmentsCard assessments={app.assessments ?? []} />}

      {app.stage === 'interview' && app.analysis?.status === 'completed' && <InterviewPrep run={app.analysis} />}

      <div className="grid gap-6 md:grid-cols-[1fr_1.4fr]">
        <section className={`p-5 sm:p-6 ${card}`}>
          <h2 className="mb-4 text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Timeline</h2>
          <Timeline entries={app.timeline ?? []} viewer="candidate" />
        </section>
        <section className={`p-5 sm:p-6 ${card}`}>
          <h2 className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">What you sent</h2>
          <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
            <p className="flex min-w-0 items-center gap-2 text-sm">
              <Icon name="file" className="size-4 shrink-0 text-brand-500" />
              <span className="truncate font-medium text-ink-900">{app.resume.filename}</span>
              <span className="shrink-0 text-slate-400">{formatBytes(app.resume.file_size)}</span>
            </p>
            <a href={app.resume.file_url} target="_blank" rel="noopener" referrerPolicy="same-origin" className={btn.secondary}>
              View PDF
            </a>
          </div>
          <p className="mt-4 text-sm leading-relaxed text-slate-500">
            A copy made when you applied. Replacing or deleting your resumes doesn’t change it. The hiring team sees this copy,
            your name and email, and the estimate below.
          </p>
        </section>
      </div>

      <section className="space-y-5">
        <div>
          <h2 className="font-display text-3xl text-ink-900">What the hiring team sees</h2>
          <p className="mt-1 max-w-2xl text-slate-600">
            The same estimate and evidence, calculated from the resume you sent. They read it alongside your resume and make the
            decisions themselves.
          </p>
        </div>
        <EstimateState applicationId={app.id} analysis={app.analysis}>
          {(run) => <AnalysisReport run={run} audience="candidate" />}
        </EstimateState>
      </section>
    </article>
  )
}

/** Assessments the hiring team has invited the candidate to for this application. */
function AssessmentsCard({ assessments }: { assessments: NonNullable<MyApplication['assessments']> }) {
  return (
    <section className={`p-5 sm:p-6 ${card}`} aria-labelledby="app-assessments">
      <h2 id="app-assessments" className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
        Assessments from the hiring team
      </h2>
      <ul className="mt-4 divide-y divide-slate-100">
        {assessments.map((a) => (
          <li key={a.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-2">
                <p className="font-semibold text-ink-900">{a.title}</p>
                <AttemptStatusChip status={a.status} viewer="candidate" />
              </div>
              <p className="mt-0.5 text-sm text-slate-500">
                {a.type_label} · {a.minutes} minutes
                {a.status === 'invited' && ` · start by ${formatDateTime(a.available_until)}`}
                {a.status === 'submitted' && ` · submitted ${formatDate(a.submitted_at)}`}
              </p>
            </div>
            {a.status === 'in_progress' ? (
              <Link to={`/candidate/assessments/${a.id}/take`} className={btn.primary}>
                Continue
              </Link>
            ) : (
              <Link to={`/candidate/assessments/${a.id}`} className={a.status === 'invited' ? btn.primary : btn.secondary}>
                {a.status === 'invited' ? 'Read and start' : 'Details'}
              </Link>
            )}
          </li>
        ))}
      </ul>
    </section>
  )
}

function WithdrawButton({ app }: { app: MyApplication }) {
  const withdraw = useWithdraw()
  return (
    <button
      className={btn.danger}
      disabled={withdraw.isPending}
      onClick={() =>
        window.confirm(
          `Withdraw your application for "${app.job?.title}"? The hiring team will see that you withdrew. You can’t apply to this job again.`,
        ) && withdraw.mutate(app.id)
      }
    >
      {withdraw.isPending ? 'Withdrawing…' : 'Withdraw'}
    </button>
  )
}
