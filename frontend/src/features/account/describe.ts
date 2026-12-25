import type { Holdings } from './hooks'

const count = (n: number | undefined, one: string, many = `${one}s`) => `${n ?? 0} ${(n ?? 0) === 1 ? one : many}`

/**
 * What deleting the account removes and what stays, as sentences, from the server's counts.
 * The rules are the backend's DeleteAccount; keep the two in step.
 */
export function deletionSummary(h: Holdings): { goes: string[]; stays: string[] } {
  const goes: string[] = []
  const stays: string[] = []

  goes.push('Your account: name, email and password')

  // Only what there is: an empty account doesn't list "0 resumes".
  if (h.role === 'candidate') {
    if (h.resumes) goes.push(`${count(h.resumes, 'resume')}, with the files and the skills read from them`)
    if (h.analyses) goes.push(count(h.analyses, 'analysis', 'analyses'))
    if (h.job_targets) goes.push(count(h.job_targets, 'saved job description'))
    if (h.ai_writing) goes.push(`${count(h.ai_writing, 'piece')} of AI writing`)
    if (h.applications) {
      goes.push(
        `${count(h.applications, 'application')}, including the copy of your resume each hiring team received and their notes on it`,
      )
    }
    if (h.assessments) goes.push(`${count(h.assessments, 'assessment')} from hiring teams, with your answers and their marks`)
  }

  if (h.role === 'recruiter') {
    if (h.colleagues) {
      stays.push(
        `${h.organization ?? 'Your organization'} stays. Your ${count(h.jobs, 'job')} ${h.jobs === 1 ? 'moves' : 'move'} to a colleague, with ${h.jobs === 1 ? 'its' : 'their'} applicants.`,
      )
    } else if (h.organization) {
      goes.push(`${h.organization}, the organization you’re the last member of`)
      if (h.organization_jobs) goes.push(`its ${count(h.organization_jobs, 'job')}`)
      if (h.applications) {
        goes.push(`the ${count(h.applications, 'application')} sent to those jobs, with the resume copies. Candidates keep their own accounts.`)
      }
      if (h.questions) goes.push(`its question bank of ${count(h.questions, 'assessment question')}`)
    }
    if (h.notes) stays.push(`The ${count(h.notes, 'note')} you wrote stay with the applications, without your name.`)
  }

  if (h.role === 'admin') {
    stays.push(`${count(h.other_admins, 'other admin')} will look after the site.`)
  }

  stays.push(
    `The activity log keeps what happened and when (never content) for up to ${h.activity_retention_days} days, no longer linked to an account.`,
  )

  return { goes, stays }
}
