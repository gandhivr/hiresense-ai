import { useId, useState } from 'react'
import { Icon } from '../../components/icons'
import { ApiError } from '../../lib/api'
import { btn, card, input } from '../../lib/styles'
import { isChoice, keyPointTotal, QUESTION_TYPE_LABEL } from './format'
import type { KeyPoint, PreparedQuestion, Question, QuestionInput, QuestionType } from './hooks'

const MAX_OPTIONS = 8
const MAX_POINTS = 10

interface Draft {
  type: QuestionType
  topic: string
  body: string
  marks: string
  options: string[]
  correct: number[]
  keyPoints: { text: string; marks: string }[]
  codeLanguage: string
}

/** A saved question in the shape the form (and the API) takes: options as text, the correct ones as positions. */
function savedInput(q: Question | PreparedQuestion): QuestionInput {
  const options = 'options' in q ? (q.options ?? []) : []
  const correct = 'correct_options' in q ? (q.correct_options ?? []) : []
  return {
    type: q.type,
    topic: q.topic,
    body: q.body,
    marks: q.marks,
    options: options.map((o) => o.text),
    correct: correct.map((id) => options.findIndex((o) => o.id === id)).filter((i) => i >= 0),
    key_points: q.key_points ?? [],
    code_language: q.code_language,
  }
}

function draftFrom(q: QuestionInput | undefined, type: QuestionType): Draft {
  if (!q) return { type, topic: '', body: '', marks: '1', options: ['', ''], correct: [], keyPoints: [], codeLanguage: '' }
  return {
    type: q.type,
    topic: q.topic ?? '',
    body: q.body,
    marks: String(q.marks),
    options: q.options?.length ? q.options : ['', ''],
    correct: q.correct ?? [],
    keyPoints: (q.key_points ?? []).map((p) => ({ text: p.text, marks: String(p.marks) })),
    codeLanguage: q.code_language ?? '',
  }
}

function toInput(d: Draft): QuestionInput {
  const base = { type: d.type, topic: d.topic.trim() || null, body: d.body.trim(), marks: Number(d.marks) }
  if (isChoice(d.type)) return { ...base, options: d.options.map((o) => o.trim()), correct: d.correct }
  return {
    ...base,
    key_points: d.keyPoints.map((p): KeyPoint => ({ text: p.text.trim(), marks: Number(p.marks) })),
    code_language: d.type === 'code' ? d.codeLanguage.trim() || null : null,
  }
}

/** What the editor needs from a save request; useSaveQuestion and useSavePrepared both fit. */
export interface SaveRequest {
  mutate: (variables: { id?: number; input: QuestionInput }, options: { onSuccess: () => void }) => void
  error: Error | null
  isPending: boolean
}

/**
 * Writes or edits one question, for the bank or for one applicant's interview (`save` says where it
 * goes). Choice questions mark themselves; the rest are marked by people against key points.
 */
export default function QuestionEditor({
  question,
  draft,
  save,
  types = Object.keys(QUESTION_TYPE_LABEL) as QuestionType[],
  topics,
  addLabel = 'Add to the bank',
  onDone,
}: {
  question?: Question | PreparedQuestion
  /** Fills in a new question from an AI draft. */
  draft?: QuestionInput
  save: SaveRequest
  types?: QuestionType[]
  topics: string[]
  addLabel?: string
  onDone: () => void
}) {
  const [d, setD] = useState<Draft>(() => draftFrom(question ? savedInput(question) : draft, types[0]))
  const roundsCount = question && 'rounds_count' in question ? (question.rounds_count ?? 0) : 0
  const title = question ? 'Edit question' : draft ? 'Check this draft' : 'New question'
  const ids = useId()
  const set = <K extends keyof Draft>(key: K, value: Draft[K]) => setD((prev) => ({ ...prev, [key]: value }))
  const err = (field: string) => (save.error instanceof ApiError ? save.error.messagesFor(field)[0] : undefined)
  const choice = isChoice(d.type)
  const marks = Number(d.marks) || 0
  const guide = keyPointTotal(d.keyPoints, marks)

  const changeType = (type: QuestionType) =>
    setD((prev) => ({
      ...prev,
      type,
      // Moving from multiple to single choice keeps only the first correct option.
      correct: type === 'single_choice' ? prev.correct.slice(0, 1) : prev.correct,
      marks: prev.marks || '1',
    }))

  const toggleCorrect = (i: number) =>
    set('correct', d.type === 'single_choice' ? [i] : d.correct.includes(i) ? d.correct.filter((c) => c !== i) : [...d.correct, i].sort())

  const removeOption = (i: number) =>
    setD((prev) => ({
      ...prev,
      options: prev.options.filter((_, j) => j !== i),
      correct: prev.correct.filter((c) => c !== i).map((c) => (c > i ? c - 1 : c)),
    }))

  const submit = () => {
    const input = toInput(d)
    if (draft?.draft_id !== undefined) Object.assign(input, { draft_id: draft.draft_id, draft_index: draft.draft_index })
    save.mutate({ id: question?.id, input }, { onSuccess: onDone })
  }

  const fieldError = (field: string) => {
    const message = err(field)
    return message ? (
      <p className="mt-1 text-sm text-red-600" role="alert">
        {message}
      </p>
    ) : null
  }

  return (
    <form
      className={`space-y-5 p-5 sm:p-6 ${card} ring-2 ring-brand-200`}
      onSubmit={(e) => {
        e.preventDefault()
        submit()
      }}
      aria-label={title}
    >
      <div className="flex items-center justify-between gap-3">
        <h2 className="font-display text-2xl text-ink-900">{title}</h2>
        {roundsCount > 0 && (
          <p className="text-xs text-slate-500">
            Used in {roundsCount} {roundsCount === 1 ? 'round' : 'rounds'}. Attempts already started keep the version they were given.
          </p>
        )}
      </div>

      <div className="grid gap-4 sm:grid-cols-[1fr_1fr_8rem]">
        <label className="block text-sm font-medium text-slate-700">
          Type
          <select className={`${input} mt-1`} value={d.type} onChange={(e) => changeType(e.target.value as QuestionType)}>
            {types.map((t) => (
              <option key={t} value={t}>
                {QUESTION_TYPE_LABEL[t]}
              </option>
            ))}
          </select>
        </label>
        <label className="block text-sm font-medium text-slate-700">
          Topic <span className="font-normal text-slate-400">(optional)</span>
          <input
            className={`${input} mt-1`}
            value={d.topic}
            maxLength={80}
            list={`${ids}-topics`}
            placeholder="e.g. SQL, Quantitative"
            onChange={(e) => set('topic', e.target.value)}
          />
          <datalist id={`${ids}-topics`}>
            {topics.map((t) => (
              <option key={t} value={t} />
            ))}
          </datalist>
        </label>
        <label className="block text-sm font-medium text-slate-700">
          Marks
          <input
            className={`${input} mt-1`}
            type="number"
            min={1}
            max={100}
            value={d.marks}
            aria-invalid={!!err('marks')}
            onChange={(e) => set('marks', e.target.value)}
          />
        </label>
      </div>
      {fieldError('type')}
      {fieldError('marks')}

      <label className="block text-sm font-medium text-slate-700">
        Question
        <textarea
          className={`${input} mt-1 min-h-28`}
          value={d.body}
          maxLength={5000}
          aria-invalid={!!err('body')}
          placeholder={choice ? 'What is the time complexity of binary search?' : 'Describe a time you had to learn a new tool quickly.'}
          onChange={(e) => set('body', e.target.value)}
        />
      </label>
      {fieldError('body')}

      {choice ? (
        <fieldset className="space-y-2">
          <legend className="text-sm font-medium text-slate-700">
            Options{' '}
            <span className="font-normal text-slate-400">
              ({d.type === 'single_choice' ? 'select the correct one' : 'tick every correct one; only an exact match scores'})
            </span>
          </legend>
          {d.options.map((option, i) => (
            <div key={i} className="flex items-center gap-2">
              <label className="flex shrink-0 items-center gap-1.5 text-xs text-slate-500">
                <input
                  type={d.type === 'single_choice' ? 'radio' : 'checkbox'}
                  name={`${ids}-correct`}
                  className="size-4 accent-emerald-600"
                  checked={d.correct.includes(i)}
                  onChange={() => toggleCorrect(i)}
                  aria-label={`Option ${i + 1} is correct`}
                />
                <span className="w-4 font-semibold uppercase text-slate-400">{String.fromCharCode(97 + i)}</span>
              </label>
              <input
                className={`${input} ${d.correct.includes(i) ? 'border-emerald-300 bg-emerald-50/40' : ''}`}
                value={option}
                maxLength={500}
                aria-label={`Option ${i + 1}`}
                onChange={(e) => set('options', d.options.map((o, j) => (j === i ? e.target.value : o)))}
              />
              <button
                type="button"
                className="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-700 disabled:opacity-30"
                onClick={() => removeOption(i)}
                disabled={d.options.length <= 2}
                aria-label={`Remove option ${i + 1}`}
              >
                <Icon name="x" className="size-4" />
              </button>
            </div>
          ))}
          {d.options.length < MAX_OPTIONS && (
            <button type="button" className={btn.link} onClick={() => set('options', [...d.options, ''])}>
              + Add an option
            </button>
          )}
          {fieldError('options')}
          {fieldError('correct')}
        </fieldset>
      ) : (
        <>
          {d.type === 'code' && (
            <label className="block max-w-xs text-sm font-medium text-slate-700">
              Language <span className="font-normal text-slate-400">(optional)</span>
              <input
                className={`${input} mt-1`}
                value={d.codeLanguage}
                maxLength={30}
                placeholder="e.g. Python"
                onChange={(e) => set('codeLanguage', e.target.value)}
              />
            </label>
          )}
          <fieldset className="space-y-2">
            <legend className="text-sm font-medium text-slate-700">
              Marking guide <span className="font-normal text-slate-400">(optional: what a good answer covers, and its marks)</span>
            </legend>
            {d.keyPoints.length > 0 && (
              <div className="flex gap-2 text-xs font-medium text-slate-500" aria-hidden="true">
                <span className="flex-1">What a good answer covers</span>
                <span className="w-24 shrink-0">Marks</span>
                <span className="w-8 shrink-0" />
              </div>
            )}
            {d.keyPoints.map((point, i) => (
              <div key={i} className="flex items-center gap-2">
                {/* The shared input style is full width: the row's widths are set on wrappers. */}
                <div className="min-w-0 flex-1">
                  <input
                    className={input}
                    value={point.text}
                    maxLength={300}
                    placeholder="e.g. Explains that threads share memory"
                    aria-label={`Key point ${i + 1}`}
                    onChange={(e) => set('keyPoints', d.keyPoints.map((p, j) => (j === i ? { ...p, text: e.target.value } : p)))}
                  />
                </div>
                <div className="w-24 shrink-0">
                  <input
                    className={input}
                    type="number"
                    min={0.5}
                    step={0.5}
                    value={point.marks}
                    aria-label={`Marks for key point ${i + 1}`}
                    onChange={(e) => set('keyPoints', d.keyPoints.map((p, j) => (j === i ? { ...p, marks: e.target.value } : p)))}
                  />
                </div>
                <button
                  type="button"
                  className="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                  onClick={() => set('keyPoints', d.keyPoints.filter((_, j) => j !== i))}
                  aria-label={`Remove key point ${i + 1}`}
                >
                  <Icon name="x" className="size-4" />
                </button>
              </div>
            ))}
            <div className="flex flex-wrap items-center justify-between gap-2">
              {d.keyPoints.length < MAX_POINTS && (
                <button type="button" className={btn.link} onClick={() => set('keyPoints', [...d.keyPoints, { text: '', marks: '1' }])}>
                  + Add a key point
                </button>
              )}
              {d.keyPoints.length > 0 && (
                <p className={`text-xs ${guide.matches ? 'text-emerald-700' : 'text-amber-700'}`}>
                  Key points add up to {guide.total} of {marks} marks
                  {guide.matches ? '' : ': make them equal'}
                </p>
              )}
            </div>
            {fieldError('key_points')}
          </fieldset>
        </>
      )}
      {fieldError('draft')}

      {save.error && !(save.error instanceof ApiError && Object.keys(save.error.fieldErrors).length) && (
        <p className="text-sm text-red-600" role="alert">
          {save.error.message}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <button type="button" className={btn.secondary} onClick={onDone}>
          Cancel
        </button>
        <button type="submit" className={btn.primary} disabled={save.isPending}>
          {save.isPending ? 'Saving…' : question ? 'Save changes' : addLabel}
        </button>
      </div>
    </form>
  )
}
