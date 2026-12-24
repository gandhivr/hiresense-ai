import { useSearchParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton } from '../../components/ui'
import { ActivityRow } from '../../features/admin/components'
import { AREA_LABEL } from '../../features/admin/describe'
import { useAuditLog } from '../../features/admin/hooks'
import { card, input } from '../../lib/styles'

const FILTERS = ['area', 'action', 'user_id', 'from', 'to'] as const

export default function AdminActivityPage() {
  const [params, setParams] = useSearchParams()
  const filters = Object.fromEntries(FILTERS.map((k) => [k, params.get(k) ?? ''])) as Record<(typeof FILTERS)[number], string>
  const page = Number(params.get('page') ?? 1) || 1
  const { data, isLoading, error, isFetching } = useAuditLog({ ...filters, page })

  const set = (changes: Record<string, string>) =>
    setParams((prev) => {
      const next = new URLSearchParams(prev)
      for (const [k, v] of Object.entries(changes)) {
        if (v) next.set(k, v)
        else next.delete(k)
      }
      if (!('page' in changes)) next.delete('page')
      return next
    })

  const actions = (data?.meta.actions ?? []).filter((a) => !filters.area || a.area === filters.area)
  const areas = data?.meta.areas ?? Object.keys(AREA_LABEL)
  const filtered = FILTERS.some((k) => filters[k])

  return (
    <section className="space-y-6">
      <PageHeader
        eyebrow="Admin"
        title="Activity log"
        subtitle={
          <>
            Who did what, newest first. Entries hold ids, stages and counts, never resume text, notes, file names or the emails people
            type. They’re deleted after {data?.meta.retention_days ?? 90} days.
          </>
        }
      />

      <div className={`${card} grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4`}>
        <label className="text-xs font-medium text-slate-500">
          Area
          <select className={`${input} mt-1`} value={filters.area} onChange={(e) => set({ area: e.target.value, action: '' })}>
            <option value="">Everything</option>
            {areas.map((a) => (
              <option key={a} value={a}>
                {AREA_LABEL[a] ?? a}
              </option>
            ))}
          </select>
        </label>
        <label className="text-xs font-medium text-slate-500">
          Action
          <select className={`${input} mt-1`} value={filters.action} onChange={(e) => set({ action: e.target.value })}>
            <option value="">Any action</option>
            {actions.map((a) => (
              <option key={a.value} value={a.value}>
                {a.label}
              </option>
            ))}
          </select>
        </label>
        <label className="text-xs font-medium text-slate-500">
          From
          <input type="date" className={`${input} mt-1`} value={filters.from} max={filters.to || undefined} onChange={(e) => set({ from: e.target.value })} />
        </label>
        <label className="text-xs font-medium text-slate-500">
          To
          <input type="date" className={`${input} mt-1`} value={filters.to} min={filters.from || undefined} onChange={(e) => set({ to: e.target.value })} />
        </label>
      </div>

      {filtered && (
        <div className="flex flex-wrap items-center gap-2 text-sm">
          {filters.user_id && (
            <span className="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1 text-brand-700 ring-1 ring-inset ring-brand-200">
              Only account #{filters.user_id}
              <button className="rounded-full p-0.5 hover:bg-brand-100" onClick={() => set({ user_id: '' })} aria-label="Show every account">
                <Icon name="x" className="size-3.5" />
              </button>
            </span>
          )}
          <button className="text-slate-500 underline-offset-4 hover:text-ink-900 hover:underline" onClick={() => setParams({})}>
            Clear all filters
          </button>
        </div>
      )}

      <ErrorNote error={error} />
      {isLoading && <Skeleton className="h-72 w-full rounded-2xl" />}
      {data && data.data.length === 0 && <EmptyState title="Nothing logged here">Try a wider date range or another area.</EmptyState>}

      {data && data.data.length > 0 && (
        <div className={`${card} px-5`} aria-busy={isFetching}>
          <ul className="divide-y divide-slate-100">
            {data.data.map((e) => (
              <ActivityRow key={e.id} entry={e} />
            ))}
          </ul>
        </div>
      )}

      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={(p) => set({ page: String(p) })} />}
    </section>
  )
}
