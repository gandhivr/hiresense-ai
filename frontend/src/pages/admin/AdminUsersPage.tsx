import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import type { Role } from '../../auth/types'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton } from '../../components/ui'
import { AccountBadge, RoleBadge } from '../../features/admin/components'
import { useAdminUsers, useSetAccountStatus, type AccountStatus, type AdminUser } from '../../features/admin/hooks'
import { ApiError } from '../../lib/api'
import { formatDate, formatRelative } from '../../lib/format'
import { btn, card, input } from '../../lib/styles'

export default function AdminUsersPage() {
  const [params, setParams] = useSearchParams()
  const q = params.get('q') ?? ''
  const role = (params.get('role') ?? '') as Role | ''
  const status = (params.get('status') ?? '') as AccountStatus | ''
  const page = Number(params.get('page') ?? 1) || 1
  const [search, setSearch] = useState(q)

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

  // Search as you type, after a short pause.
  useEffect(() => {
    const wanted = search.trim()
    if (wanted === q) return
    const t = setTimeout(
      () =>
        setParams((prev) => {
          const next = new URLSearchParams(prev)
          if (wanted) next.set('q', wanted)
          else next.delete('q')
          next.delete('page')
          return next
        }),
      300,
    )
    return () => clearTimeout(t)
  }, [search, q, setParams])

  const { data, isLoading, error, isFetching } = useAdminUsers({ q, role, status, page })

  return (
    <section className="space-y-6">
      <PageHeader
        eyebrow="Admin"
        title="Accounts"
        subtitle="Find an account, see its activity, or suspend it. A suspended account is signed out at once and can’t sign in until it’s reactivated."
      />

      <div className={`${card} grid gap-3 p-4 sm:grid-cols-[1fr_auto_auto]`}>
        <label className="sr-only" htmlFor="admin-user-search">
          Search accounts
        </label>
        <input
          id="admin-user-search"
          type="search"
          className={input}
          placeholder="Search by name or email"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
        <label className="sr-only" htmlFor="admin-user-role">
          Role
        </label>
        <select id="admin-user-role" className={input} value={role} onChange={(e) => set({ role: e.target.value })}>
          <option value="">All roles</option>
          <option value="candidate">Candidates</option>
          <option value="recruiter">Recruiters</option>
          <option value="admin">Admins</option>
        </select>
        <label className="sr-only" htmlFor="admin-user-status">
          Status
        </label>
        <select id="admin-user-status" className={input} value={status} onChange={(e) => set({ status: e.target.value })}>
          <option value="">Any status</option>
          <option value="active">Active</option>
          <option value="suspended">Suspended</option>
        </select>
      </div>

      <ErrorNote error={error} />
      {isLoading && <Skeleton className="h-64 w-full rounded-2xl" />}
      {data && data.data.length === 0 && <EmptyState title="No accounts match">Try a different search or filter.</EmptyState>}

      {data && data.data.length > 0 && (
        <div className={`${card} overflow-hidden`} aria-busy={isFetching}>
          <div className="hidden grid-cols-[minmax(0,2.2fr)_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)_auto] gap-4 border-b border-slate-100 bg-slate-50/70 px-5 py-3 text-xs font-semibold uppercase tracking-wider text-slate-500 md:grid">
            <span>Account</span>
            <span>Organization</span>
            <span>Joined</span>
            <span>Last active</span>
            <span className="w-44 text-right">Status</span>
          </div>
          <ul className="divide-y divide-slate-100">
            {data.data.map((u) => (
              <UserRow key={u.id} user={u} />
            ))}
          </ul>
        </div>
      )}

      {data && (
        <div className="flex flex-col items-center gap-2">
          <p className="text-xs text-slate-500">
            {data.meta.total} {data.meta.total === 1 ? 'account' : 'accounts'}
          </p>
          <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={(p) => set({ page: String(p) })} />
        </div>
      )}
    </section>
  )
}

function UserRow({ user }: { user: AdminUser }) {
  const setStatus = useSetAccountStatus()
  const [error, setError] = useState<string | null>(null)
  const canChange = !user.is_me && user.role !== 'admin'
  const suspending = user.status === 'active'

  const change = () => {
    const question = suspending
      ? `Suspend ${user.name}? They’ll be signed out now and can’t sign in until you reactivate the account. Their data stays.`
      : `Reactivate ${user.name}? They’ll be able to sign in again.`
    if (!window.confirm(question)) return
    setError(null)
    setStatus.mutate(
      { id: user.id, status: suspending ? 'suspended' : 'active' },
      { onError: (e) => setError(e instanceof ApiError ? (e.messagesFor('status')[0] ?? e.message) : 'That didn’t work.') },
    )
  }

  return (
    <li className="grid gap-3 px-5 py-4 md:grid-cols-[minmax(0,2.2fr)_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)_auto] md:items-center md:gap-4">
      <div className="min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <span className="font-medium text-ink-900">{user.name}</span>
          <RoleBadge role={user.role} />
          {user.is_me && <span className="text-xs text-slate-400">(you)</span>}
          {!user.email_verified && (
            <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[0.7rem] font-medium text-amber-800" title="Password links may not reach this address">
              Email not confirmed
            </span>
          )}
        </div>
        <p className="truncate text-sm text-slate-500">{user.email}</p>
      </div>
      <p className="truncate text-sm text-slate-600">
        <span className="text-slate-400 md:hidden">Organization: </span>
        {user.organization?.name ?? '—'}
      </p>
      <p className="text-sm text-slate-600">
        <span className="text-slate-400 md:hidden">Joined: </span>
        {formatDate(user.created_at)}
      </p>
      <p className="text-sm text-slate-600">
        <span className="text-slate-400 md:hidden">Last active: </span>
        {formatRelative(user.last_seen_at)}
      </p>
      <div className="flex w-full flex-wrap items-center justify-between gap-2 md:w-44 md:justify-end">
        <AccountBadge status={user.status} />
        <div className="flex items-center gap-2">
          <Link to={`/admin/activity?user_id=${user.id}`} className={`${btn.link} text-xs`} aria-label={`Activity for ${user.name}`}>
            Activity
          </Link>
          {canChange && (
            <button
              className={`${suspending ? btn.danger : btn.secondary} px-3 py-1.5 text-xs`}
              disabled={setStatus.isPending}
              onClick={change}
              aria-label={`${suspending ? 'Suspend' : 'Reactivate'} ${user.name}`}
            >
              {suspending ? 'Suspend' : 'Reactivate'}
            </button>
          )}
        </div>
      </div>
      {error && (
        <p role="alert" className="text-sm text-red-600 md:col-span-5">
          {error}
        </p>
      )}
    </li>
  )
}
