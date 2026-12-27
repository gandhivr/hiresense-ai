import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, del, post, put, type Paginated } from '../../lib/api'
import type { AiGeneration, AnswerSource } from '../ai/hooks'

export type QuestionType = 'single_choice' | 'multiple_choice' | 'short_text' | 'long_text' | 'code'
export type RoundType = 'aptitude' | 'technical' | 'interview'
/** "expired" is an invitation that wasn't started in time. */
export type AttemptStatus = 'invited' | 'expired' | 'in_progress' | 'submitted'

export interface Option {
  id: string
  text: string
}

export interface KeyPoint {
  text: string
  marks: number
}

export type MonitoringType =
  | 'left_page'
  | 'fullscreen_exit'
  | 'no_fullscreen'
  | 'paste_blocked'
  | 'copy_blocked'
  | 'sudden_text'
  | 'screenshot_key'
  | 'second_screen'
  | 'other_window'
  | 'print_blocked'
  | 'camera_on'
  | 'camera_off'
  | 'camera_unchecked'
  | 'phone_seen'
  | 'phone_disputed'
  | 'second_person'
  | 'nobody_seen'

/** Something the candidate's test page noticed. A fact for a person to weigh, never a verdict. */
export interface MonitoringFact {
  id: number
  type: MonitoringType
  label: string
  position: number | null
  seconds: number | null
  characters: number | null
  occurred_at: string | null
}

/** A question in the team's bank, with its answer key. */
export interface Question {
  id: number
  type: QuestionType
  topic: string | null
  body: string
  marks: number
  options: Option[] | null
  correct_options: string[] | null
  key_points: KeyPoint[] | null
  code_language: string | null
  ai_drafted: boolean
  /** Documentation that backs the answer, if it was looked up. */
  source: AnswerSource | null
  rounds_count?: number
  updated_at: string | null
}

/** What the API takes: options as text, the correct ones as indexes. */
export interface QuestionInput {
  /** The AI draft this started as, so the draft is marked as used. */
  draft_id?: number
  draft_index?: number
  type: QuestionType
  topic: string | null
  body: string
  marks: number
  options?: string[]
  correct?: number[]
  key_points?: KeyPoint[]
  code_language?: string | null
}

/** What an interview question starts from: a line of the resume, a skill the resume doesn't show, or a skill or duty of the job. */
export interface QuestionAbout {
  kind: 'resume' | 'gap' | 'skill' | 'responsibility'
  text: string
}

/** A question the team prepared for one applicant's interview round. Always answered in writing. */
export interface PreparedQuestion {
  id: number
  type: QuestionType
  topic: string | null
  body: string
  marks: number
  key_points: KeyPoint[] | null
  code_language: string | null
  about: QuestionAbout | null
  ai_drafted: boolean
}

export interface InterviewPlan {
  candidate: string | null
  job: { id: number; title: string }
  /** common_questions: the round's own questions, asked of everyone before the prepared ones. */
  round: { id: number; title: string; duration_minutes: number; common_questions: number }
  latest_attempt: AttemptStatus | null
  can_draft: boolean
  max: number
  questions: PreparedQuestion[]
  draft: AiGeneration | null
}

export interface QuestionBank extends Paginated<Question> {
  meta: Paginated<Question>['meta'] & { topics: string[]; bank_size: number }
}

export interface Round {
  id: number
  position: number
  type: RoundType
  type_label: string
  title: string
  instructions: string | null
  duration_minutes: number
  /** How many questions each candidate gets; null means all of them. */
  question_count: number | null
  shuffle: boolean
  /** A guide for people reading results, in percent. Nothing acts on it. */
  pass_mark: number | null
  monitored: boolean
  /** Part of monitoring: the test can be taken only with the camera on. */
  camera: boolean
  question_ids: number[] | null
  pool: { questions: number; marks: number; draw: number } | null
  attempts_count?: number
}

export interface RoundInput {
  type: RoundType
  title: string
  instructions: string | null
  duration_minutes: number
  question_count: number | null
  shuffle: boolean
  pass_mark: number | null
  monitored: boolean
  camera: boolean
  question_ids: number[]
}

/** An attempt as the candidate sees it. Never marks or the answer key. */
export interface Attempt {
  id: number
  application_id: number
  status: AttemptStatus
  /** 2 or more is a retest. */
  try_number: number
  round: { type: RoundType; type_label: string; title: string; instructions: string | null; minutes: number }
  job: { id: number; title: string; organization: string | null } | null
  monitored: boolean
  /** The camera has to be on. Its picture never leaves the browser. */
  camera: boolean
  /** An interview round: the page holds one question, and there is no way back to an earlier one. */
  one_at_a_time: boolean
  question_count: number | null
  available_until: string | null
  started_at: string | null
  deadline_at: string | null
  submitted_at: string | null
  submitted_by: 'candidate' | 'time_up' | null
  /** Only while in progress, on the attempt's own page. */
  questions?: PaperQuestion[]
  answers?: SavedAnswer[]
}

export interface PaperQuestion {
  position: number
  type: QuestionType
  topic: string | null
  body: string
  marks: number
  options: Option[] | null
  code_language: string | null
}

export interface SavedAnswer {
  position: number
  selected_options: string[]
  text: string
  saved_at: string | null
}

/** The value of one answer while it's being given. */
export interface AnswerValue {
  selected_options?: string[]
  text?: string
}

/** An attempt as the hiring team sees it. */
export interface AttemptReview {
  id: number
  application_id: number
  round_id: number
  status: AttemptStatus
  /** 2 or more is a retest, with the team's reason. */
  try_number: number
  retest_reason: string | null
  /** Only on the attempt's own page: every try at this round. */
  tries?: { id: number; try_number: number; status: AttemptStatus }[]
  round: { type: RoundType; type_label: string; title: string; minutes: number; extra_minutes: number; pass_mark: number | null }
  invited_by: string | null
  available_until: string | null
  started_at: string | null
  deadline_at: string | null
  submitted_at: string | null
  submitted_by: 'candidate' | 'time_up' | null
  monitored: boolean
  camera: boolean
  /** Only on the attempt's own page, when it is monitored. */
  monitoring?: { connected: boolean; events: MonitoringFact[] }
  question_count: number | null
  marks: { awarded: number; available: number; to_mark: number } | null
  candidate: { name: string; email: string } | null
  job: { id: number; title: string } | null
  questions?: ReviewedQuestion[]
  /** AI help for the team, on the attempt's own page once submitted. The candidate never sees it. */
  ai?: { marks: AiGeneration | null; summary: AiGeneration | null }
}

export interface ReviewedQuestion extends PaperQuestion {
  correct_options: string[] | null
  key_points: KeyPoint[] | null
  /** Only on questions prepared for this applicant. */
  about?: QuestionAbout | null
  ai_drafted?: boolean
  answer: {
    selected_options: string[]
    text: string
    marks_awarded: number | null
    marked_by: 'auto' | 'recruiter' | null
    marker: string | null
    marked_at: string | null
  }
}

/** The rounds of an applicant's job, and their invitations. */
export interface ApplicantAssessments {
  rounds: {
    id: number
    type: RoundType
    type_label: string
    title: string
    duration_minutes: number
    /** How many this applicant would get, the prepared ones included. */
    questions: number
    /** Interview rounds: how many of them were prepared for this applicant. */
    prepared: number
    pool: number
    pass_mark: number | null
    monitored: boolean
    camera: boolean
  }[]
  attempts: AttemptReview[]
}

/** Responses about a running attempt carry the server's clock, so the timer can ignore the device's. */
interface WithServerTime<T> {
  data: T
  meta: { server_now: string }
}

/** Milliseconds to add to Date.now() to get the server's time. */
export const clockOffset = (serverNow: string, receivedAt = Date.now()) => new Date(serverNow).getTime() - receivedAt

const KEY = ['assessments'] as const

function useInvalidate() {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: KEY })
    qc.invalidateQueries({ queryKey: ['applications'] })
    qc.invalidateQueries({ queryKey: ['ai'] }) // a draft that was added is marked as used
  }
}

// --- Hiring team: the question bank ---

export interface BankFilters {
  type?: QuestionType | ''
  topic?: string
  q?: string
  page?: number
  per_page?: number
}

export function useQuestionBank(filters: BankFilters = {}) {
  const qs = new URLSearchParams(
    Object.entries(filters)
      .filter(([, v]) => v !== '' && v !== undefined)
      .map(([k, v]) => [k, String(v)]),
  ).toString()
  return useQuery({
    queryKey: [...KEY, 'bank', filters],
    queryFn: () => api<QuestionBank>(`/recruiter/questions?${qs}`),
    placeholderData: keepPreviousData,
  })
}

export function useSaveQuestion() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ id, input }: { id?: number; input: QuestionInput }) =>
      (id ? put<{ data: Question }>(`/recruiter/questions/${id}`, input) : post<{ data: Question }>('/recruiter/questions', input)).then(
        (r) => r.data,
      ),
    onSuccess: invalidate,
  })
}

export function useDeleteQuestion() {
  const invalidate = useInvalidate()
  return useMutation({ mutationFn: (id: number) => del(`/recruiter/questions/${id}`), onSuccess: invalidate })
}

export function useAddSamples() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: () => post<{ data: { added: number } }>('/recruiter/questions/samples').then((r) => r.data),
    onSuccess: invalidate,
  })
}

// --- Hiring team: questions for one applicant's interview ---

export function useInterviewPlan(applicationId: number, roundId: number) {
  return useQuery({
    queryKey: [...KEY, 'plan', applicationId, roundId],
    queryFn: () =>
      api<{ data: InterviewPlan }>(`/recruiter/applications/${applicationId}/rounds/${roundId}/questions`).then((r) => r.data),
    enabled: Number.isFinite(applicationId) && Number.isFinite(roundId),
  })
}

export function useSavePrepared(applicationId: number, roundId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ id, input }: { id?: number; input: QuestionInput }) =>
      (id
        ? put<{ data: PreparedQuestion }>(`/recruiter/prepared-questions/${id}`, input)
        : post<{ data: PreparedQuestion }>(`/recruiter/applications/${applicationId}/rounds/${roundId}/questions`, input)
      ).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useDeletePrepared() {
  const invalidate = useInvalidate()
  return useMutation({ mutationFn: (id: number) => del(`/recruiter/prepared-questions/${id}`), onSuccess: invalidate })
}

export function useReorderPrepared(applicationId: number, roundId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (ids: number[]) => put<void>(`/recruiter/applications/${applicationId}/rounds/${roundId}/questions/order`, { ids }),
    onSuccess: invalidate,
  })
}

// --- Hiring team: a job's rounds ---

export function useRounds(jobId: number) {
  return useQuery({
    queryKey: [...KEY, 'rounds', jobId],
    queryFn: () => api<{ data: Round[] }>(`/recruiter/jobs/${jobId}/rounds`).then((r) => r.data),
    enabled: Number.isFinite(jobId),
  })
}

export function useSaveRound(jobId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ id, input }: { id?: number; input: RoundInput }) =>
      (id ? put<{ data: Round }>(`/recruiter/rounds/${id}`, input) : post<{ data: Round }>(`/recruiter/jobs/${jobId}/rounds`, input)).then(
        (r) => r.data,
      ),
    onSuccess: invalidate,
  })
}

export function useDeleteRound() {
  const invalidate = useInvalidate()
  return useMutation({ mutationFn: (id: number) => del(`/recruiter/rounds/${id}`), onSuccess: invalidate })
}

export function useReorderRounds(jobId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (ids: number[]) => put<{ data: Round[] }>(`/recruiter/jobs/${jobId}/rounds/order`, { ids }).then((r) => r.data),
    onSuccess: invalidate,
  })
}

// --- Hiring team: invitations and results ---

export function useApplicantAssessments(applicationId: number) {
  return useQuery({
    queryKey: [...KEY, 'applicant', applicationId],
    queryFn: () => api<{ data: ApplicantAssessments }>(`/recruiter/applications/${applicationId}/assessments`).then((r) => r.data),
    enabled: Number.isFinite(applicationId),
    // A candidate may be taking one right now: keep the status current.
    refetchInterval: (q) => (q.state.data?.attempts.some((a) => a.status === 'in_progress') ? 15_000 : false),
  })
}

export function useInvite(applicationId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (input: { round_id: number; days: number; extra_minutes: number; monitored: boolean; camera: boolean; retest_reason?: string }) =>
      post<{ data: AttemptReview }>(`/recruiter/applications/${applicationId}/assessments`, input).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useCancelInvite() {
  const invalidate = useInvalidate()
  return useMutation({ mutationFn: (attemptId: number) => del(`/recruiter/assessments/${attemptId}`), onSuccess: invalidate })
}

export function useAttemptReview(id: number) {
  return useQuery({
    queryKey: [...KEY, 'review', id],
    queryFn: () => api<{ data: AttemptReview }>(`/recruiter/assessments/${id}`).then((r) => r.data),
    enabled: Number.isFinite(id),
    refetchInterval: (q) => (q.state.data?.status === 'in_progress' ? 15_000 : false),
  })
}

export function useMarkAnswer(attemptId: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ position, marks }: { position: number; marks: number }) =>
      put<{ data: AttemptReview }>(`/recruiter/assessments/${attemptId}/answers/${position}/marks`, { marks }).then((r) => r.data),
    onSuccess: (review) => {
      qc.setQueryData([...KEY, 'review', attemptId], review)
      qc.invalidateQueries({ queryKey: [...KEY, 'applicant'] })
    },
  })
}

// --- Candidate ---

export function useMyAssessments() {
  return useQuery({
    queryKey: [...KEY, 'mine'],
    queryFn: () => api<{ data: Attempt[] }>('/assessments').then((r) => r.data),
  })
}

/** One attempt, with the server's clock offset (used by the timer). */
export function useMyAssessment(id: number) {
  return useQuery({
    queryKey: [...KEY, 'mine', id],
    queryFn: async () => {
      const r = await api<WithServerTime<Attempt>>(`/assessments/${id}`)
      return { attempt: r.data, offset: clockOffset(r.meta.server_now) }
    },
    enabled: Number.isFinite(id),
  })
}

export function useStartAssessment(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => {
      const r = await post<WithServerTime<Attempt>>(`/assessments/${id}/start`)
      return { attempt: r.data, offset: clockOffset(r.meta.server_now) }
    },
    onSuccess: (result) => {
      qc.setQueryData([...KEY, 'mine', id], result)
      qc.invalidateQueries({ queryKey: [...KEY, 'mine'], exact: true })
    },
  })
}

/** `window` says which window is answering; a monitored attempt accepts answers from one only. */
export const saveAnswer = (attemptId: number, position: number, value: AnswerValue, window?: string) =>
  put<WithServerTime<{ position: number; saved_at: string | null }>>(`/assessments/${attemptId}/answers/${position}`, { ...value, window })

/** In a one-at-a-time round: leaves this question for the next one. The reply holds the new question. */
export function useNextQuestion(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ position, window }: { position: number; window?: string }) => {
      const r = await post<WithServerTime<Attempt>>(`/assessments/${id}/next`, { position, window })
      return { attempt: r.data, offset: clockOffset(r.meta.server_now) }
    },
    onSuccess: (result) => qc.setQueryData([...KEY, 'mine', id], result),
    // Already moved on, for example in another tab: show where the attempt is now.
    onError: () => qc.invalidateQueries({ queryKey: [...KEY, 'mine', id] }),
  })
}

export const openAssessment = (attemptId: number, window: string) => post<void>(`/assessments/${attemptId}/open`, { window })

/** `keepalive` lets the request finish while the page is closing. */
export const sendMonitoring = (attemptId: number, window: string, events: object[], keepalive = false) =>
  api<void>(`/assessments/${attemptId}/events`, { method: 'POST', body: JSON.stringify({ window, events }), keepalive })

export function useSubmitAssessment(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => {
      const r = await post<WithServerTime<Attempt>>(`/assessments/${id}/submit`)
      return { attempt: r.data, offset: clockOffset(r.meta.server_now) }
    },
    onSuccess: (result) => {
      qc.setQueryData([...KEY, 'mine', id], result)
      qc.invalidateQueries({ queryKey: [...KEY, 'mine'], exact: true })
      qc.invalidateQueries({ queryKey: ['applications'] })
    },
  })
}
