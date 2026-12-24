import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, del, post, type Paginated } from '../../lib/api'
import type { Evidence } from '../resumes/hooks'

export type AnalysisStatus = 'queued' | 'running' | 'completed' | 'failed'
export type FindingStatus = 'matched' | 'weak' | 'missing' | 'unclear'
export type Signal = 'required_skills' | 'preferred_skills' | 'relevant_experience' | 'education'

export interface BreakdownItem {
  signal: Signal
  label: string
  weight: number
  applied_weight: number
  included: boolean
  value: number | null
  points: number
  max_points: number
  detail: string
}

export interface Finding {
  skill: string
  requirement: 'required' | 'preferred'
  status: FindingStatus
  recognized: boolean
  via: string | null
  alternatives: string[]
  evidence: Evidence[]
  note: string | null
}

export interface RelevancePair {
  responsibility: string
  resume_line: string
  section: string
  similarity: number
}

export interface Analysis {
  id: number
  status: AnalysisStatus
  /** An estimate from 0 to 100, or null when nothing could be compared. Never a pass or fail. */
  score: number | null
  score_label: string
  error_message: string | null
  /** id is null for the estimate sent with an application: it was made from a frozen copy. */
  resume: { id: number | null; filename: string }
  job: { id: number; title: string; is_personal?: boolean }
  breakdown: BreakdownItem[]
  notes: string[]
  relevance_pairs: RelevancePair[]
  versions: { score: string | null; taxonomy: string | null; parser: string | null }
  findings?: Finding[]
  created_at: string | null
  completed_at: string | null
}

export const isWorking = (a: Pick<Analysis, 'status'>) => a.status === 'queued' || a.status === 'running'

const KEY = ['analyses'] as const

export function useAnalyses(params: { page?: number; job_id?: number; resume_id?: number } = {}) {
  const qs = new URLSearchParams(
    Object.entries(params)
      .filter(([, v]) => v !== undefined)
      .map(([k, v]) => [k, String(v)]),
  ).toString()
  return useQuery({
    queryKey: [...KEY, 'list', params],
    queryFn: () => api<Paginated<Analysis>>(`/analyses${qs ? `?${qs}` : ''}`),
    placeholderData: keepPreviousData,
    refetchInterval: (q) => (q.state.data?.data.some(isWorking) ? 2000 : false),
  })
}

/** Polls every 1.2 s while the analysis is queued or running. */
export function useAnalysis(id: number) {
  return useQuery({
    queryKey: [...KEY, 'one', id],
    queryFn: () => api<{ data: Analysis }>(`/analyses/${id}`).then((r) => r.data),
    enabled: Number.isFinite(id),
    refetchInterval: (q) => (q.state.data && isWorking(q.state.data) ? 1200 : false),
  })
}

export function useStartAnalysis() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: { resume_id: number; job_id: number }) =>
      post<{ data: Analysis }>('/analyses', input).then((r) => r.data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: KEY })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
    },
  })
}

export function useDeleteAnalysis() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (id: number) => del(`/analyses/${id}`),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: KEY })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
    },
  })
}
