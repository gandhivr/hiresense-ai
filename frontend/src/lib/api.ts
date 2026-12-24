// Small fetch wrapper for the Laravel API.
// Auth is a Sanctum session cookie (same origin through the Vite proxy) — no tokens in localStorage.

export class ApiError extends Error {
  status: number
  fieldErrors: Record<string, string[]>

  constructor(status: number, message: string, fieldErrors: Record<string, string[]> = {}) {
    super(message)
    this.status = status
    this.fieldErrors = fieldErrors
  }

  /** All messages for a field and its children, e.g. "required_skills" + "required_skills.2". */
  messagesFor(field: string): string[] {
    return Object.entries(this.fieldErrors)
      .filter(([key]) => key === field || key.startsWith(`${field}.`))
      .flatMap(([, messages]) => messages)
  }
}

function readCookie(name: string): string | null {
  const match = document.cookie.split('; ').find((c) => c.startsWith(`${name}=`))
  return match ? decodeURIComponent(match.split('=')[1]) : null
}

let csrfReady = false

/** Laravel sets the XSRF-TOKEN cookie; we echo it back in a header on writes. */
export async function ensureCsrf(force = false): Promise<void> {
  if (csrfReady && !force) return
  await fetch('/sanctum/csrf-cookie', { credentials: 'include' })
  csrfReady = true
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const method = (init.method ?? 'GET').toUpperCase()
  if (method !== 'GET') await ensureCsrf()

  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body && !(init.body instanceof FormData)) headers.set('Content-Type', 'application/json')
  const xsrf = readCookie('XSRF-TOKEN')
  if (xsrf) headers.set('X-XSRF-TOKEN', xsrf)

  const res = await fetch(`/api/v1${path}`, { ...init, headers, credentials: 'include' })

  if (res.status === 204) return undefined as T
  const body = await res.json().catch(() => ({}))

  if (!res.ok) {
    if (res.status === 419) csrfReady = false // token expired; next write fetches a fresh one
    // The API words its own 429s ("Wait 3 minutes, then try again."); this is the fallback.
    const message =
      body.message ?? (res.status === 429 ? 'Too many attempts. Please wait a minute and try again.' : `Request failed (${res.status})`)
    throw new ApiError(res.status, message, body.errors ?? {})
  }
  return body as T
}

const json = (method: string) => <T>(path: string, data?: unknown) =>
  api<T>(path, { method, body: data === undefined ? undefined : JSON.stringify(data) })

export const post = json('POST')
export const put = json('PUT')
export const patch = json('PATCH')
export const del = <T = void>(path: string) => api<T>(path, { method: 'DELETE' })

/** Multipart upload (browser sets the boundary header itself). */
export const upload = <T>(path: string, file: File, field = 'file') => {
  const form = new FormData()
  form.append(field, file)
  return api<T>(path, { method: 'POST', body: form })
}

/** Laravel paginated resource collection. */
export interface Paginated<T> {
  data: T[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}
