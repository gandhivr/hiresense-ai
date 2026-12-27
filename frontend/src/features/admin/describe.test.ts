import { describe, expect, it } from 'vitest'
import { actorLabel, detailChips, deviceLabel, subjectLabel } from './describe'

describe('detailChips', () => {
  it('words a stage change with the hiring team’s labels', () => {
    expect(detailChips({ from: 'applied', to: 'rejected' })).toEqual(['Applied → Not selected'])
  })

  it('explains failed sign-ins without showing what was typed', () => {
    expect(detailChips({ reason: 'wrong_password' })).toEqual(['Wrong password'])
    expect(detailChips({ reason: 'unknown_account' })).toEqual(['No account with that email'])
  })

  it('says a note’s length and that its text is not logged', () => {
    expect(detailChips({ length: 38 })).toEqual(['38 characters (text not logged)'])
  })

  it('names AI writing kinds, job titles and linked records', () => {
    expect(detailChips({ kind: 'recruiter_summary' })).toEqual(['Evidence summary'])
    expect(detailChips({ title: 'Data Engineer', job_id: 4 })).toEqual(['“Data Engineer”', 'Job #4'])
    expect(detailChips({ size_kb: 3 })).toEqual(['3 KB'])
  })

  it('says how a prepared interview question changed', () => {
    expect(detailChips({ application_id: 3, change: 'added', ai_drafted: true })).toEqual(['Application #3', 'Added', 'Drafted with AI'])
    expect(detailChips({ change: 'removed', ai_drafted: false })).toEqual(['Removed'])
  })

  it('says when a password link was not sent because it was asked for again too soon', () => {
    expect(detailChips({ reason: 'throttled' })).toEqual(['Asked again too soon; no email sent'])
  })

  it('copes with an empty or unknown set of properties', () => {
    expect(detailChips({})).toEqual([])
    expect(detailChips({ reason: 'something_new' })).toEqual(['something_new'])
  })
})

describe('subjectLabel', () => {
  it('names accounts and numbers everything else', () => {
    expect(subjectLabel({ type: 'user', id: 3, name: 'Kiran Demo' })).toBe('Account: Kiran Demo')
    expect(subjectLabel({ type: 'user', id: 3, name: null })).toBe('Account #3')
    expect(subjectLabel({ type: 'job_posting', id: 9, name: null })).toBe('Job #9')
    expect(subjectLabel(null)).toBeNull()
  })
})

describe('actorLabel', () => {
  it('tells a person, a stranger and the system apart', () => {
    expect(actorLabel({ actor: { id: 1, name: 'Ravi Demo', role: 'recruiter' }, action: 'job.created', actor_role: 'recruiter' })).toBe('Ravi Demo')
    expect(actorLabel({ actor: null, action: 'auth.login_failed', actor_role: null })).toBe('Someone not signed in')
    expect(actorLabel({ actor: null, action: 'resume.uploaded', actor_role: null })).toBe('System')
    expect(actorLabel({ actor: { id: 1, name: null, role: null }, action: 'job.created', actor_role: 'recruiter' })).toBe(
      'Deleted account (recruiter)',
    )
  })

  it('keeps a deleted account’s entries apart from the system’s', () => {
    // users.id is set null on delete; the role stays.
    expect(actorLabel({ actor: null, action: 'resume.uploaded', actor_role: 'candidate' })).toBe('Deleted account (candidate)')
    expect(actorLabel({ actor: null, action: 'account.deleted', actor_role: null })).toBe('The account’s owner')
    expect(actorLabel({ actor: null, action: 'auth.password_reset_requested', actor_role: null })).toBe('Someone not signed in')
  })
})

describe('assessment entries', () => {
  it('describes invitations, submissions and marking without content', () => {
    expect(detailChips({ application_id: 7, round_type: 'aptitude', days: 3, extra_minutes: 15 })).toEqual([
      'Application #7',
      'Aptitude round',
      '15 extra minutes',
    ])
    expect(detailChips({ by: 'time_up', answered: 5, questions: 8 })).toEqual(['Time ran out', '5 of 8 answered'])
    expect(detailChips({ question: 3, marks: 1.5, previous: null })).toEqual(['Question 3: 1.5 marks'])
    expect(subjectLabel({ type: 'assessment_attempt', id: 4, name: null })).toBe('Assessment #4')
  })
})

describe('deviceLabel', () => {
  it('summarises common browsers', () => {
    const edge = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36 Edg/140.0'
    const iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'
    expect(deviceLabel(edge)).toBe('Edge on Windows')
    expect(deviceLabel(iphone)).toBe('Safari on iOS')
    expect(deviceLabel('curl/8.0')).toBe('Other client')
    expect(deviceLabel(null)).toBeNull()
  })

  it('names the artisan commands that write to the log', () => {
    expect(deviceLabel('php artisan hiresense:create-admin')).toBe('Command line')
  })
})
