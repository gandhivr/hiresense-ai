import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError, del, patch, post, type Paginated } from '../../lib/api'
import type { AnalysisStatus } from '../analyses/hooks'
import type { KeyPoint, QuestionAbout, QuestionType } from '../assessments/hooks'
import type { Evidence } from '../resumes/hooks'

/** Whether a model is switched on and answers right now. */
export interface ModelStatus {
  enabled: boolean
  ready: boolean
  provider: string | null
  model: string | null
  message: string
  /** A model on the computer the app runs on: what it reads doesn't leave it. */
  runs_locally: boolean
}

/** The main model (AI_LLM_PROVIDER), which may read resume text, and the one that writes test questions. */
export interface AiStatus extends ModelStatus {
  question_writer: ModelStatus
  /** Drafted answers are compared with official documentation. */
  source_check: boolean
  /** A first publish starts drafting rounds for the job. */
  auto_draft_rounds: boolean
}

export const PROVIDER_NAME: Record<string, string> = {
  gemini: 'Google (Gemini)',
  anthropic: 'Anthropic (Claude)',
}

export type AiKind =
  | 'interview_questions'
  | 'resume_suggestions'
  | 'recruiter_summary'
  | 'answer_marks'
  | 'assessment_summary'
  | 'interview_draft'
  | 'question_drafts'
  | 'round_draft'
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

/** One key point of the marking guide, compared with an answer. The marks come from the verdict, worked out by code. */
export interface SuggestedPoint {
  text: string
  max: number
  marks: number
  /** unclear: the model couldn't back up what it said, so a person should decide. */
  verdict: 'covered' | 'partly' | 'not_covered' | 'unclear'
  /** Part of the candidate's own answer. */
  quote: string | null
  note: string
}

/** A suggested mark for one answer, or why there is none. It changes nothing by itself. */
export interface MarkSuggestion {
  position: number
  error?: string
  points?: SuggestedPoint[]
  marks?: number
  /** Parts of the answer that looked like instructions to an AI, so the model didn't see them. */
  hidden_parts?: number
}

export interface AssessmentNotes {
  overview: string
  went_well: { position: number; point: string }[]
  /** Every question without full marks. Written by code from the marks, not by the model. */
  missed: { position: number; point: string }[]
  to_ask: string[]
  /** The total the notes describe; if marks change later, they are out of date. */
  marks_awarded: number | null
}

export type DraftLevel = 'basic' | 'intermediate' | 'advanced'

/** What the team asked for: a topic for the bank, or only a number of questions for an interview. */
export interface DraftRequest {
  count: number
  topic?: string
  type?: QuestionType
  level?: DraftLevel
  code_language?: string | null
}

/** Whether official documentation says the same as a drafted answer, and where. Help for a person, not proof. */
export interface AnswerSource {
  result: 'supported' | 'not_found' | 'no_documentation' | 'not_checked'
  source: string | null
  title: string | null
  url: string | null
  quote: string | null
}

/** A question the model drafted. It reaches nobody until a person adds it. */
export interface DraftedQuestion {
  index: number
  state: 'new' | 'added' | 'dismissed'
  type: QuestionType
  topic: string | null
  body: string
  marks: number
  options: string[]
  /** Positions in `options`. */
  correct: number[]
  key_points: KeyPoint[]
  code_language: string | null
  about: QuestionAbout | null
  /** The model's reason for its answer to a choice question. */
  reason: string | null
  /** Whether the model, asked again without the key, chose the same option. Agreement is not proof. */
  checked: 'agreed' | 'disagreed' | 'not_checked' | null
  source: AnswerSource | null
  /** Set when it comes from the team's question bank, not from the model. */
  question_id: number | null
  /** A person changed it since. */
  edited: boolean
}

/** One piece of AI-written text, stored with the model and prompt version that wrote it. */
export interface AiGeneration {
  id: number
  kind: AiKind
  status: AnalysisStatus
  job_title: string | null
  analysis_id: number | null
  application_id: number | null
  assessment_id: number | null
  model: { provider: string | null; name: string | null; prompt_version: string | null; runs_locally: boolean } | null
  error_message: string | null
  created_at: string | null
  completed_at: string | null
  questions_count?: number
  practiced_count?: number
  questions?: InterviewQuestion[]
  suggestions?: Suggestion[]
  summary?: Summary
  /** Grows while it runs: one item per answer. */
  mark_suggestions?: { total: number; items: MarkSuggestion[] }
  assessment_summary?: AssessmentNotes
  drafts?: { request: DraftRequest; questions: DraftedQuestion[] }
  /** A whole round drafted from a job; its questions arrive in parts. */
  round?: { type: 'technical' | 'interview'; wanted: number; parts_done: number; parts: number }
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
    return (
      ['ai', 'analysis', 'application', 'assessment', 'job', 'type', 'topic', 'count'].map((f) => error.messagesFor(f)[0]).find(Boolean) ??
      error.message
    )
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

type NewWriting =
  | { kind: 'interview_questions' | 'resume_suggestions'; analysisId: number }
  | { kind: 'recruiter_summary'; applicationId: number }
  | { kind: 'answer_marks' | 'assessment_summary'; attemptId: number }
  | { kind: 'interview_draft'; applicationId: number; roundId: number; request: DraftRequest }
  | { kind: 'question_drafts'; request: DraftRequest }

function writingPath(input: NewWriting): string {
  switch (input.kind) {
    case 'interview_questions':
      return `/analyses/${input.analysisId}/interview-questions`
    case 'resume_suggestions':
      return `/analyses/${input.analysisId}/suggestions`
    case 'recruiter_summary':
      return `/recruiter/applications/${input.applicationId}/summary`
    case 'answer_marks':
      return `/recruiter/assessments/${input.attemptId}/suggest-marks`
    case 'assessment_summary':
      return `/recruiter/assessments/${input.attemptId}/summary`
    case 'interview_draft':
      return `/recruiter/applications/${input.applicationId}/rounds/${input.roundId}/drafts`
    case 'question_drafts':
      return '/recruiter/questions/drafts'
  }
}

/** Start writing something; the reply is the new (or already running) request. */
export function useCreateGeneration() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: NewWriting) =>
      post<{ data: AiGeneration }>(writingPath(input), 'request' in input ? input.request : undefined).then((r) => r.data),
    onSuccess: (generation) => {
      qc.setQueryData([...KEY, 'generation', generation.id], generation)
      qc.invalidateQueries({ queryKey: KEY })
      qc.invalidateQueries({ queryKey: ['applications'] })
      qc.invalidateQueries({ queryKey: ['assessments'] })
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

/** This recruiter's latest drafts for the question bank, or null. */
export function useBankDrafts(enabled: boolean) {
  return useQuery({
    queryKey: [...KEY, 'bank-drafts'],
    queryFn: () => api<{ data: AiGeneration | null }>('/recruiter/questions/drafts').then((r) => r.data),
    enabled,
  })
}

/** Put a drafted question aside, or bring it back. */
export function useDismissDraft(generationId: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: { index: number; dismissed: boolean }) =>
      patch<{ data: AiGeneration }>(`/recruiter/drafts/${generationId}`, input).then((r) => r.data),
    onSuccess: (generation) => qc.setQueryData([...KEY, 'generation', generationId], generation),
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
