import { aiErrorMessage, useAiStatus, useCreateGeneration, useGeneration } from '../ai/hooks'
import { isChoice } from './format'
import type { AttemptReview } from './hooks'

/** The latest suggested marks for an attempt, and asking for them. */
export function useMarkSuggestions(a: AttemptReview) {
  const { data: status } = useAiStatus()
  const create = useCreateGeneration()
  const latest = create.data ?? a.ai?.marks
  const { data: generation } = useGeneration(latest?.id, latest)
  // Written answers with something in them and a guide to compare them with.
  const markable = (a.questions ?? []).filter((q) => !isChoice(q.type) && q.answer.text.trim() !== '' && (q.key_points ?? []).length > 0)

  return {
    status,
    generation,
    markable,
    starting: create.isPending,
    error: aiErrorMessage(create.error),
    start: () => create.mutate({ kind: 'answer_marks', attemptId: a.id }),
    suggestionFor: (position: number) => generation?.mark_suggestions?.items.find((s) => s.position === position),
  }
}
