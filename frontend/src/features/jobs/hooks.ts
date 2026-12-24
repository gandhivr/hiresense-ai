import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, del, post, put, type Paginated } from '../../lib/api'
import type { Job, JobInput, JobStatus } from './types'

const keys = {
  all: ['jobs'] as const,
  published: (q: string, page: number) => ['jobs', 'published', q, page] as const,
  recruiter: (status: JobStatus | '', page: number) => ['jobs', 'recruiter', status, page] as const,
  one: (id: number) => ['jobs', 'one', id] as const,
  targets: ['jobs', 'targets'] as const,
}

const qs = (params: Record<string, string | number>) =>
  new URLSearchParams(
    Object.entries(params)
      .filter(([, v]) => v !== '' && v !== undefined)
      .map(([k, v]) => [k, String(v)]),
  ).toString()

export function usePublishedJobs(q: string, page: number) {
  return useQuery({
    queryKey: keys.published(q, page),
    queryFn: () => api<Paginated<Job>>(`/jobs?${qs({ q, page })}`),
    placeholderData: keepPreviousData,
  })
}

export function useRecruiterJobs(status: JobStatus | '', page: number) {
  return useQuery({
    queryKey: keys.recruiter(status, page),
    queryFn: () => api<Paginated<Job>>(`/recruiter/jobs?${qs({ status, page })}`),
    placeholderData: keepPreviousData,
  })
}

export function useJob(id: number) {
  return useQuery({
    queryKey: keys.one(id),
    queryFn: () => api<{ data: Job }>(`/jobs/${id}`).then((r) => r.data),
    enabled: Number.isFinite(id),
  })
}

export function useJobTargets() {
  return useQuery({
    queryKey: keys.targets,
    queryFn: () => api<{ data: Job[] }>('/job-targets').then((r) => r.data),
  })
}

/** After any job change, refetch every job list and the dashboards' counts. */
function useInvalidateJobs() {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: keys.all })
    qc.invalidateQueries({ queryKey: ['dashboard'] })
  }
}

export function useSaveJob(id?: number) {
  const invalidate = useInvalidateJobs()
  return useMutation({
    mutationFn: (input: JobInput) =>
      (id ? put<{ data: Job }>(`/jobs/${id}`, input) : post<{ data: Job }>('/jobs', input)).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useJobAction() {
  const invalidate = useInvalidateJobs()
  return useMutation({
    mutationFn: ({ id, action }: { id: number; action: 'publish' | 'close' | 'delete' }) =>
      action === 'delete' ? del(`/jobs/${id}`) : post(`/jobs/${id}/${action}`),
    onSuccess: invalidate,
  })
}

export function useCreateTarget() {
  const invalidate = useInvalidateJobs()
  return useMutation({
    mutationFn: (input: JobInput) => post<{ data: Job }>('/job-targets', input).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useDeleteTarget() {
  const invalidate = useInvalidateJobs()
  return useMutation({
    mutationFn: (id: number) => del(`/job-targets/${id}`),
    onSuccess: invalidate,
  })
}

export function useSkillSuggestions(q: string) {
  const term = q.trim()
  return useQuery({
    queryKey: ['skills', term.toLowerCase()],
    queryFn: () =>
      api<{ data: { id: number; name: string; category: string }[] }>(`/skills?${qs({ q: term })}`).then((r) => r.data),
    enabled: term.length >= 1,
    staleTime: 10 * 60 * 1000,
  })
}
