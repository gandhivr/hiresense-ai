import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { clearSignOutReason, peekSignOutReason } from '../lib/session'
import { useMe } from './useAuth'

const respond = (status: number, body: unknown) =>
  vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }))

function renderMe() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>
  return renderHook(() => useMe(), { wrapper })
}

afterEach(() => {
  vi.unstubAllGlobals()
  clearSignOutReason()
})

describe('useMe on a fresh page load', () => {
  it('treats a suspended account as signed out and keeps the reason for the sign-in page', async () => {
    vi.stubGlobal('fetch', respond(401, { message: 'This account is suspended.' }))
    const { result } = renderMe()

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(result.current.data).toBeNull()
    expect(peekSignOutReason()).toMatch(/has been suspended/)
  })

  it('says nothing to a visitor who simply isn’t signed in', async () => {
    vi.stubGlobal('fetch', respond(401, { message: 'Unauthenticated.' }))
    const { result } = renderMe()

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(result.current.data).toBeNull()
    expect(peekSignOutReason()).toBeNull()
  })
})
