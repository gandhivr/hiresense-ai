import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError, del, patch, post, type Paginated } from '../../lib/api'
import type { AnalysisStatus } from '../analyses/hooks'
import type { Evidence } from '../resumes/hooks'

/** Whether AI writing is switched on (AI_LLM_PROVIDER) and its model answers right now. */
export interface AiStatus {
  enabled: boolean
  ready: boolean
  provider: string | null
  model: string | null
  message: string
  /** A model on the computer the app runs on: resume text doesn't leave it. */
  runs_locally: boolean
}

export type AiKind = 'interview_questions' | 'resume_suggestions' | 'recruiter_summary'
export type QuestionCategory = 'technical' | 'behavioural' | 'scenario'

export interface InterviewQuestion {
  id: number
  category: QuestionCategory
  focus_type: 'skill' | 'responsibility' | 'general'
  focus: string | null
  question: string
  why: string | null
  strong_answer: string[]
  practiced: boolean
}

export interface Suggestion {
  index: number
  original: string
  section: string
  rewrite: string
  why: string
  dismissed: boolean
}

export interface Summary {
  text: string
  strengths: { skill: string; point: string; evidence: Evidence | null }[]
  gaps: { skill: string; status: 'missing' | 'weak' | 'unclear'; point: string }[]
  to_check: string[]
}

/** One piece of AI-written text, stored with the model and prompt version that wrote it. */
export interface AiGeneration {
  id: number
  kind: AiKind
  status: AnalysisStatus
  job_title: string | null
  analysis_id: number | null
  application_id: number | null
  model: { provider: string | null; name: string | null; prompt_version: string | null; runs_locally: boolean } | null
  error_message: string | null
  created_at: string | null
  completed_at: string | null
  questions_count?: number
  practiced_count?: number
  questions?: InterviewQuestion[]
  suggestions?: Suggestion[]
  summary?: Summary
  /** Items the model wrote that failed the fact checks, so they were left out. */
  dropped?: number
}

export const isWritingAi = (g: Pick<AiGeneration, 'status'> | null | undefined) =>
  !!g && (g.status === 'queued' || g.status === 'running')

export const CATEGORY_LABEL: Record<QuestionCategory, string> = {
  technical: 'Technical',
  behavioural: 'Behavioural',
  scenario: 'Scenario',
}

/** The message the API gave for starting AI writing, in plain words. */
export function aiErrorMessage(error: unknown): string | null {
  if (!error) return null
  if (error instanceof ApiError) {
    if (error.status === 429) return error.message
    return error.messagesFor('ai')[0] ?? error.messagesFor('analysis')[0] ?? error.messagesFor('application')[0] ?? error.message
  }
  return 'Something went wrong. Please try again.'
}

const KEY = ['ai'] as const

export function useAiStatus() {
  return useQuery({
    queryKey: [...KEY, 'status'],
    queryFn: () => api<{ data: AiStatus }>('/ai/status').then((r) => r.data),
    staleTime: 30_000,
  })
}

/** Polls every 2 s while the model is writing; a local model's first answer can take a minute. */
export function useGeneration(id: number | undefined, initialData?: AiGeneration | null) {
  return useQuery({
    queryKey: [...KEY, 'generation', id],
    queryFn: () => api<{ data: AiGeneration }>(`/ai/generations/${id}`).then((r) => r.data),
    enabled: id !== undefined && Number.isFinite(id),
    initialData: initialData ?? undefined,
    refetchInterval: (q) => (isWritingAi(q.state.data) ? 2000 : false),
  })
}

/** The analysis's latest resume suggestions and its practice sets. */
export function useAnalysisAi(analysisId: number, enabled = true) {
  return useQuery({
    queryKey: [...KEY, 'analysis', analysisId],
    queryFn: () =>
      api<{ data: { suggestions: AiGeneration | null; interview_sets: AiGeneration[] } }>(`/analyses/${analysisId}/ai`).then(
        (r) => r.data,
      ),
    enabled: enabled && Number.isFinite(analysisId),
    refetchInterval: (q) =>
      isWritingAi(q.state.data?.suggestions) || q.state.data?.interview_sets.some(isWritingAi) ? 2000 : false,
  })
}

export function useInterviewSets(page = 1) {
  return useQuery({
    queryKey: [...KEY, 'sets', page],
    queryFn: () => api<Paginated<AiGeneration>>(`/interview-sets?page=${page}`),
    placeholderData: keepPreviousData,
    refetchInterval: (q) => (q.state.data?.data.some(isWritingAi) ? 2500 : false),
  })
}

/** Start writing something; the reply is the new (or already running) request. */
export function useCreateGeneration() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: { kind: 'interview_questions' | 'resume_suggestions'; analysisId: number } | { kind: 'recruiter_summary'; applicationId: number }) => {
      const path =
        input.kind === 'recruiter_summary'
          ? `/recruiter/applications/${input.applicationId}/summary`
          : `/analyses/${input.analysisId}/${input.kind === 'interview_questions' ? 'interview-questions' : 'suggestions'}`
      return post<{ data: AiGeneration }>(path).then((r) => r.data)
    },
    onSuccess: (generation) => {
      qc.setQueryData([...KEY, 'generation', generation.id], generation)
      qc.invalidateQueries({ queryKey: KEY })
      qc.invalidateQueries({ queryKey: ['applications'] })
    },
  })
}

/** Tick a practice question off, or undo. Updates the set in place. */
export function usePractice(generationId: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ questionId, practiced }: { questionId: number; practiced: boolean }) =>
      patch<{ data: { id: number; practiced: boolean } }>(`/ai/generations/${generationId}/questions/${questionId}`, {
        practiced,
      }).then((r) => r.data),
    onSuccess: (result) => {
      qc.setQueryData<AiGeneration>([...KEY, 'generation', generationId], (g) =>
        g?.questions ? { ...g, questions: g.questions.map((q) => (q.id === result.id ? { ...q, practiced: result.practiced } : q)) } : g,
      )
      qc.invalidateQueries({ queryKey: [...KEY, 'sets'] })
      qc.invalidateQueries({ queryKey: [...KEY, 'analysis'] })
    },
  })
}

export function useDismissSuggestions() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, dismissed }: { id: number; dismissed: number[] }) =>
      patch<{ data: AiGeneration }>(`/ai/generations/${id}`, { dismissed }).then((r) => r.data),
    onSuccess: (generation) => {
      qc.setQueryData([...KEY, 'generation', generation.id], generation)
      qc.setQueryData<{ suggestions: AiGeneration | null; interview_sets: AiGeneration[] }>(
        [...KEY, 'analysis', generation.analysis_id],
        (d) => (d && d.suggestions?.id === generation.id ? { ...d, suggestions: generation } : d),
      )
    },
  })
}

export function useDeleteGeneration() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (id: number) => del(`/ai/generations/${id}`),
    onSuccess: (_, id) => {
      qc.removeQueries({ queryKey: [...KEY, 'generation', id] })
      qc.invalidateQueries({ queryKey: KEY })
    },
  })
}
