import { useId, useState } from 'react'
import { Icon } from '../../components/icons'
import { btn, card, input } from '../../lib/styles'
import { AiNotReady } from '../ai/components'
import {
  aiErrorMessage,
  isWritingAi,
  useAiStatus,
  useBankDrafts,
  useCreateGeneration,
  useGeneration,
  type DraftLevel,
} from '../ai/hooks'
import { useSaveQuestion, type QuestionType } from './hooks'
import QuestionDrafts from './QuestionDrafts'

const TYPES: [QuestionType, string][] = [
  ['single_choice', 'Single choice'],
  ['short_text', 'Short answer'],
  ['long_text', 'Long answer'],
  ['code', 'Code'],
]

const LEVELS: [DraftLevel, string][] = [
  ['basic', 'Basic'],
  ['intermediate', 'Intermediate'],
  ['advanced', 'Advanced'],
]

/** "Draft with AI" on the question bank page. Hidden while AI writing is switched off. */
export default function BankDrafts({ topics }: { topics: string[] }) {
  const status = useAiStatus().data?.question_writer
  const enabled = !!status?.enabled
  const latest = useBankDrafts(enabled)
  const { data: generation } = useGeneration(latest.data?.id, latest.data)
  const create = useCreateGeneration()
  const save = useSaveQuestion()
  const ids = useId()
  const [open, setOpen] = useState<boolean | null>(null)
  const [topic, setTopic] = useState('')
  const [type, setType] = useState<QuestionType>('single_choice')
  const [level, setLevel] = useState<DraftLevel>('basic')
  const [count, setCount] = useState(3)
  const [language, setLanguage] = useState('')

  if (!enabled) return null
  const writing = isWritingAi(generation)
  const unread = generation?.drafts?.questions.some((q) => q.state === 'new') ?? false
  // Opens by itself while there is something to look at, until someone opens or closes it.
  const expanded = open ?? (writing || unread)

  return (
    <section className={card} aria-labelledby={`${ids}-heading`}>
      <button
        type="button"
        className="flex w-full items-center justify-between gap-3 rounded-2xl p-4 text-left sm:px-5"
        aria-expanded={expanded}
        aria-controls={`${ids}-panel`}
        onClick={() => setOpen(!expanded)}
      >
        <span className="flex items-center gap-3">
          <span className="grid size-9 place-items-center rounded-xl bg-brand-50 text-brand-600">
            <Icon name="sparkles" className="size-4" />
          </span>
          <span>
            <span id={`${ids}-heading`} className="block text-sm font-semibold text-ink-900">
              Draft questions with AI
            </span>
            <span className="block text-xs text-slate-500">You check each draft before it goes into the bank.</span>
          </span>
        </span>
        <Icon name="chevronDown" className={`size-4 text-slate-400 transition ${expanded ? 'rotate-180' : ''}`} />
      </button>

      {expanded && (
        <div id={`${ids}-panel`} className="space-y-4 border-t border-slate-100 p-4 sm:p-5">
          <p className="flex items-start gap-2 text-sm text-slate-600">
            <Icon name="info" className="mt-0.5 size-4 shrink-0 text-slate-400" />
            AI drafts can have a wrong answer or an unclear question, more often with a small model. Read each one as if a new colleague
            wrote it.
          </p>
          <form
            className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_1fr_5.5rem_auto] lg:items-end"
            aria-label="Draft questions with AI"
            onSubmit={(e) => {
              e.preventDefault()
              setOpen(true)
              create.mutate({
                kind: 'question_drafts',
                request: { topic: topic.trim(), type, level, count, ...(type === 'code' && { code_language: language.trim() || null }) },
              })
            }}
          >
            <label className="block text-sm font-medium text-slate-700">
              Topic
              <input
                className={`${input} mt-1`}
                value={topic}
                minLength={2}
                maxLength={80}
                required
                list={`${ids}-topics`}
                placeholder="e.g. SQL joins"
                onChange={(e) => setTopic(e.target.value)}
              />
              <datalist id={`${ids}-topics`}>
                {topics.map((t) => (
                  <option key={t} value={t} />
                ))}
              </datalist>
            </label>
            <label className="block text-sm font-medium text-slate-700">
              Kind of question
              <select className={`${input} mt-1`} value={type} onChange={(e) => setType(e.target.value as QuestionType)}>
                {TYPES.map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
            </label>
            <label className="block text-sm font-medium text-slate-700">
              Level
              <select className={`${input} mt-1`} value={level} onChange={(e) => setLevel(e.target.value as DraftLevel)}>
                {LEVELS.map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
            </label>
            <label className="block text-sm font-medium text-slate-700">
              How many
              <select className={`${input} mt-1`} value={count} onChange={(e) => setCount(Number(e.target.value))}>
                {[1, 2, 3, 4, 5].map((n) => (
                  <option key={n}>{n}</option>
                ))}
              </select>
            </label>
            <button type="submit" className={btn.primary} disabled={writing || create.isPending || !status.ready}>
              <Icon name="sparkles" className="size-4" /> {writing ? 'Drafting…' : 'Draft'}
            </button>
            {type === 'code' && (
              <label className="block text-sm font-medium text-slate-700">
                Language <span className="font-normal text-slate-400">(optional)</span>
                <input
                  className={`${input} mt-1`}
                  value={language}
                  maxLength={30}
                  placeholder="e.g. Python"
                  onChange={(e) => setLanguage(e.target.value)}
                />
              </label>
            )}
          </form>
          {create.error && (
            <p role="alert" className="text-sm text-red-600">
              {aiErrorMessage(create.error)}
            </p>
          )}
          {!status.ready && <AiNotReady status={status} />}
          {generation && (
            <QuestionDrafts key={generation.id} generation={generation} save={save} topics={topics} addLabel="Add to the bank" />
          )}
        </div>
      )}
    </section>
  )
}
