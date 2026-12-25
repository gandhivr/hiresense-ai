import { describe, expect, it } from 'vitest'
import { deletionSummary } from './describe'
import { verifyLinkFrom, verifyPath, type Holdings } from './hooks'

const base = { can_delete: true, blocked_reason: null, activity_retention_days: 180 }

describe('deletionSummary', () => {
  it('lists everything a job seeker loses, including what hiring teams received', () => {
    const h: Holdings = { ...base, role: 'candidate', resumes: 2, analyses: 1, applications: 1, job_targets: 0, ai_writing: 3 }
    const { goes, stays } = deletionSummary(h)
    expect(goes).toEqual([
      'Your account: name, email and password',
      '2 resumes, with the files and the skills read from them',
      '1 analysis',
      '3 pieces of AI writing',
      '1 application, including the copy of your resume each hiring team received and their notes on it',
    ])
    expect(stays).toEqual([
      'The activity log keeps what happened and when (never content) for up to 180 days, no longer linked to an account.',
    ])
  })

  it('moves a recruiter’s jobs to a colleague when there is one', () => {
    const h: Holdings = { ...base, role: 'recruiter', organization: 'Demo Hiring Co', colleagues: 2, jobs: 1, organization_jobs: 4, applications: 0, notes: 3 }
    const { goes, stays } = deletionSummary(h)
    expect(goes).toEqual(['Your account: name, email and password'])
    expect(stays.slice(0, 2)).toEqual([
      'Demo Hiring Co stays. Your 1 job moves to a colleague, with its applicants.',
      'The 3 notes you wrote stay with the applications, without your name.',
    ])
  })

  it('takes the organization along when the recruiter is its last member', () => {
    const h: Holdings = { ...base, role: 'recruiter', organization: 'Solo Hiring Co', colleagues: 0, jobs: 2, organization_jobs: 2, applications: 5, notes: 0 }
    expect(deletionSummary(h).goes).toEqual([
      'Your account: name, email and password',
      'Solo Hiring Co, the organization you’re the last member of',
      'its 2 jobs',
      'the 5 applications sent to those jobs, with the resume copies. Candidates keep their own accounts.',
    ])
  })

  it('names assessments and the question bank when they go too', () => {
    const candidate: Holdings = { ...base, role: 'candidate', applications: 1, assessments: 2 }
    expect(deletionSummary(candidate).goes).toContain('2 assessments from hiring teams, with your answers and their marks')

    const recruiter: Holdings = { ...base, role: 'recruiter', organization: 'Solo Hiring Co', colleagues: 0, jobs: 0, organization_jobs: 0, questions: 19 }
    expect(deletionSummary(recruiter).goes).toContain('its question bank of 19 assessment questions')

    // With a colleague, the bank stays with the organization and isn't mentioned.
    const shared: Holdings = { ...recruiter, colleagues: 1, questions: 0 }
    expect(deletionSummary(shared).goes.join(' ')).not.toContain('question bank')
  })
})

describe('email confirmation links', () => {
  const good = new URLSearchParams({ id: '12', hash: 'a'.repeat(40), expires: '1767000000', signature: 'f'.repeat(64) })

  it('maps the link to the signed API path, keeping expires before signature', () => {
    const link = verifyLinkFrom(good)
    expect(link).not.toBeNull()
    expect(verifyPath(link!)).toBe(`/auth/email/verify/12/${'a'.repeat(40)}?expires=1767000000&signature=${'f'.repeat(64)}`)
  })

  it('refuses a link with a part missing or malformed', () => {
    for (const broken of ['id', 'hash', 'expires', 'signature']) {
      const params = new URLSearchParams(good)
      params.delete(broken)
      expect(verifyLinkFrom(params)).toBeNull()
    }
    expect(verifyLinkFrom(new URLSearchParams({ ...Object.fromEntries(good), id: '12/../1' }))).toBeNull()
  })
})
