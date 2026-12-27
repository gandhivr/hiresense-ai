import { stageLabel, type Stage } from '../applications/hooks'
import type { AuditEntry } from './hooks'

/** Names for the log's areas, in the order the filter shows them. */
export const AREA_LABEL: Record<string, string> = {
  auth: 'Sign-in',
  account: 'Account',
  resume: 'Resumes',
  analysis: 'Analyses',
  application: 'Applications',
  job: 'Jobs',
  assessment: 'Assessments',
  ai: 'AI writing',
  admin: 'Admin',
}

const ROUND_TYPE: Record<string, string> = {
  aptitude: 'Aptitude round',
  technical: 'Technical round',
  interview: 'Interview round',
}

const REASON: Record<string, string> = {
  wrong_password: 'Wrong password',
  unknown_account: 'No account with that email',
  suspended: 'Account is suspended',
  throttled: 'Asked again too soon; no email sent',
}

/** Things done without being signed in. */
const SIGNED_OUT_ACTIONS = new Set(['auth.login_failed', 'auth.password_reset_requested'])

const AI_KIND: Record<string, string> = {
  interview_questions: 'Interview practice',
  resume_suggestions: 'Resume wording',
  recruiter_summary: 'Evidence summary',
  answer_marks: 'Suggested marks',
  assessment_summary: 'Test summary',
  interview_draft: 'Drafted interview questions',
  question_drafts: 'Drafted bank questions',
}

const SUBJECT: Record<string, string> = {
  user: 'Account',
  resume: 'Resume',
  application: 'Application',
  job_posting: 'Job',
  analysis_run: 'Analysis',
  ai_generation: 'AI writing',
  assessment_question: 'Question',
  assessment_round: 'Assessment round',
  assessment_attempt: 'Assessment',
  prepared_question: 'Interview question',
}

const CHANGE: Record<string, string> = { added: 'Added', edited: 'Edited', removed: 'Removed' }

const STAGES = new Set<string>(['applied', 'reviewing', 'interview', 'offer', 'rejected', 'withdrawn'])
const stage = (s: unknown) => (typeof s === 'string' && STAGES.has(s) ? stageLabel(s as Stage, 'team') : String(s))

/** What an entry was about, e.g. "Account: Kiran Demo" or "Application #12". */
export function subjectLabel(subject: AuditEntry['subject']): string | null {
  if (!subject) return null
  const kind = SUBJECT[subject.type] ?? subject.type
  if (subject.type === 'user' && subject.name) return `${kind}: ${subject.name}`
  return subject.id === null ? kind : `${kind} #${subject.id}`
}

/** Who did it: a person, a deleted account, someone who wasn't signed in, or the system. */
export function actorLabel(entry: Pick<AuditEntry, 'actor' | 'action' | 'actor_role'>): string {
  if (entry.actor) return entry.actor.name ?? `Deleted account (${entry.actor_role ?? 'unknown role'})`
  // A deleted account's entries keep the role it had (audit_logs.actor_role).
  if (entry.actor_role) return `Deleted account (${entry.actor_role})`
  // Recorded after the account was gone; the role is in the details.
  if (entry.action === 'account.deleted') return 'The account’s owner'
  return SIGNED_OUT_ACTIONS.has(entry.action) ? 'Someone not signed in' : 'System'
}

/** The entry's facts as short phrases, e.g. ["Applied → Interview"] or ["Wrong password"]. */
export function detailChips(properties: AuditEntry['properties']): string[] {
  const p = properties ?? {}
  const chips: string[] = []
  if (typeof p.reason === 'string') chips.push(REASON[p.reason] ?? p.reason)
  if (p.from !== undefined && p.to !== undefined) chips.push(`${stage(p.from)} → ${stage(p.to)}`)
  if (typeof p.title === 'string') chips.push(`“${p.title}”`)
  if (typeof p.kind === 'string') chips.push(AI_KIND[p.kind] ?? p.kind)
  if (typeof p.role === 'string') chips.push(p.role.charAt(0).toUpperCase() + p.role.slice(1))
  if (typeof p.length === 'number') chips.push(`${p.length} characters (text not logged)`)
  if (typeof p.size_kb === 'number') chips.push(`${p.size_kb} KB`)
  if (typeof p.job_id === 'number') chips.push(`Job #${p.job_id}`)
  if (typeof p.resume_id === 'number') chips.push(`Resume #${p.resume_id}`)
  if (typeof p.application_id === 'number') chips.push(`Application #${p.application_id}`)
  if (typeof p.round_type === 'string') chips.push(ROUND_TYPE[p.round_type] ?? p.round_type)
  if (p.by === 'time_up') chips.push('Time ran out')
  if (typeof p.answered === 'number' && typeof p.questions === 'number') chips.push(`${p.answered} of ${p.questions} answered`)
  if (typeof p.question === 'number' && typeof p.marks === 'number') chips.push(`Question ${p.question}: ${p.marks} marks`)
  if (typeof p.extra_minutes === 'number' && p.extra_minutes > 0) chips.push(`${p.extra_minutes} extra minutes`)
  if (typeof p.change === 'string') chips.push(CHANGE[p.change] ?? p.change)
  if (p.ai_drafted === true) chips.push('Drafted with AI')
  if (typeof p.samples === 'number') chips.push(`${p.samples} sample questions`)
  return chips
}

/** "Edge on Windows"-style summary of a user agent, enough to tell devices apart. */
export function deviceLabel(userAgent: string | null): string | null {
  if (!userAgent) return null
  if (userAgent.startsWith('php artisan ')) return 'Command line' // hiresense:create-admin, hiresense:demo-data
  const browser = /Edg\//.test(userAgent)
    ? 'Edge'
    : /OPR\/|Opera/.test(userAgent)
      ? 'Opera'
      : /Firefox\//.test(userAgent)
        ? 'Firefox'
        : /Chrome\//.test(userAgent)
          ? 'Chrome'
          : /Safari\//.test(userAgent)
            ? 'Safari'
            : null
  const os = /Windows/.test(userAgent)
    ? 'Windows'
    : /Android/.test(userAgent)
      ? 'Android'
      : /iPhone|iPad/.test(userAgent)
        ? 'iOS'
        : /Mac OS X/.test(userAgent)
          ? 'macOS'
          : /Linux/.test(userAgent)
            ? 'Linux'
            : null
  if (browser && os) return `${browser} on ${os}`
  return browser ?? os ?? 'Other client'
}
