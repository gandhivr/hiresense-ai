// Why the browser was sent back to the sign-in page, so the page can say so once.
// sessionStorage: it stays in this tab only and is gone when the tab closes.

const KEY = 'hiresense.signedOutReason'

export function rememberSignOutReason(reason: string): void {
  try {
    sessionStorage.setItem(KEY, reason)
  } catch {
    // storage blocked (private mode): the page simply shows no reason
  }
}

export function peekSignOutReason(): string | null {
  try {
    return sessionStorage.getItem(KEY)
  } catch {
    return null
  }
}

export function clearSignOutReason(): void {
  try {
    sessionStorage.removeItem(KEY)
  } catch {
    // nothing to clear
  }
}

/** The API's 401 message for a suspended account. It only comes back to a live session. */
export const SUSPENDED_MESSAGE = 'This account is suspended.'

/** A 401's message, as a sentence for someone who was signed in a moment ago. */
export const signOutReasonFor = (message: string) =>
  message === SUSPENDED_MESSAGE
    ? 'This account has been suspended, so you were signed out. Contact the site’s admin if you think this is a mistake.'
    : 'Your session ended. Sign in again to carry on.'
