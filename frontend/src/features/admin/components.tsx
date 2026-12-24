import type { ReactNode } from 'react'
import type { Role } from '../../auth/types'
import { Icon, type IconName } from '../../components/icons'
import { formatDateTime, formatRelative } from '../../lib/format'
import { card } from '../../lib/styles'
import { actorLabel, deviceLabel, detailChips, subjectLabel } from './describe'
import type { AuditEntry } from './hooks'

const ROLE_STYLE: Record<Role, string> = {
  candidate: 'bg-match-200/25 text-teal-800 ring-match-300/60',
  recruiter: 'bg-brand-50 text-brand-700 ring-brand-200',
  admin: 'bg-ink-900 text-white ring-ink-900',
}

export function RoleBadge({ role }: { role: Role | null }) {
  if (!role) return null
  return (
    <span className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold capitalize ring-1 ring-inset ${ROLE_STYLE[role]}`}>
      {role}
    </span>
  )
}

export function AccountBadge({ status }: { status: 'active' | 'suspended' }) {
  return status === 'active' ? (
    <span className="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700">
      <span className="size-1.5 rounded-full bg-emerald-500" aria-hidden="true" /> Active
    </span>
  ) : (
    <span className="inline-flex items-center gap-1.5 rounded-full bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-700 ring-1 ring-inset ring-red-200">
      <span className="size-1.5 rounded-full bg-red-500" aria-hidden="true" /> Suspended
    </span>
  )
}

type Tone = 'ok' | 'problem' | 'off'

const TONE: Record<Tone, { dot: string; ring: string; word: string }> = {
  ok: { dot: 'bg-emerald-500 shadow-[0_0_0_4px_rgb(16_185_129/0.15)]', ring: 'border-slate-200/80', word: 'Working' },
  problem: { dot: 'bg-red-500 shadow-[0_0_0_4px_rgb(239_68_68/0.15)] animate-pulse', ring: 'border-red-200', word: 'Needs attention' },
  off: { dot: 'bg-slate-300', ring: 'border-slate-200/80', word: 'Switched off' },
}

export function HealthCard({
  title,
  icon,
  tone,
  message,
  children,
}: {
  title: string
  icon: IconName
  tone: Tone
  message: string
  children?: ReactNode
}) {
  const t = TONE[tone]
  return (
    <div className={`${card} ${t.ring} flex flex-col p-5`}>
      <div className="flex items-center justify-between gap-3">
        <span className="grid size-10 place-items-center rounded-2xl bg-slate-50 text-slate-600">
          <Icon name={icon} />
        </span>
        <span className="inline-flex items-center gap-2 text-xs font-medium text-slate-600">
          <span className={`size-2 rounded-full ${t.dot}`} aria-hidden="true" />
          {t.word}
        </span>
      </div>
      <h3 className="mt-4 font-semibold text-ink-900">{title}</h3>
      <p className={`mt-1 text-sm ${tone === 'problem' ? 'text-red-700' : 'text-slate-500'}`}>{message}</p>
      {children && <div className="mt-3 text-xs text-slate-500">{children}</div>}
    </div>
  )
}

const AREA_DOT: Record<string, string> = {
  auth: 'bg-slate-400',
  resume: 'bg-match-500',
  analysis: 'bg-brand-500',
  application: 'bg-gap-400',
  job: 'bg-brand-300',
  ai: 'bg-violet-500',
  admin: 'bg-ink-900',
}

export function ActivityRow({ entry, compact = false }: { entry: AuditEntry; compact?: boolean }) {
  const failed = entry.action === 'auth.login_failed'
  const subject = subjectLabel(entry.subject)
  const chips = detailChips(entry.properties)
  const device = deviceLabel(entry.user_agent)

  return (
    <li className="flex gap-3 py-3.5">
      <span
        className={`mt-1.5 size-2.5 shrink-0 rounded-full ${failed ? 'bg-red-500' : (AREA_DOT[entry.area] ?? 'bg-slate-400')}`}
        aria-hidden="true"
      />
      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
          <p className={`font-medium ${failed ? 'text-red-700' : 'text-ink-900'}`}>{entry.action_label}</p>
          <time dateTime={entry.created_at} title={formatDateTime(entry.created_at)} className="text-xs tabular-nums text-slate-500">
            {formatRelative(entry.created_at)}
          </time>
        </div>
        <p className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-slate-600">
          <span>{actorLabel(entry)}</span>
          {entry.actor && <RoleBadge role={entry.actor_role} />}
          {subject && (
            <>
              <Icon name="arrowRight" className="size-3 text-slate-300" />
              <span>{subject}</span>
            </>
          )}
        </p>
        {!compact && (chips.length > 0 || entry.ip_address) && (
          <div className="mt-2 flex flex-wrap items-center gap-1.5">
            {chips.map((c) => (
              <span key={c} className="rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-xs text-slate-600">
                {c}
              </span>
            ))}
            {entry.ip_address && (
              <span className="text-xs text-slate-400">
                {entry.ip_address}
                {device ? ` · ${device}` : ''}
              </span>
            )}
          </div>
        )}
      </div>
    </li>
  )
}
