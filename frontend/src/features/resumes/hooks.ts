import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, del, post, upload } from '../../lib/api'

export type ParseStatus = 'pending' | 'parsing' | 'parsed' | 'failed'
export type SectionName = 'experience' | 'projects' | 'certifications' | 'skills' | 'summary' | 'education' | 'header' | 'achievements' | 'other'

export interface Evidence {
  text: string
  section: SectionName | string
  page: number | null
}

export interface ResumeSkill {
  id: number
  name: string
  category: string | null
  source: 'extracted' | 'candidate'
  strength: 'strong' | 'weak' | null
  mentions: number
  evidence: Evidence[]
  recognized: boolean
  hidden: boolean
}

export interface ResumeSectionText {
  type: SectionName | string
  heading: string | null
  page: number | null
  text: string
}

export interface Resume {
  id: number
  original_filename: string
  file_size: number
  page_count: number | null
  parse_status: ParseStatus
  parse_error: string | null
  parsed_at: string | null
  created_at: string | null
  updated_at: string | null
  file_url: string
  skills_count?: number
  parser_version: string | null
  taxonomy_version: string | null
  education_level: 'diploma' | 'bachelor' | 'master' | 'phd' | null
  certifications: string[]
  warnings: string[]
  /** Only on GET /resumes/:id */
  skills?: ResumeSkill[]
  sections?: ResumeSectionText[]
}

export const MAX_RESUME_BYTES = 5 * 1024 * 1024
export const MAX_RESUMES = 5

export const isReading = (r: Pick<Resume, 'parse_status'>) => r.parse_status === 'pending' || r.parse_status === 'parsing'

/** Still waiting after 2 minutes: the queue worker was probably not running (or the file predates reading). */
export const isStuck = (r: Pick<Resume, 'parse_status' | 'updated_at'>) =>
  r.parse_status === 'pending' && !!r.updated_at && Date.now() - Date.parse(r.updated_at) > 120_000

/** Client-side pre-check; the server validates again (type by content, size, count). */
export function checkResumeFile(file: File): string | null {
  const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')
  if (!isPdf) return 'Only PDF resumes are accepted.'
  if (file.size > MAX_RESUME_BYTES) return 'The resume must be 5 MB or smaller.'
  return null
}

const KEY = ['resumes'] as const
const oneKey = (id: number) => ['resumes', 'one', id] as const

/** The list refreshes itself every 2 s while any resume is still being read. */
export function useResumes() {
  return useQuery({
    queryKey: [...KEY, 'list'],
    queryFn: () => api<{ data: Resume[] }>('/resumes').then((r) => r.data),
    refetchInterval: (q) => (q.state.data?.some(isReading) ? 2000 : false),
  })
}

export function useResume(id: number) {
  return useQuery({
    queryKey: oneKey(id),
    queryFn: () => api<{ data: Resume }>(`/resumes/${id}`).then((r) => r.data),
    enabled: Number.isFinite(id),
    refetchInterval: (q) => (q.state.data && isReading(q.state.data) ? 1500 : false),
  })
}

function useInvalidate() {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: KEY })
    qc.invalidateQueries({ queryKey: ['dashboard'] })
  }
}

export function useUploadResume() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (file: File) => upload<{ data: Resume }>('/resumes', file).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useReplaceResume() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: ({ id, file }: { id: number; file: File }) =>
      upload<{ data: Resume }>(`/resumes/${id}/replace`, file).then((r) => r.data),
    onSuccess: invalidate,
  })
}

export function useDeleteResume() {
  const invalidate = useInvalidate()
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (id: number) => del(`/resumes/${id}`),
    onSuccess: () => {
      invalidate()
      qc.invalidateQueries({ queryKey: ['analyses'] }) // its analyses are deleted with it
    },
  })
}

/** Read the file again after a failure. */
export function useRetryParse() {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (id: number) => post<{ data: Resume }>(`/resumes/${id}/parse`).then((r) => r.data),
    onSuccess: invalidate,
  })
}

// ------------------------------------------------------------------ skill review

export function useAddSkill(resumeId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (name: string) => post<{ data: ResumeSkill }>(`/resumes/${resumeId}/skills`, { name }).then((r) => r.data),
    onSuccess: invalidate,
  })
}

/** Show a skill change on the page as soon as the server confirms it, before the full refetch lands. */
function usePatchSkills(resumeId: number) {
  const qc = useQueryClient()
  return (change: (s: ResumeSkill) => ResumeSkill) =>
    qc.setQueryData<Resume>(oneKey(resumeId), (old) => (old?.skills ? { ...old, skills: old.skills.map(change) } : old))
}

export function useSetSkillHidden(resumeId: number) {
  const invalidate = useInvalidate()
  const patch = usePatchSkills(resumeId)
  return useMutation({
    mutationFn: ({ id, hidden }: { id: number; hidden: boolean }) =>
      api<{ data: ResumeSkill }>(`/resumes/${resumeId}/skills/${id}`, {
        method: 'PATCH',
        body: JSON.stringify({ hidden }),
      }).then((r) => r.data),
    onSuccess: (skill) => {
      patch((s) => (s.id === skill.id ? skill : s))
      invalidate()
    },
  })
}

/** Put every left-out skill back into matching. */
export function useRestoreAllSkills(resumeId: number) {
  const invalidate = useInvalidate()
  const patch = usePatchSkills(resumeId)
  return useMutation({
    mutationFn: () => post<{ restored: number }>(`/resumes/${resumeId}/skills/restore`, {}),
    onSuccess: () => {
      patch((s) => (s.hidden ? { ...s, hidden: false } : s))
      invalidate()
    },
  })
}

export function useRemoveSkill(resumeId: number) {
  const invalidate = useInvalidate()
  return useMutation({
    mutationFn: (id: number) => del(`/resumes/${resumeId}/skills/${id}`),
    onSuccess: invalidate,
  })
}

export const SECTION_LABEL: Record<string, string> = {
  experience: 'work experience',
  projects: 'projects',
  certifications: 'certifications',
  skills: 'skills list',
  summary: 'summary',
  education: 'education',
  achievements: 'achievements',
  header: 'header',
  other: 'other',
}

export const LEVEL_LABEL: Record<string, string> = {
  diploma: 'Diploma',
  bachelor: 'Bachelor’s degree',
  master: 'Master’s degree',
  phd: 'PhD',
}

export const WARNING_TEXT: Record<string, string> = {
  personal_details_removed:
    'We left out a personal-details section (things like date of birth or marital status). It is never stored or used for matching.',
  no_sections:
    'We couldn’t find section headings, so the resume was read as one block. Skills mentioned in sentences still count.',
  unreadable_characters: 'Some characters in this PDF couldn’t be read. Check that the skills below look right.',
}
