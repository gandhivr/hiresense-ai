import type { ReactNode } from 'react'
import { btn } from '../lib/styles'

const BADGE: Record<string, string> = {
  draft: 'bg-slate-100 text-slate-700 ring-slate-200',
  published: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  closed: 'bg-amber-50 text-amber-800 ring-amber-200',
  private: 'bg-brand-50 text-brand-700 ring-brand-200',
  pending: 'bg-slate-100 text-slate-700 ring-slate-200',
  parsing: 'bg-brand-50 text-brand-700 ring-brand-200',
  parsed: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  failed: 'bg-red-50 text-red-700 ring-red-200',
  queued: 'bg-slate-100 text-slate-700 ring-slate-200',
  running: 'bg-brand-50 text-brand-700 ring-brand-200',
  completed: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
}

const DOT: Record<string, string> = {
  published: 'bg-emerald-500',
  parsed: 'bg-emerald-500',
  completed: 'bg-emerald-500',
  closed: 'bg-amber-500',
  pending: 'bg-slate-400 animate-pulse',
  queued: 'bg-slate-400 animate-pulse',
  parsing: 'bg-brand-500 animate-pulse',
  running: 'bg-brand-500 animate-pulse',
  failed: 'bg-red-500',
  private: 'bg-brand-500',
}

const BADGE_LABEL: Record<string, string> = {
  pending: 'Waiting to be read',
  parsing: 'Reading…',
  parsed: 'Ready',
  failed: 'Could not read',
  private: 'Personal',
  queued: 'Queued',
  running: 'Analysing…',
  completed: 'Done',
}

export function StatusBadge({ status, label }: { status: string; label?: string }) {
  return (
    <span
      className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium capitalize ring-1 ring-inset ${BADGE[status] ?? BADGE.draft}`}
    >
      <span className={`size-1.5 rounded-full ${DOT[status] ?? 'bg-slate-400'}`} aria-hidden="true" />
      {label ?? BADGE_LABEL[status] ?? status}
    </span>
  )
}

export function SkillChips({
  skills,
  tone = 'brand',
}: {
  skills: { name: string; recognized?: boolean }[]
  tone?: 'brand' | 'slate'
}) {
  if (skills.length === 0) return <span className="text-sm text-slate-400">None listed</span>
  const color = tone === 'brand' ? 'bg-brand-50 text-brand-800 border-brand-200/80' : 'bg-slate-50 text-slate-700 border-slate-200'
  return (
    <ul className="flex flex-wrap gap-1.5">
      {skills.map((s) => (
        <li
          key={s.name}
          className={`rounded-lg border px-2.5 py-1 text-xs font-medium ${color} ${s.recognized === false ? 'border-dashed' : ''}`}
          title={s.recognized === false ? 'Not in the skill list yet; matched by exact text' : undefined}
        >
          {s.name}
        </li>
      ))}
    </ul>
  )
}

export function PageHeader({
  title,
  subtitle,
  actions,
  eyebrow,
}: {
  title: string
  subtitle?: ReactNode
  actions?: ReactNode
  eyebrow?: string
}) {
  return (
    <div className="flex flex-wrap items-end justify-between gap-4">
      <div>
        {eyebrow && <p className="mb-2 text-xs font-semibold uppercase tracking-[0.18em] text-brand-600">{eyebrow}</p>}
        <h1 className="font-display text-4xl leading-tight tracking-tight text-ink-900 sm:text-[2.75rem]">{title}</h1>
        {subtitle && <p className="mt-2 max-w-2xl text-slate-600">{subtitle}</p>}
      </div>
      {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
    </div>
  )
}

export function EmptyState({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="relative overflow-hidden rounded-2xl border border-dashed border-slate-300 bg-white/70 px-6 py-12 text-center">
      <div
        className="pointer-events-none absolute inset-x-0 -top-24 mx-auto size-48 rounded-full bg-brand-200/40 blur-3xl"
        aria-hidden="true"
      />
      <p className="relative font-display text-2xl text-ink-900">{title}</p>
      {children && <div className="relative mt-2 text-sm text-slate-500">{children}</div>}
    </div>
  )
}

export function ErrorNote({ error }: { error: unknown }) {
  if (!error) return null
  const message = error instanceof Error ? error.message : 'Something went wrong.'
  return (
    <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
      {message}
    </p>
  )
}

export function Pagination({ page, lastPage, onChange }: { page: number; lastPage: number; onChange: (p: number) => void }) {
  if (lastPage <= 1) return null
  return (
    <nav className="flex items-center justify-center gap-3 text-sm" aria-label="Pagination">
      <button className={btn.secondary} disabled={page <= 1} onClick={() => onChange(page - 1)}>
        Previous
      </button>
      <span className="text-slate-600">
        Page {page} of {lastPage}
      </span>
      <button className={btn.secondary} disabled={page >= lastPage} onClick={() => onChange(page + 1)}>
        Next
      </button>
    </nav>
  )
}

/** Small "Skeleton" bar for loading states. */
export function Skeleton({ className = 'h-4 w-full' }: { className?: string }) {
  return (
    <span
      className={`block animate-shimmer rounded-md bg-[linear-gradient(90deg,var(--color-slate-100),var(--color-slate-200),var(--color-slate-100))] bg-size-[200%_100%] ${className}`}
      aria-hidden="true"
    />
  )
}
