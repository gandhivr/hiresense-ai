import type { ReactNode } from 'react'
import { Icon } from '../../components/icons'
import { formatDate } from '../../lib/format'
import type { AiGeneration, ModelStatus } from './hooks'

/** Every piece of AI-written text carries this label: which model wrote it, and where it ran. */
export function AiLabel({ generation, dark = false }: { generation: AiGeneration; dark?: boolean }) {
  const m = generation.model
  return (
    <span
      className={`inline-flex flex-wrap items-center gap-x-1.5 gap-y-0.5 rounded-full px-2.5 py-1 text-[11px] font-medium ring-1 ring-inset ${
        dark ? 'bg-white/5 text-white/60 ring-white/15' : 'bg-brand-50/80 text-brand-700 ring-brand-200/80'
      }`}
    >
      <Icon name="sparkles" className="size-3" />
      <span>AI-written</span>
      {m?.name && <span className={dark ? 'text-white/40' : 'text-brand-500'}>· {m.name}</span>}
      {m?.runs_locally && <span className={dark ? 'text-white/40' : 'text-brand-500'}>· ran on this computer</span>}
      {generation.completed_at && <span className={dark ? 'text-white/40' : 'text-brand-500'}>· {formatDate(generation.completed_at)}</span>}
    </span>
  )
}

/** Light "being written" strip with the sweeping progress light. */
export function AiWriting({ title, note }: { title: string; note?: ReactNode }) {
  return (
    <div className="rounded-2xl border border-brand-200/70 bg-brand-50/50 p-4" role="status" aria-live="polite">
      <p className="flex items-center gap-2 text-sm font-medium text-brand-800">
        <span className="size-2 animate-pulse rounded-full bg-brand-500" aria-hidden="true" />
        {title}
      </p>
      <div className="mt-3 h-1 overflow-hidden rounded-full bg-brand-100" aria-hidden="true">
        <div className="sweep h-full w-1/3 rounded-full bg-linear-to-r from-transparent via-brand-400 to-transparent" />
      </div>
      <p className="mt-2 text-xs text-brand-700/70">
        {note ??
          'A model running on this computer can take a minute or two. It carries on in the background: you can leave this page and come back.'}
      </p>
    </div>
  )
}

export function AiFailedNote({ message, action }: { message: string | null; action?: ReactNode }) {
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50/70 p-4">
      <p className="flex items-start gap-2 text-sm text-amber-900">
        <Icon name="info" className="mt-0.5 size-4 shrink-0" />
        {message ?? 'Nothing was written this time.'}
      </p>
      {action}
    </div>
  )
}

/** Shown when AI writing is switched on but its model isn't answering. Switched off: nothing is shown. */
export function AiNotReady({ status }: { status: ModelStatus }) {
  return (
    <p className="flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
      <Icon name="info" className="mt-0.5 size-3.5 shrink-0" />
      <span>
        {status.message || 'The AI model isn’t ready right now.'} Everything else in HireSense works without it.
      </span>
    </p>
  )
}
