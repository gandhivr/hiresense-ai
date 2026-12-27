import { useMemo, useState } from 'react'
import { Link } from 'react-router'
import { ApiError } from '../../lib/api'
import { btn, card, input } from '../../lib/styles'
import { QUESTION_TYPE_LABEL, ROUND_TYPE_HINT, ROUND_TYPE_LABEL } from './format'
import { useQuestionBank, useSaveRound, type QuestionType, type Round, type RoundType } from './hooks'

const DEFAULT_TITLE: Record<RoundType, string> = {
  aptitude: 'Aptitude test',
  technical: 'Technical test',
  interview: 'Written interview',
}

const DEFAULT_MINUTES: Record<RoundType, number> = { aptitude: 20, technical: 45, interview: 30 }

/** Sets up one round: its settings and the questions it draws from. */
export default function RoundEditor({ jobId, round, onDone }: { jobId: number; round?: Round; onDone: () => void }) {
  const [type, setType] = useState<RoundType>(round?.type ?? 'aptitude')
  const [title, setTitle] = useState(round?.title ?? DEFAULT_TITLE.aptitude)
  const [instructions, setInstructions] = useState(round?.instructions ?? '')
  const [minutes, setMinutes] = useState(String(round?.duration_minutes ?? DEFAULT_MINUTES.aptitude))
  const [count, setCount] = useState(round?.question_count ? String(round.question_count) : '')
  const [shuffle, setShuffle] = useState(round?.shuffle ?? true)
  const [passMark, setPassMark] = useState(round?.pass_mark ? String(round.pass_mark) : '')
  const [monitored, setMonitored] = useState(round?.monitored ?? true)
  const [camera, setCamera] = useState(round?.camera ?? true)
  const [selected, setSelected] = useState<number[]>(round?.question_ids ?? [])
  const [filterType, setFilterType] = useState<QuestionType | ''>('')
  const [filterTopic, setFilterTopic] = useState('')
  const save = useSaveRound(jobId)
  // The whole bank (up to 200), filtered here so ticks survive changing the filter.
  const bank = useQuestionBank({ per_page: 200 })
  const questions = useMemo(() => bank.data?.data ?? [], [bank.data])
  const shown = questions.filter((q) => (!filterType || q.type === filterType) && (!filterTopic || q.topic === filterTopic))
  const picked = questions.filter((q) => selected.includes(q.id))
  const pickedMarks = picked.reduce((sum, q) => sum + q.marks, 0)
  const draw = count ? Math.min(Number(count), selected.length) : selected.length
  const err = (field: string) => (save.error instanceof ApiError ? save.error.messagesFor(field)[0] : undefined)
  const titleIsDefault = Object.values(DEFAULT_TITLE).includes(title)

  const changeType = (t: RoundType) => {
    setType(t)
    if (titleIsDefault) setTitle(DEFAULT_TITLE[t])
    if (round) return
    setMinutes(String(DEFAULT_MINUTES[t]))
    setShuffle(t !== 'interview') // an interview usually has an order
  }
  const interview = type === 'interview'

  const toggle = (id: number) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]))
  const allShownPicked = shown.length > 0 && shown.every((q) => selected.includes(q.id))
  const toggleShown = () =>
    setSelected((s) => (allShownPicked ? s.filter((id) => !shown.some((q) => q.id === id)) : [...new Set([...s, ...shown.map((q) => q.id)])]))

  const submit = () =>
    save.mutate(
      {
        id: round?.id,
        input: {
          type,
          title: title.trim(),
          instructions: instructions.trim() || null,
          duration_minutes: Number(minutes),
          question_count: count ? Number(count) : null,
          shuffle,
          pass_mark: passMark ? Number(passMark) : null,
          monitored,
          camera: monitored && camera,
          question_ids: selected,
        },
      },
      { onSuccess: onDone },
    )

  const message = (field: string) =>
    err(field) && (
      <p className="mt-1 text-sm text-red-600" role="alert">
        {err(field)}
      </p>
    )

  return (
    <form
      className={`space-y-6 p-5 sm:p-6 ${card} ring-2 ring-brand-200`}
      onSubmit={(e) => {
        e.preventDefault()
        submit()
      }}
      aria-label={round ? `Edit ${round.title}` : 'New round'}
    >
      <h2 className="font-display text-2xl text-ink-900">{round ? `Edit “${round.title}”` : 'New round'}</h2>

      <fieldset>
        <legend className="text-sm font-medium text-slate-700">Kind of round</legend>
        <div className="mt-2 grid gap-2 sm:grid-cols-3">
          {(Object.keys(ROUND_TYPE_LABEL) as RoundType[]).map((t) => (
            <label
              key={t}
              className={`cursor-pointer rounded-xl border p-3 transition ${type === t ? 'border-brand-400 bg-brand-50/60 ring-2 ring-brand-200' : 'border-slate-200 hover:border-slate-300'}`}
            >
              <input type="radio" name="round-type" className="sr-only" checked={type === t} onChange={() => changeType(t)} />
              <span className="block text-sm font-semibold text-ink-900">{ROUND_TYPE_LABEL[t]}</span>
              <span className="mt-0.5 block text-xs text-slate-500">{ROUND_TYPE_HINT[t]}</span>
            </label>
          ))}
        </div>
      </fieldset>

      <div className="grid gap-4 sm:grid-cols-[1fr_9rem]">
        <label className="block text-sm font-medium text-slate-700">
          Title
          <input className={`${input} mt-1`} value={title} maxLength={120} onChange={(e) => setTitle(e.target.value)} />
          {message('title')}
        </label>
        <label className="block text-sm font-medium text-slate-700">
          Time (minutes)
          <input
            className={`${input} mt-1`}
            type="number"
            min={5}
            max={240}
            value={minutes}
            aria-invalid={!!err('duration_minutes')}
            onChange={(e) => setMinutes(e.target.value)}
          />
          {message('duration_minutes')}
        </label>
      </div>

      <label className="block text-sm font-medium text-slate-700">
        Instructions for the candidate <span className="font-normal text-slate-400">(optional)</span>
        <textarea
          className={`${input} mt-1 min-h-20`}
          value={instructions}
          maxLength={3000}
          placeholder="For example: calculators are allowed; answer in your own words."
          onChange={(e) => setInstructions(e.target.value)}
        />
      </label>

      <div className="grid gap-4 sm:grid-cols-3">
        <label className="block text-sm font-medium text-slate-700">
          Questions per candidate
          <input
            className={`${input} mt-1`}
            type="number"
            min={1}
            max={200}
            value={count}
            placeholder={`All (${selected.length})`}
            onChange={(e) => setCount(e.target.value)}
          />
          <span className="mt-1 block text-xs font-normal text-slate-500">Leave blank to give everyone every question.</span>
        </label>
        <label className="block text-sm font-medium text-slate-700">
          Pass mark guide (%) <span className="font-normal text-slate-400">(optional)</span>
          <input
            className={`${input} mt-1`}
            type="number"
            min={1}
            max={100}
            value={passMark}
            onChange={(e) => setPassMark(e.target.value)}
          />
          <span className="mt-1 block text-xs font-normal text-slate-500">Shown next to results. Nothing happens automatically.</span>
        </label>
        <label className="flex items-start gap-2 pt-7 text-sm text-slate-700">
          <input type="checkbox" className="mt-0.5 size-4 accent-brand-600" checked={shuffle} onChange={(e) => setShuffle(e.target.checked)} />
          <span>
            <span className="font-medium">Shuffle</span>
            <span className="block text-xs text-slate-500">Each candidate gets the questions, and the options, in their own order.</span>
          </span>
        </label>
      </div>

      <div className="space-y-4 rounded-xl border border-slate-200 p-4 text-sm text-slate-700">
        <label className="flex items-start gap-3">
          <input type="checkbox" className="mt-0.5 size-4 accent-brand-600" checked={monitored} onChange={(e) => setMonitored(e.target.checked)} />
          <span>
            <span className="font-medium">Monitor the test</span>
            <span className="mt-0.5 block text-xs leading-relaxed text-slate-500">
              Asks for full screen, covers the questions when they open another tab or program, and blocks copying, pasting and printing.
              Records these, the Print Screen key and text that appears all at once. You see them as facts next to the answers.
              Candidates are told before they start.
            </span>
          </span>
        </label>
        <label className={`flex items-start gap-3 ${monitored ? '' : 'opacity-50'}`}>
          <input
            type="checkbox"
            className="mt-0.5 size-4 accent-brand-600"
            checked={monitored && camera}
            disabled={!monitored}
            onChange={(e) => setCamera(e.target.checked)}
          />
          <span>
            <span className="font-medium">The camera must be on</span>
            <span className="mt-0.5 block text-xs leading-relaxed text-slate-500">
              Covers the questions when the camera is off or a phone seems to be in view, and records a second person or nobody in the
              picture. The picture is checked in the candidate’s own browser and never sent or saved, so you get facts, not photos. It can
              miss a phone, or take something else for one.
            </span>
          </span>
        </label>
      </div>

      <fieldset>
        <legend className="text-sm font-medium text-slate-700">
          {interview ? 'Questions to ask everyone (optional)' : 'Questions'}{' '}
          <span className="font-normal text-slate-500">
            · {selected.length} chosen, {pickedMarks} marks
            {count && selected.length > 0 ? `; each candidate gets ${draw}` : ''}
          </span>
        </legend>
        {interview && (
          <p className="mt-1 text-xs leading-relaxed text-slate-500">
            You prepare the questions about each applicant on their own page, before you invite them. Questions you tick here come first.
          </p>
        )}
        {/* Fixed-width wrappers: the shared input style is full width. */}
        <div className="mb-3 mt-2 flex flex-wrap gap-2">
          <div className="w-44">
            <select className={`${input} py-1.5`} value={filterType} onChange={(e) => setFilterType(e.target.value as QuestionType | '')} aria-label="Show type">
              <option value="">All types</option>
              {(Object.keys(QUESTION_TYPE_LABEL) as QuestionType[]).map((t) => (
                <option key={t} value={t}>
                  {QUESTION_TYPE_LABEL[t]}
                </option>
              ))}
            </select>
          </div>
          <div className="w-44">
            <select className={`${input} py-1.5`} value={filterTopic} onChange={(e) => setFilterTopic(e.target.value)} aria-label="Show topic">
              <option value="">All topics</option>
              {(bank.data?.meta.topics ?? []).map((t) => (
                <option key={t} value={t}>
                  {t}
                </option>
              ))}
            </select>
          </div>
        </div>
        {bank.data && questions.length === 0 ? (
          <p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">
            Your question bank is empty.{' '}
            {interview ? (
              'You can save this round without questions and prepare them for each applicant.'
            ) : (
              <>
                <Link to="/recruiter/questions" className={btn.link}>
                  Add questions first
                </Link>
                , then come back.
              </>
            )}
          </p>
        ) : (
          <div className="max-h-80 overflow-y-auto rounded-xl border border-slate-200">
            {shown.length > 0 && (
              <label className="sticky top-0 z-10 flex items-center gap-3 border-b border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-600">
                <input type="checkbox" className="size-4 accent-brand-600" checked={allShownPicked} onChange={toggleShown} />
                {allShownPicked ? 'Untick all shown' : 'Tick all shown'} ({shown.length})
              </label>
            )}
            <ul className="divide-y divide-slate-100">
              {shown.map((q) => (
                <li key={q.id}>
                  <label className="flex cursor-pointer items-start gap-3 px-3 py-2.5 hover:bg-slate-50">
                    <input type="checkbox" className="mt-1 size-4 accent-brand-600" checked={selected.includes(q.id)} onChange={() => toggle(q.id)} />
                    <span className="min-w-0 flex-1">
                      <span className="line-clamp-2 text-sm text-ink-900">{q.body}</span>
                      <span className="mt-0.5 block text-xs text-slate-500">
                        {QUESTION_TYPE_LABEL[q.type]}
                        {q.topic ? ` · ${q.topic}` : ''} · {q.marks} {q.marks === 1 ? 'mark' : 'marks'}
                      </span>
                    </span>
                  </label>
                </li>
              ))}
            </ul>
          </div>
        )}
        {message('question_ids')}
      </fieldset>

      {save.error && !(save.error instanceof ApiError && Object.keys(save.error.fieldErrors).length) && (
        <p className="text-sm text-red-600" role="alert">
          {save.error.message}
        </p>
      )}
      {save.error instanceof ApiError && save.error.messagesFor('type')[0] && (
        <p className="text-sm text-red-600" role="alert">
          {save.error.messagesFor('type')[0]}
        </p>
      )}
      <div className="flex flex-wrap items-center justify-end gap-2">
        {round && (round.attempts_count ?? 0) > 0 && (
          <p className="mr-auto text-xs text-slate-500">Changes apply to invitations you send from now on. Earlier ones keep what they were sent.</p>
        )}
        <button type="button" className={btn.secondary} onClick={onDone}>
          Cancel
        </button>
        <button type="submit" className={btn.primary} disabled={save.isPending}>
          {save.isPending ? 'Saving…' : round ? 'Save round' : 'Add round'}
        </button>
      </div>
    </form>
  )
}
