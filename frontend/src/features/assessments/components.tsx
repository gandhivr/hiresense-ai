import { Icon } from '../../components/icons'
import type { AnswerSource } from '../ai/hooks'
import { ABOUT_LABEL, CANDIDATE_STATUS, formatMarks, isChoice, STATUS_TONE, TEAM_STATUS } from './format'
import type { AttemptStatus, Question, QuestionAbout } from './hooks'

export function AttemptStatusChip({ status, viewer }: { status: AttemptStatus; viewer: 'candidate' | 'team' }) {
  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${STATUS_TONE[status]}`}>
      <span
        className={`size-1.5 rounded-full ${status === 'in_progress' ? 'animate-pulse bg-amber-500' : status === 'submitted' ? 'bg-emerald-500' : status === 'invited' ? 'bg-brand-500' : 'bg-slate-400'}`}
        aria-hidden="true"
      />
      {(viewer === 'candidate' ? CANDIDATE_STATUS : TEAM_STATUS)[status]}
    </span>
  )
}

/** What a question for one applicant starts from, and whether AI drafted it. For the hiring team only. */
export function QuestionBasis({ about, aiDrafted }: { about?: QuestionAbout | null; aiDrafted?: boolean }) {
  if (!about && !aiDrafted) return null
  return (
    <p className="mt-1.5 text-xs leading-relaxed text-slate-500">
      {about && (
        <>
          <span className="font-semibold text-slate-600">{ABOUT_LABEL[about.kind]}:</span>{' '}
          {about.kind === 'resume' ? `“${about.text}”` : about.text}
        </>
      )}
      {about && aiDrafted && ' · '}
      {aiDrafted && 'Drafted with AI, checked by your team'}
    </p>
  )
}

/** The documentation that says the same as an answer. A link to read, never "correct". */
export function SourceNote({ source: s }: { source?: AnswerSource | null }) {
  if (s?.result !== 'supported' || !s.url) return null
  return (
    <div className="rounded-xl bg-brand-50/60 px-3 py-2 text-xs leading-relaxed text-slate-700 ring-1 ring-brand-100">
      <span className="font-semibold">{s.source ?? 'Documentation'}:</span> {s.quote && `“${s.quote}” `}
      <a href={s.url} target="_blank" rel="noreferrer" className="font-medium text-brand-700 underline underline-offset-2">
        {s.title ?? 'Open the page'}
        <span className="sr-only"> (opens in a new tab)</span>
      </a>
      <span className="text-slate-500"> Read it to be sure.</span>
    </div>
  )
}

type KeyFields = Pick<Question, 'type' | 'options' | 'correct_options' | 'key_points' | 'code_language'>

/** The options with the correct ones marked (and the candidate's choice, if given), or the marking guide. */
export function AnswerKey({ question: q, chosen }: { question: KeyFields; chosen?: string[] }) {
  if (isChoice(q.type)) {
    return (
      <ul className="mt-4 grid gap-1.5 sm:grid-cols-2">
        {(q.options ?? []).map((o) => {
          const right = q.correct_options?.includes(o.id) ?? false
          const picked = chosen?.includes(o.id) ?? false
          const tone = right
            ? 'bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200'
            : picked
              ? 'bg-amber-50 text-amber-900 ring-1 ring-amber-200'
              : 'bg-slate-50 text-slate-600'
          return (
            <li key={o.id} className={`flex items-start gap-2 rounded-xl px-3 py-2 text-sm ${tone}`}>
              <span className="font-semibold uppercase text-slate-400">{o.id}</span>
              <span className="flex-1">{o.text}</span>
              {picked && (
                <span className="shrink-0 rounded-full bg-white/80 px-2 text-[11px] font-semibold text-slate-700 ring-1 ring-slate-200">
                  Chosen
                </span>
              )}
              {right && <Icon name="check" className="size-4 shrink-0 text-emerald-600" />}
            </li>
          )
        })}
      </ul>
    )
  }
  const points = q.key_points ?? []
  return (
    <div className="mt-4 rounded-xl bg-slate-50 p-3 text-sm">
      <p className="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">
        Marking guide{q.code_language ? ` · ${q.code_language}` : ''}
      </p>
      {points.length > 0 ? (
        <ul className="mt-2 space-y-1">
          {points.map((p, i) => (
            <li key={i} className="flex justify-between gap-3 text-slate-700">
              <span>{p.text}</span>
              <span className="shrink-0 text-slate-500">{formatMarks(p.marks)}</span>
            </li>
          ))}
        </ul>
      ) : (
        <p className="mt-1 text-slate-500">No key points: your team marks this answer on its own judgement.</p>
      )}
    </div>
  )
}
