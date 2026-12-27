import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import type { Role, User } from '../../auth/types'
import { api, ApiError, patch, post, put } from '../../lib/api'

const ME = ['me'] as const
const ACCOUNT = ['account'] as const

/** What an account holds, shown before deleting it (backend DescribeHoldings). */
export interface Holdings {
  role: Role
  can_delete: boolean
  blocked_reason: string | null
  activity_retention_days: number
  // candidate
  resumes?: number
  analyses?: number
  applications?: number
  /** Candidate: assessment invitations and attempts, which go with the applications. */
  assessments?: number
  job_targets?: number
  ai_writing?: number
  // recruiter
  organization?: string | null
  colleagues?: number
  jobs?: number
  organization_jobs?: number
  /** Recruiter: the organization's question bank, counted only when it would go with the organization. */
  questions?: number
  notes?: number
  // admin
  other_admins?: number
}

export interface Site {
  privacy_contact: string | null
  activity_retention_days: number
  session_minutes: number
  /** off: no AI writing; local: a model on the server; external: a hosted provider; unknown: no answer. */
  ai_writing: 'off' | 'local' | 'external' | 'unknown'
  ai_provider: string | null
  /** Another hosted provider that writes test questions, from jobs only. */
  question_ai_provider: string | null
}

interface Message {
  message: string
}

export function useAccount() {
  return useQuery({
    queryKey: ACCOUNT,
    queryFn: () => api<{ data: { user: User; holdings: Holdings } }>('/account').then((r) => r.data),
  })
}

export function useSite() {
  return useQuery({
    queryKey: ['site'],
    queryFn: () => api<{ data: Site }>('/site').then((r) => r.data),
    staleTime: 5 * 60 * 1000,
  })
}

export function useUpdateName() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (name: string) => patch<{ data: User }>('/account', { name }),
    onSuccess: (res) => {
      qc.setQueryData(ME, res.data)
      qc.invalidateQueries({ queryKey: ACCOUNT })
    },
  })
}

export interface PasswordChange {
  current_password: string
  password: string
  password_confirmation: string
}

export function useChangePassword() {
  return useMutation({ mutationFn: (input: PasswordChange) => put<Message>('/account/password', input) })
}

export function useResendVerification() {
  return useMutation({ mutationFn: () => post<Message>('/account/email/verification-notification') })
}

/** Deletes the account. The server signs this browser out; forget everything cached about it. */
export function useDeleteAccount() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (password: string) => api<void>('/account', { method: 'DELETE', body: JSON.stringify({ password }) }),
    onSuccess: () => {
      qc.clear()
      qc.setQueryData(ME, null)
    },
  })
}

/** "Download my data": fetches the zip and hands it to the browser as a download. */
export function useDownloadData() {
  return useMutation({
    mutationFn: async () => {
      const res = await fetch('/api/v1/account/export', { credentials: 'include', headers: { Accept: 'application/zip, application/json' } })
      if (!res.ok) {
        const body = await res.json().catch(() => ({}))
        throw new ApiError(
          res.status,
          body.message ?? (res.status === 429 ? 'You’ve downloaded your data a few times already. Wait 10 minutes, then try again.' : 'The download didn’t work.'),
        )
      }
      const name = /filename="?([^";]+)"?/.exec(res.headers.get('Content-Disposition') ?? '')?.[1] ?? 'hiresense-data.zip'
      const url = URL.createObjectURL(await res.blob())
      const a = document.createElement('a')
      a.href = url
      a.download = name
      document.body.append(a)
      a.click()
      a.remove()
      // Give the browser a moment to start the download before letting go of the file.
      setTimeout(() => URL.revokeObjectURL(url), 30_000)
      return name
    },
  })
}

export function useForgotPassword() {
  return useMutation({ mutationFn: (email: string) => post<Message>('/auth/forgot-password', { email }) })
}

export interface PasswordReset {
  token: string
  email: string
  password: string
  password_confirmation: string
}

/** A new password from an email link signs the account out everywhere, this browser included. */
export function useResetPassword() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: PasswordReset) => post<Message>('/auth/reset-password', input),
    // Forget everything, so the next page asks the server afresh who (if anyone) is signed in:
    // the link may be for another account than the one signed in on this browser.
    onSuccess: () => qc.clear(),
  })
}

export interface VerifyLink {
  id: string
  hash: string
  expires: string
  signature: string
}

/** The link's parts, in the order the server signed them, or null when one is missing. */
export function verifyLinkFrom(params: URLSearchParams): VerifyLink | null {
  const link = {
    id: params.get('id') ?? '',
    hash: params.get('hash') ?? '',
    expires: params.get('expires') ?? '',
    signature: params.get('signature') ?? '',
  }
  return /^\d+$/.test(link.id) && /^[0-9a-f]{40}$/.test(link.hash) && /^\d+$/.test(link.expires) && link.signature ? link : null
}

/** The API path a confirmation link maps to. The signature covers the path and `expires`, in this order. */
export const verifyPath = (link: VerifyLink) =>
  `/auth/email/verify/${link.id}/${link.hash}?${new URLSearchParams({ expires: link.expires, signature: link.signature })}`

export function useVerifyEmail() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (link: VerifyLink) => post<Message & { data: { already_confirmed: boolean } }>(verifyPath(link)),
    // A signed-in tab (any account) learns the news on its next look; the link itself signs no one in.
    onSuccess: () => qc.invalidateQueries({ queryKey: ME }),
  })
}
