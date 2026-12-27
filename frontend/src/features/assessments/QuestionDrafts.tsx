import { useState } from 'react'
import { Icon } from '../../components/icons'
import { ErrorNote } from '../../components/ui'
import { btn, card } from '../../lib/styles'
import { AiFailedNote, AiLabel, AiWriting } from '../ai/components'
import { isWritingAi, useDismissDraft, type AiGeneration, type DraftedQuestion } from '../ai/hooks'
import { AnswerKey, QuestionBasis } from './components'
import { formatMarks, isChoice, QUESTION_TYPE_LABEL } from './format'
import QuestionEditor, { type SaveRequest } from './QuestionEditor'
import type { QuestionInput, QuestionType } from './hooks'

const optionId = (i: number) => String.fromCharCode(97 + i)

/** A draft in the shape the form takes, with the link that marks it as used once it's added. */
function draftInput(generationId: number, d: DraftedQuestion): QuestionInput {
  return {
    draft_id: generationId,
    draft_index: d.index,
    type: d.type,
    topic: d.topic,
    body: d.body,
    marks: d.marks,
    options: d.options,
    correct: d.correct,
    key_points: d.key_points,
    code_language: d.code_language,
  }
}

/**
 * The questions a model drafted, for the bank or for one applicant's interview. Each one is added
 * by a person, through the same form as a question they write themselves, or put aside.
 */
export default function QuestionDrafts({
  generation,
  save,
  types,
  topics,
  addLabel,
}: {
  generation: AiGeneration
  save: SaveRequest & { reset: () => void }
  types?: QuestionType[]
  topics: string[]
  addLabel: string
}) {
  const [open, setOpen] = useState<number | null>(null)
  // Known here before the list has reloaded, so a draft can't be added twice in between.
  const [justAdded, setJustAdded] = useState<number[]>([])
  const dismiss = useDismissDraft(generation.id)

  if (isWritingAi(generation)) {
    return <AiWriting title="Drafting questions…" />
  }
  if (generation.status === 'failed') {
    return <AiFailedNote message={generation.error_message} />
  }

  const drafts = (generation.drafts?.questions ?? []).map((d) => (justAdded.includes(d.index) ? { ...d, state: 'added' as const } : d))
  const left = drafts.filter((d) => d.state === 'new').length
  const dropped = generation.dropped ?? 0
  const saveDraft = (index: number): SaveRequest => ({
    ...save,
    mutate: (variables, { onSuccess }) =>
      save.mutate(variables, {
        onSuccess: () => {
          setJustAdded((added) => [...added, index])
          onSuccess()
        },
      }),
  })

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <AiLabel generation={generation} />
        <p className="text-xs text-slate-500">
          {left === 0 ? 'No drafts left to check.' : `${left} ${left === 1 ? 'draft' : 'drafts'} to check.`}
          {dropped > 0 && ` ${dropped} ${dropped === 1 ? 'was' : 'were'} left out because ${dropped === 1 ? 'it' : 'they'} couldn’t be used.`}
        </p>
      </div>
      <ul className="space-y-3" aria-label="Drafts">
        {drafts.map((d) =>
          open === d.index && d.state === 'new' ? (
            <li key={d.index}>
              <QuestionEditor
                draft={draftInput(generation.id, d)}
                save={saveDraft(d.index)}
                types={types}
                topics={topics}
                addLabel={addLabel}
                onDone={() => setOpen(null)}
              />
            </li>
          ) : (
            <DraftCard
              key={d.index}
              draft={d}
              busy={dismiss.isPending}
              onOpen={() => {
                save.reset()
                setOpen(d.index)
              }}
              onDismiss={(dismissed) => dismiss.mutate({ index: d.index, dismissed })}
            />
          ),
        )}
      </ul>
      <ErrorNote error={dismiss.error} />
    </div>
  )
}

function DraftCard({
  draft: d,
  busy,
  onOpen,
  onDismiss,
}: {
  draft: DraftedQuestion
  busy: boolean
  onOpen: () => void
  onDismiss: (dismissed: boolean) => void
}) {
  if (d.state !== 'new') {
    return (
      <li className="flex items-center justify-between gap-3 rounded-2xl border border-dashed border-slate-200 px-4 py-2.5 text-sm text-slate-500">
        <span className="min-w-0 truncate">
          <span className="font-semibold">{d.state === 'added' ? 'Added' : 'Put aside'}:</span> {d.body}
        </span>
        {d.state === 'dismissed' && (
          <button className={`${btn.link} shrink-0`} onClick={() => onDismiss(false)} disabled={busy}>
            Bring back
          </button>
        )}
      </li>
    )
  }

  return (
    <li className={`p-4 sm:p-5 ${card}`}>
      <div className="flex flex-wrap items-center gap-2 text-xs">
        <span className="rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">{QUESTION_TYPE_LABEL[d.type]}</span>
        {d.topic && <span className="rounded-full bg-slate-100 px-2 py-0.5 font-medium text-slate-600">{d.topic}</span>}
        <span className="text-slate-500">
          {formatMarks(d.marks)} {d.marks === 1 ? 'mark' : 'marks'}
        </span>
      </div>
      <p className="mt-2 whitespace-pre-line text-[15px] text-ink-900">{d.body}</p>
      <QuestionBasis about={d.about} />
      <AnswerKey
        question={{
          type: d.type,
          options: d.options.map((text, i) => ({ id: optionId(i), text })),
          correct_options: d.correct.map(optionId),
          key_points: d.key_points,
          code_language: d.code_language,
        }}
      />
      {isChoice(d.type) && <KeyCheck draft={d} />}
      <div className="mt-4 flex flex-wrap gap-2">
        <button className={`${btn.primary} px-3 py-1.5`} onClick={onOpen}>
          Check and add
        </button>
        <button className={`${btn.secondary} px-3 py-1.5`} onClick={() => onDismiss(true)} disabled={busy}>
          Put aside
        </button>
      </div>
    </li>
  )
}

/** How far to trust a drafted answer key: the model's reason, and whether it agreed with itself. */
function KeyCheck({ draft: d }: { draft: DraftedQuestion }) {
  return (
    <div className="mt-3 space-y-1.5 text-sm">
      {d.reason && (
        <p className="text-slate-600">
          <span className="font-semibold">The AI’s reason:</span> {d.reason}
        </p>
      )}
      {d.checked === 'disagreed' ? (
        <p className="flex items-start gap-2 rounded-xl bg-amber-50 px-3 py-2 text-amber-900 ring-1 ring-amber-200">
          <Icon name="info" className="mt-0.5 size-4 shrink-0" />
          Asked again without the key, the AI didn’t choose this answer. The question may be unclear or the key wrong.
        </p>
      ) : (
        <p className="text-xs text-slate-500">
          {d.checked === 'agreed'
            ? 'Asked again without the key, the AI chose the same answer. It can still be wrong, so check it yourself.'
            : 'The AI didn’t check this answer a second time. Check it yourself.'}
        </p>
      )}
    </div>
  )
}
