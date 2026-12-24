import { Link } from 'react-router'
import { Icon, type IconName } from '../../components/icons'
import { ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import { ActivityRow, HealthCard } from '../../features/admin/components'
import { useAdminOverview, useAuditLog, type AdminOverview } from '../../features/admin/hooks'
import { formatDuration, formatRelative } from '../../lib/format'
import { btn, card } from '../../lib/styles'
import { useCountUp } from '../../lib/useCountUp'

export default function AdminOverviewPage() {
  const { data, error, isLoading, dataUpdatedAt } = useAdminOverview()
  const recent = useAuditLog({ page: 1 })

  return (
    <section className="space-y-10">
      <PageHeader
        eyebrow="Admin"
        title="System overview"
        subtitle="Whether everything is running, and how much it’s used. Admins see accounts and activity, never resumes, analyses or notes."
        actions={
          <>
            <Link to="/admin/users" className={btn.secondary}>
              <Icon name="users" className="size-4" /> Accounts
            </Link>
            <Link to="/admin/activity" className={btn.secondary}>
              <Icon name="history" className="size-4" /> Activity log
            </Link>
          </>
        }
      />

      <ErrorNote error={error} />

      <div>
        <div className="mb-4 flex items-baseline justify-between gap-4">
          <h2 className="font-display text-2xl text-ink-900">Health</h2>
          {dataUpdatedAt > 0 && <p className="text-xs text-slate-400">Checked {formatRelative(new Date(dataUpdatedAt).toISOString())} · every 30 s</p>}
        </div>
        {isLoading || !data ? (
          <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
            {[0, 1, 2, 3].map((i) => (
              <Skeleton key={i} className="h-40 w-full rounded-2xl" />
            ))}
          </div>
        ) : (
          <HealthGrid health={data.health} />
        )}
      </div>

      {data && <Figures counts={data.counts} />}

      {data && data.health.queue.recent_failures.length > 0 && <Failures items={data.health.queue.recent_failures} total={data.health.queue.failed} />}

      <div className={`${card} p-6`}>
        <div className="flex items-baseline justify-between gap-4">
          <h2 className="font-display text-2xl text-ink-900">Recent activity</h2>
          <Link to="/admin/activity" className={`${btn.link} inline-flex items-center gap-1`}>
            See all <Icon name="arrowRight" className="size-3.5" />
          </Link>
        </div>
        {recent.isLoading && <Skeleton className="mt-4 h-24 w-full" />}
        <ul className="mt-2 divide-y divide-slate-100">
          {recent.data?.data.slice(0, 6).map((e) => <ActivityRow key={e.id} entry={e} compact />)}
        </ul>
        {recent.data?.data.length === 0 && <p className="mt-3 text-sm text-slate-500">Nothing has happened yet.</p>}
      </div>
    </section>
  )
}

function HealthGrid({ health }: { health: AdminOverview['health'] }) {
  const q = health.queue
  const ai = health.ai_writing
  return (
    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
      <HealthCard title="Database" icon="layers" tone={health.database.ok ? 'ok' : 'problem'} message={health.database.message} />
      <HealthCard title="Background jobs" icon="refresh" tone={q.ok ? 'ok' : 'problem'} message={q.message}>
        {q.oldest_pending_seconds !== null && <p>Oldest waiting: {formatDuration(q.oldest_pending_seconds)}</p>}
        <p>
          {q.failed} failed {q.failed === 1 ? 'job' : 'jobs'} on record · driver: {q.driver}
        </p>
      </HealthCard>
      <HealthCard title="AI service" icon="sparkles" tone={health.ai_service.ok ? 'ok' : 'problem'} message={health.ai_service.message}>
        <p>Reads resumes and calculates estimates. Without it, uploads wait and analyses fail with a clear message.</p>
      </HealthCard>
      <HealthCard
        title="AI writing"
        icon="text"
        tone={!ai.enabled ? 'off' : ai.ready ? 'ok' : 'problem'}
        message={!ai.enabled ? 'Switched off. Everything else works without it.' : ai.message || (ai.ready ? 'Ready' : 'Not ready')}
      >
        {ai.enabled && (
          <p>
            {ai.provider}
            {ai.model ? ` · ${ai.model}` : ''}
            {ai.runs_locally ? ' · runs on this computer' : ''}
          </p>
        )}
      </HealthCard>
    </div>
  )
}

function Figure({ label, value, icon, hint }: { label: string; value: number; icon: IconName; hint?: string }) {
  const shown = useCountUp(value)
  return (
    <div className={`${card} p-5`}>
      <span className="grid size-9 place-items-center rounded-xl bg-brand-50 text-brand-600">
        <Icon name={icon} className="size-4.5" />
      </span>
      <p className="mt-4 text-sm text-slate-500">{label}</p>
      <p className="mt-1 font-display text-4xl leading-none tabular-nums text-ink-900">{shown ?? value}</p>
      {hint && <p className="mt-2 text-xs text-slate-400">{hint}</p>}
    </div>
  )
}

function Figures({ counts }: { counts: AdminOverview['counts'] }) {
  const u = counts.users
  const a = counts.analyses_this_week
  return (
    <div>
      <h2 className="mb-4 font-display text-2xl text-ink-900">Usage</h2>
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Figure label="Candidates" value={u.candidate} icon="userCheck" hint={`${u.new_this_week} new accounts this week`} />
        <Figure label="Recruiters" value={u.recruiter} icon="users" hint={u.suspended ? `${u.suspended} suspended` : 'None suspended'} />
        <Figure label="Published jobs" value={counts.jobs_published} icon="briefcase" hint={`${counts.applications} applications in all`} />
        <Figure
          label="Analyses this week"
          value={a.completed + a.failed}
          icon="target"
          hint={a.failed ? `${a.failed} couldn’t be calculated` : 'None failed'}
        />
      </div>
    </div>
  )
}

function Failures({ items, total }: { items: AdminOverview['health']['queue']['recent_failures']; total: number }) {
  return (
    <div className={`${card} border-red-200/70 p-6`}>
      <h2 className="font-display text-2xl text-ink-900">Background jobs that failed</h2>
      <p className="mt-1 text-sm text-slate-500">
        The newest {items.length} of {total}. Retry them with <code className="rounded bg-slate-100 px-1.5 py-0.5 text-xs">php artisan queue:retry all</code>{' '}
        once the cause is fixed.
      </p>
      <ul className="mt-4 divide-y divide-slate-100">
        {items.map((f) => (
          <li key={f.id} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
            <div className="min-w-0">
              <p className="font-medium text-ink-900">{f.job}</p>
              <p className="break-words text-sm text-red-700">{f.error}</p>
            </div>
            <span className="text-xs text-slate-500">{formatRelative(f.failed_at)}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}
