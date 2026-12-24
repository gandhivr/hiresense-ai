import type { Stage } from '../applications/hooks'

export type JobStatus = 'draft' | 'published' | 'closed' | 'private'
export type LocationType = 'onsite' | 'remote' | 'hybrid'

export interface JobSkill {
  name: string
  skill_id: number | null
  recognized: boolean
}

export interface Job {
  id: number
  title: string
  description: string
  status: JobStatus
  is_personal: boolean
  location_type: LocationType | null
  location: string | null
  experience_min_years: number | null
  organization?: { id: number; name: string } | null
  required_skills: JobSkill[]
  preferred_skills: JobSkill[]
  /** Recruiter job list only. */
  applications_count?: number
  new_applications_count?: number
  /** Candidate job page only: their own application, if they've applied. */
  my_application?: { id: number; stage: Stage; applied_at: string | null } | null
  published_at: string | null
  closed_at: string | null
  created_at: string | null
  updated_at: string | null
  can: { update: boolean; delete: boolean }
}

/** Body for POST/PUT /jobs and POST /job-targets. */
export interface JobInput {
  title: string
  description: string
  location_type: LocationType | null
  location: string | null
  experience_min_years: number | null
  required_skills: string[]
  preferred_skills: string[]
}

export const LOCATION_LABELS: Record<LocationType, string> = {
  onsite: 'On-site',
  remote: 'Remote',
  hybrid: 'Hybrid',
}
