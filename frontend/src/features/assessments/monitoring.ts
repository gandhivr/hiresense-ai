import type { MonitoringFact, MonitoringType } from './hooks'

/** Shorter trips away than this are noise: a notification, a slip of the hand. */
export const MIN_AWAY_MS = 1000

/** Characters added by a single input, from which it's no longer ordinary typing or word completion. */
export const SUDDEN_CHARACTERS = 60

/** How many characters one input added, when that's more than typing does; otherwise null. */
export function suddenText(before: string, after: string): number | null {
  const added = after.length - before.length
  return added >= SUDDEN_CHARACTERS ? added : null
}

/** Pasting is blocked, except moving text within their own answers. */
export const isOwnText = (pasted: string, lastCopied: string | null) => {
  const clean = (s: string) => s.replace(/\r\n/g, '\n')
  return lastCopied !== null && clean(pasted) === clean(lastCopied)
}

export interface FactCount {
  type: MonitoringType
  label: string
  count: number
  /** Time away in total, for the facts that have one. */
  seconds: number
}

/** One line per kind of fact, most frequent first. */
export function countFacts(events: MonitoringFact[]): FactCount[] {
  const counts = new Map<MonitoringType, FactCount>()
  for (const e of events) {
    const c = counts.get(e.type) ?? { type: e.type, label: e.label, count: 0, seconds: 0 }
    c.count += 1
    c.seconds += e.seconds ?? 0
    counts.set(e.type, c)
  }
  return [...counts.values()].sort((a, b) => b.count - a.count)
}

/** Reads and removes this tab's window id, so a duplicated tab doesn't inherit it (it goes back when the page unloads). */
const windows = new Map<number, string>()

export function windowId(attemptId: number): string {
  const known = windows.get(attemptId)
  if (known) return known
  const key = `hs-assessment-window-${attemptId}`
  let id: string | null = null
  try {
    id = sessionStorage.getItem(key)
    sessionStorage.removeItem(key)
  } catch {
    // No storage: a reload then counts as another window.
  }
  // Not crypto.randomUUID(): it's missing on plain-HTTP addresses.
  id ??= Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('')
  windows.set(attemptId, id)
  const keep = id
  window.addEventListener('pagehide', () => {
    try {
      sessionStorage.setItem(key, keep)
    } catch {
      // As above.
    }
  })
  // Restored from the browser's back/forward cache: this page is the running one again.
  window.addEventListener('pageshow', (e) => {
    if (!e.persisted) return
    try {
      sessionStorage.removeItem(key)
    } catch {
      // As above.
    }
  })
  return id
}
