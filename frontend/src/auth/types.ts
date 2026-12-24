export type Role = 'candidate' | 'recruiter' | 'admin'

export interface User {
  id: number
  name: string
  email: string
  role: Role
  organization: { id: number; name: string } | null
  /** Confirming is encouraged (a banner), never required. */
  email_verified: boolean
  created_at: string | null
}

export const homeFor = (role: Role): string =>
  role === 'recruiter' ? '/recruiter' : role === 'admin' ? '/admin' : '/candidate'
