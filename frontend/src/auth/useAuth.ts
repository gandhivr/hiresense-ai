import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError, post } from '../lib/api'
import { rememberSignOutReason, signOutReasonFor, SUSPENDED_MESSAGE } from '../lib/session'
import type { Role, User } from './types'

const ME = ['me'] as const

/** Current user, or null when signed out. */
export function useMe() {
  return useQuery({
    queryKey: ME,
    queryFn: async (): Promise<User | null> => {
      try {
        const res = await api<{ data: User }>('/me')
        return res.data
      } catch (e) {
        if (e instanceof ApiError && e.status === 401) {
          // On a fresh page load this is the only reply that can say the account was suspended:
          // the server ends the session as it answers. A plain "not signed in" says nothing.
          if (e.message === SUSPENDED_MESSAGE) rememberSignOutReason(signOutReasonFor(e.message))
          return null
        }
        throw e
      }
    },
    staleTime: 5 * 60 * 1000,
    retry: false,
  })
}

export interface LoginInput {
  email: string
  password: string
}

export interface RegisterInput {
  name: string
  email: string
  password: string
  password_confirmation: string
  role: Exclude<Role, 'admin'>
  organization_name?: string
}

export function useLogin() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: LoginInput) => post<{ data: User }>('/auth/login', input),
    onSuccess: (res) => qc.setQueryData(ME, res.data),
  })
}

export function useRegister() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: RegisterInput) => post<{ data: User }>('/auth/register', input),
    onSuccess: (res) => qc.setQueryData(ME, res.data),
  })
}

export function useLogout() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: () => post<void>('/auth/logout'),
    onSuccess: () => {
      qc.clear()
      qc.setQueryData(ME, null)
    },
  })
}
