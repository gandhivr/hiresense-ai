import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, patch, post, type Paginated } from '../../lib/api'
import type { AiGeneration } from '../ai/hooks'
import { isWorking, type Analysis, type AnalysisStatus } from '../analyses/hooks'

export type Stage = 'applied' | 'reviewing' | 'interview' | 'offer' | 'rejected' | 'withdrawn'

/** The forward path; rejected and withdrawn end it early. */
export const PIPELINE: Stage[] = ['applied', 'reviewing', 'interview', 'offer']
/** Stages a recruiter can set (withdrawing is the candidate's). */
export const RECRUITER_STAGES: Stage[] = ['applied', 'reviewing', 'interview', 'offer', 'rejected']

export type Viewer = 'candidate' | 'team'

const LABEL: Record<Stage, string> = {
  applied: 'Applied',
  reviewing: 'In review',
  interview: 'Interview',
  offer: 'Offer',
  rejected: 'Not selected',
  withdrawn: 'Withdrawn',
}

/** Same stages, worded for the person they're about. */
const CANDIDATE_LABEL: Record<Stage, string> = { ...LABEL, rejected: 'Not moving forward' }

export const stageLabel = (stage: Stage, viewer: Viewer) => (viewer === 'candidate' ? CANDIDATE_LABEL : LABEL)[stage]

export interface TimelineEntry {
  from: Stage | null
  to: Stage
  at: string | null
  /** Hiring team view only: "candidate", or the team member's name. */
  by?: string
}

export interface ApplicationResume {
  filename: string
  file_size: number
  file_url: string
}

/** An application as the candidate who sent it sees it. */
export interface MyApplication {
  id: number
  stage: Stage
  can_withdraw: boolean
  applied_at: string | null
  stage_changed_at: string | null
  job?: { id: number; title: string; status: string; organization: string | null }
  resume: ApplicationResume
  analysis?: Analysis | null
  timeline?: TimelineEntry[]
  /** Detail view only: assessment invitations from the hiring team. Never marks. */
  assessments?: {
    id: number
    status: 'invited' | 'expired' | 'in_progress' | 'submitted'
    title: string
    type_label: string
    minutes: number
    available_until: string | null
    submitted_at: string | null
  }[]
}

export interface Coverage {
  total: number
  evidenced: number
  listed: number
  not_found: number
}

export interface Note {
  id: number
  body: string
  author: { id: number; name: string } | null
  is_mine: boolean
  created_at: string | null
}

/** An application as the hiring team sees it. */
export interface Applicant {
  id: number
  stage: Stage
  can_change_stage: boolean
  applied_at: string | null
  stage_changed_at: string | null
  candidate?: { id: number; name: string; email: string }
  job?: { id: number; title: string; status: string }
  resume: ApplicationResume
  /** Lists: the estimate summarised as skill coverage. Deliberately no score. */
  summary?: { status: AnalysisStatus; coverage: { required: Coverage; preferred: Coverage } | null } | null
  /** Detail view only. */
  analysis?: Analysis | null
  /** Detail view only: the latest AI-written summary of the evidence, if any. */
  ai_summary?: AiGeneration | null
  notes?: Note[]
  timeline?: TimelineEntry[]
}

export interface ApplicantList extends Paginated<Applicant> {
  meta: Paginated<Applicant>['meta'] & { stage_counts: Record<Stage, number> }
}

const KEY = ['applications'] as const

/** After any change, refetch applications, applicant lists, the job page and dashboards. */
function useInvalidate() {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: KEY })
    qc.invalidateQueries({ queryKey: ['jobs'] })
    qc.invalidateQueries({ queryKey: ['dashboard'] })
  }
}

// --- Candidate ---

export function useMyApplications(page = 1) {
  return useQuery({
    queryKey: [...KEY, 'mine', page],
    queryFn: () => api<Paginated<MyApplication>>(`/applications?page=${page}`),
    placeholderData: keepPreviousData,
  })
}

/** Polls while the estimate is still being calculated. */
export function useMyApplication(id: number) {
  return useQuery({
    queryKey: [...KEY, 'mine', 'one', id],
    queryFn: () => api<{ data: MyApplication }>(`/applications/${id}`).then((r) => r.data),
    enabled: Number.isFinite(id),
    refetchInterval: (q) => (q.state.data?.analysis && isWorking(q.state.data.analysis) ? 1500 : false),
  })
}

export function useApply() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ jobId, resumeId }: { jobId: number; resumeId: number }) =>
      post<{ data: MyApplication }>(`/jobs/${jobId}/applications`, { resume_id: resumeId }).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useWithdraw() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (id: number) => post<{ data: MyApplication }>(`/applications/${id}/withdraw`).then((r) => r.data),
    onSuccess: invalidate,
  })
}

/** Either side: calculate an estimate again after the AI service was unavailable. */
export function useRetryEstimate() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (id: number) => post(`/applications/${id}/analysis`),
    onSuccess: invalidate,
  })
}

// --- Hiring team ---

export function useApplicants(jobId: number, params: { stage: Stage | ''; order: 'oldest' | 'newest'; page: number }) {
  const qs = new URLSearchParams(
    Object.entries(params)
      .filter(([, v]) => v !== '')
      .map(([k, v]) => [k, String(v)]),
  ).toString()
  return useQuery({
    queryKey: [...KEY, 'applicants', jobId, params],
    queryFn: () => api<ApplicantList>(`/recruiter/jobs/${jobId}/applications?${qs}`),
    enabled: Number.isFinite(jobId),
    placeholderData: keepPreviousData,
    refetchInterval: (q) =>
      q.state.data?.data.some((a) => a.summary && (a.summary.status === 'queued' || a.summary.status === 'running')) ? 2500 : false,
  })
}

export function useApplicant(id: number) {
  return useQuery({
    queryKey: [...KEY, 'applicant', id],
    queryFn: () => api<{ data: Applicant }>(`/recruiter/applications/${id}`).then((r) => r.data),
    enabled: Number.isFinite(id),
    refetchInterval: (q) => (q.state.data?.analysis && isWorking(q.state.data.analysis) ? 1500 : false),
  })
}

export function useMoveStage() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ id, stage, note }: { id: number; stage: Stage; note?: string }) =>
      patch<{ data: Applicant }>(`/applications/${id}/status`, { stage, note: note || undefined }).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useAddNote() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ id, body }: { id: number; body: string }) => post<{ data: Note }>(`/applications/${id}/notes`, { body }).then((r) => r.data),
    onSuccess: invalidate,
  })
}
