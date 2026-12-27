import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, del, patch, post, put } from '../../lib/api'
import { isWritingAi, type AiGeneration, type DraftLevel } from '../ai/hooks'
import type { QuestionInput, Round } from './hooks'

/** Rounds the AI can draft. Aptitude isn't one: nothing in a job says what to ask. */
export type DraftableRound = 'technical' | 'interview'

export interface RoundDraftRequest {
  type: DraftableRound
  count: number
  /** Left out: worked out from the experience the job asks for. */
  level?: DraftLevel
}

export interface RoundApproval {
  title: string
  duration_minutes: number
  monitored: boolean
  camera: boolean
}

const key = (jobId: number) => ['ai', 'round-drafts', jobId] as const

/** Publishing a job starts its drafts in the background, so for a while an empty list may only mean "not yet". */
const AFTER_PUBLISHING = 2 * 60_000

/** Rounds drafted for a job that wait for a decision. Questions arrive in parts while one is written. */
export function useRoundDrafts(jobId: number, publishedAt?: string | null) {
  return useQuery({
    queryKey: key(jobId),
    queryFn: () => api<{ data: AiGeneration[] }>(`/recruiter/jobs/${jobId}/round-drafts`).then((r) => r.data),
    enabled: Number.isFinite(jobId),
    refetchInterval: (q) => {
      const justPublished = !!publishedAt && Date.now() - new Date(publishedAt).getTime() < AFTER_PUBLISHING
      return q.state.data?.some(isWritingAi) || (justPublished && !q.state.data?.length) ? 2500 : false
    },
  })
}

export function useStartRoundDraft(jobId: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (request: RoundDraftRequest) =>
      post<{ data: AiGeneration }>(`/recruiter/jobs/${jobId}/round-drafts`, request).then((r) => r.data),
    onSuccess: () => qc.invalidateQueries({ queryKey: key(jobId) }),
  })
}

/** Puts the server's version of a draft in the list, so the page changes at once. */
function useReplace(jobId: number) {
  const qc = useQueryClient()
  return (draft: AiGeneration) => qc.setQueryData<AiGeneration[]>(key(jobId), (list) => list?.map((d) => (d.id === draft.id ? draft : d)))
}

/** Takes a question out of the draft, or puts it back. */
export function useKeepQuestion(jobId: number, draftId: number) {
  const replace = useReplace(jobId)
  return useMutation({
    mutationFn: (input: { index: number; dismissed: boolean }) =>
      patch<{ data: AiGeneration }>(`/recruiter/drafts/${draftId}`, input).then((r) => r.data),
    onSuccess: replace,
  })
}

/** Saves a person's own version of a drafted question; `id` is its place in the draft. */
export function useEditDrafted(jobId: number, draftId: number) {
  const replace = useReplace(jobId)
  return useMutation({
    mutationFn: ({ id, input }: { id?: number; input: QuestionInput }) =>
      put<{ data: AiGeneration }>(`/recruiter/round-drafts/${draftId}/questions/${id}`, input).then((r) => r.data),
    onSuccess: replace,
  })
}

/** The one click that puts the questions in the bank and adds the round to the job. */
export function useApproveRound(jobId: number, draftId: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: RoundApproval) => post<{ data: Round }>(`/recruiter/round-drafts/${draftId}/approve`, input).then((r) => r.data),
    onSuccess: () =>
      Promise.all([qc.invalidateQueries({ queryKey: ['assessments'] }), qc.invalidateQueries({ queryKey: key(jobId) })]),
  })
}

export function useDiscardRound(jobId: number, draftId: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: () => del(`/recruiter/round-drafts/${draftId}`),
    onSuccess: () => qc.invalidateQueries({ queryKey: key(jobId) }),
  })
}
