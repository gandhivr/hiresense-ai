import { afterEach, describe, expect, it, vi } from 'vitest'
import { homeFor } from '../auth/types'
import { api, ApiError } from './api'
import { clearSignOutReason, peekSignOutReason, rememberSignOutReason, signOutReasonFor } from './session'

const respond = (status: number, body: unknown) =>
  vi.fn(async () => new Response(body === undefined ? null : JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }))

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('api()', () => {
  it('returns the JSON body on success and calls the versioned path', async () => {
    const fetch = respond(200, { data: { id: 1 } })
    vi.stubGlobal('fetch', fetch)

    await expect(api('/me')).resolves.toEqual({ data: { id: 1 } })
    expect(fetch).toHaveBeenCalledWith('/api/v1/me', expect.objectContaining({ credentials: 'include' }))
  })

  it('keeps Laravel’s validation errors per field', async () => {
    vi.stubGlobal('fetch', respond(422, { message: 'Invalid', errors: { 'required_skills.2': ['This skill is listed twice.'], title: ['Required'] } }))

    const error = await api('/jobs').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).status).toBe(422)
    expect((error as ApiError).messagesFor('required_skills')).toEqual(['This skill is listed twice.'])
    expect((error as ApiError).messagesFor('location')).toEqual([])
  })

  it('shows the server’s own words for a rate limit, with a fallback', async () => {
    vi.stubGlobal('fetch', respond(429, { message: 'Too many requests. Wait 3 minutes, then try again.' }))
    await expect(api('/analyses')).rejects.toThrow('Wait 3 minutes')

    vi.stubGlobal('fetch', respond(429, {}))
    await expect(api('/analyses')).rejects.toThrow('Too many attempts. Please wait a minute and try again.')
  })

  it('reports a signed-out request as a 401', async () => {
    vi.stubGlobal('fetch', respond(401, { message: 'This account is suspended.' }))
    const error = (await api('/me').catch((e: unknown) => e)) as ApiError
    expect(error.status).toBe(401)
    expect(error.message).toBe('This account is suspended.')
  })
})

describe('sign-out reasons', () => {
  it('explains a suspension differently from an expired session', () => {
    expect(signOutReasonFor('This account is suspended.')).toMatch(/suspended/)
    expect(signOutReasonFor('Unauthenticated.')).toBe('Your session ended. Sign in again to carry on.')
  })

  it('is kept for this tab until the sign-in page has shown it', () => {
    rememberSignOutReason('Your session ended.')
    expect(peekSignOutReason()).toBe('Your session ended.')
    clearSignOutReason()
    expect(peekSignOutReason()).toBeNull()
  })
})

describe('homeFor', () => {
  it('sends each role to its own area', () => {
    expect(homeFor('candidate')).toBe('/candidate')
    expect(homeFor('recruiter')).toBe('/recruiter')
    expect(homeFor('admin')).toBe('/admin')
  })
})
