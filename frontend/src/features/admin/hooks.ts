import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import type { Role } from '../../auth/types'
import { api, patch, type Paginated } from '../../lib/api'

export interface Check {
  ok: boolean
  message: string
}

export interface AdminOverview {
  health: {
    database: Check
    queue: Check & {
      driver: string
      pending: number | null
      oldest_pending_seconds: number | null
      failed: number
      recent_failures: { id: number; job: string; error: string; failed_at: string }[]
    }
    ai_service: Check
    ai_writing: { enabled: boolean; ready: boolean; provider: string | null; model: string | null; message: string; runs_locally: boolean }
  }
  counts: {
    users: { candidate: number; recruiter: number; admin: number; suspended: number; new_this_week: number }
    resumes: number
    jobs_published: number
    applications: number
    analyses_this_week: { completed: number; failed: number }
    ai_writing_this_week: number
  }
}

export type AccountStatus = 'active' | 'suspended'

export interface AdminUser {
  id: number
  name: string
  email: string
  role: Role
  status: AccountStatus
  organization: { id: number; name: string } | null
  email_verified: boolean
  created_at: string | null
  last_seen_at: string | null
  is_me: boolean
}

export interface AuditEntry {
  id: number
  action: string
  action_label: string
  area: string
  actor: { id: number; name: string | null; role: Role | null } | null
  actor_role: Role | null
  subject: { type: string; id: number | null; name: string | null } | null
  properties: Record<string, string | number | boolean | null>
  ip_address: string | null
  user_agent: string | null
  created_at: string
}

export interface AuditMeta {
  actions: { value: string; label: string; area: string }[]
  areas: string[]
  retention_days: number
}

export interface UserFilters {
  q: string
  role: Role | ''
  status: AccountStatus | ''
  page: number
}

export interface AuditFilters {
  area: string
  action: string
  user_id: string
  from: string
  to: string
  page: number
}

const qs = (params: object) =>
  new URLSearchParams(
    Object.entries(params)
      .filter(([, v]) => v !== '' && v !== undefined && v !== null)
      .map(([k, v]) => [k, String(v)]),
  ).toString()

export function useAdminOverview() {
  return useQuery({
    queryKey: ['admin', 'overview'],
    queryFn: () => api<{ data: AdminOverview }>('/admin/overview').then((r) => r.data),
    refetchInterval: 30_000,
  })
}

export function useAdminUsers(filters: UserFilters) {
  return useQuery({
    queryKey: ['admin', 'users', filters],
    queryFn: () => api<Paginated<AdminUser>>(`/admin/users?${qs(filters)}`),
    placeholderData: keepPreviousData,
  })
}

export function useSetAccountStatus() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, status }: { id: number; status: AccountStatus }) =>
      patch<{ data: AdminUser }>(`/admin/users/${id}`, { status }).then((r) => r.data),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['admin'] }),
  })
}

export function useAuditLog(filters: Partial<AuditFilters>) {
  return useQuery({
    queryKey: ['admin', 'audit', filters],
    queryFn: () => api<Paginated<AuditEntry> & { meta: AuditMeta }>(`/admin/audit-logs?${qs(filters)}`),
    placeholderData: keepPreviousData,
  })
}
