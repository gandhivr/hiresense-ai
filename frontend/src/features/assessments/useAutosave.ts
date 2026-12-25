import { useCallback, useEffect, useRef, useState } from 'react'
import { ApiError } from '../../lib/api'
import { saveAnswer, type AnswerValue } from './hooks'

export type SaveState = 'pending' | 'saving' | 'saved' | 'error'

const TEXT_DELAY = 800
const RETRY_DELAY = 4000

/**
 * Saves answers as they're given: choices at once, typing after a short pause. Saves for one
 * question go one at a time, so an older value never lands after a newer one, and a failed save
 * (a network blip, a rate limit) is tried again until it goes through or the attempt closes.
 *
 * `onClosed` is called when the server says the attempt no longer takes answers (time is up, or
 * it was submitted in another tab). In a monitored attempt, `windowId` names this window, and
 * `onMoved` is called when another one has taken over: nothing more is saved from here.
 */
export function useAutosave(attemptId: number, onClosed: (message: string) => void, windowId?: string, onMoved?: () => void) {
  const pending = useRef(new Map<number, AnswerValue>())
  const timers = useRef(new Map<number, number>())
  const inFlight = useRef(new Map<number, Promise<void>>())
  const closed = useRef(false)
  const [states, setStates] = useState<Record<number, SaveState>>({})
  const [lastSavedAt, setLastSavedAt] = useState<Date | null>(null)
  const onClosedRef = useRef(onClosed)
  useEffect(() => {
    onClosedRef.current = onClosed
  }, [onClosed])
  const onMovedRef = useRef(onMoved)
  useEffect(() => {
    onMovedRef.current = onMoved
  }, [onMoved])

  const mark = (position: number, state: SaveState) => setStates((s) => (s[position] === state ? s : { ...s, [position]: state }))
  /** Tries a failed save again after a pause (set below, once `send` exists). */
  const retry = useRef<(position: number) => void>(() => {})

  const send = useCallback(
    async (position: number): Promise<void> => {
      const running = inFlight.current.get(position)
      if (running) await running
      const value = pending.current.get(position)
      if (!value || closed.current) return
      pending.current.delete(position)
      mark(position, 'saving')

      const request = saveAnswer(attemptId, position, value, windowId).then(
        () => {
          setLastSavedAt(new Date())
          mark(position, pending.current.has(position) ? 'pending' : 'saved')
        },
        (error: unknown) => {
          if (error instanceof ApiError && error.messagesFor('window').length) {
            closed.current = true
            pending.current.clear()
            onMovedRef.current?.()
            return
          }
          // Keep the value unless a newer one is already waiting.
          if (!pending.current.has(position)) pending.current.set(position, value)
          mark(position, 'error')
          const closedMessage = error instanceof ApiError && error.status === 422 ? error.messagesFor('answer')[0] : undefined
          if (closedMessage) {
            closed.current = true
            onClosedRef.current(closedMessage)
            return
          }
          if (error instanceof ApiError && error.status === 422) return // an invalid answer: retrying won't help
          retry.current(position)
        },
      )
      const tracked = request.finally(() => {
        if (inFlight.current.get(position) === tracked) inFlight.current.delete(position)
      })
      inFlight.current.set(position, tracked)
      await tracked
    },
    [attemptId, windowId],
  )

  useEffect(() => {
    retry.current = (position) => {
      window.clearTimeout(timers.current.get(position))
      timers.current.set(position, window.setTimeout(() => void send(position), RETRY_DELAY))
    }
  }, [send])

  /** Records a new value for a question; it saves after `delay` ms (0: now). */
  const queue = useCallback(
    (position: number, value: AnswerValue, delay: number = TEXT_DELAY) => {
      if (closed.current) return
      pending.current.set(position, value)
      mark(position, 'pending')
      window.clearTimeout(timers.current.get(position))
      timers.current.set(position, window.setTimeout(() => void send(position), delay))
    },
    [send],
  )

  /** Sends everything waiting now. Resolves true when nothing is left unsaved. */
  const flush = useCallback(async (): Promise<boolean> => {
    timers.current.forEach((t) => window.clearTimeout(t))
    timers.current.clear()
    await Promise.all([...pending.current.keys()].map((p) => send(p)))
    await Promise.all([...inFlight.current.values()])
    return pending.current.size === 0
  }, [send])

  const hasUnsaved = useCallback(() => pending.current.size > 0 || inFlight.current.size > 0, [])

  // Stop the timers when the page goes; warn before leaving with answers unsaved.
  useEffect(() => {
    const t = timers.current
    const warn = (e: BeforeUnloadEvent) => {
      if (pending.current.size > 0 || inFlight.current.size > 0) e.preventDefault()
    }
    window.addEventListener('beforeunload', warn)
    return () => {
      window.removeEventListener('beforeunload', warn)
      t.forEach((id) => window.clearTimeout(id))
    }
  }, [])

  return { queue, flush, states, lastSavedAt, hasUnsaved }
}
