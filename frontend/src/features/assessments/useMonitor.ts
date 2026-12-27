import { useCallback, useEffect, useRef, useState } from 'react'
import { ApiError } from '../../lib/api'
import { openAssessment, sendMonitoring, type MonitoringType } from './hooks'
import { MIN_AWAY_MS, suddenText, windowId } from './monitoring'

interface Noticed {
  type: MonitoringType
  at: number
  position?: number
  seconds?: number
  characters?: number
}

const SEND_EVERY = 5000
const MAX_BATCH = 50
const NOTICE_MS = 5000

/** Opening: asking the server. Elsewhere: another window took over. */
export type MonitorState = 'opening' | 'ready' | 'failed' | 'elsewhere'

const fullScreenSupported = () => typeof document.documentElement.requestFullscreen === 'function' && document.fullscreenEnabled

/**
 * Watches the test page while a monitored assessment is taken, and reports facts: leaving the
 * page or full screen, blocked copying, pasting and printing, the Print Screen key, text that
 * appears all at once, a second screen. Never what was pasted or typed. The questions are out of
 * sight while they are away (`away`), and stay so until they confirm they are back (`left`).
 * When `enabled` is false it does nothing.
 */
export function useMonitor(attemptId: number, enabled: boolean, position: number | undefined) {
  const [state, setState] = useState<MonitorState>(enabled ? 'opening' : 'ready')
  const [fullScreen, setFullScreen] = useState(() => document.fullscreenElement !== null)
  /** They chose to go on without full screen (or the browser can't do it). */
  const [without, setWithout] = useState(false)
  const [away, setAway] = useState(false)
  const [left, setLeft] = useState(false)
  /** Why something they just tried didn't work. */
  const [notice, setNotice] = useState<string | null>(null)
  const waiting = useRef<Noticed[]>([])
  const sending = useRef<Promise<void> | null>(null)
  const awaySince = useRef<number | null>(null)
  /** The browser is asking something (the camera): its question takes the focus. */
  const prompting = useRef(false)
  const stopped = useRef(false)
  const at = useRef(position)
  useEffect(() => {
    at.current = position
  }, [position])

  const note = useCallback(
    (type: MonitoringType, extra: { seconds?: number; characters?: number } = {}) => {
      if (enabled && !stopped.current) waiting.current.push({ type, at: Date.now(), position: at.current, ...extra })
    },
    [enabled],
  )

  const movedElsewhere = useCallback(() => {
    stopped.current = true
    waiting.current = []
    setState('elsewhere')
  }, [])

  const send = useCallback(
    async (keepalive = false): Promise<void> => {
      if (sending.current && !keepalive) await sending.current
      const batch = waiting.current.slice(0, MAX_BATCH)
      if (batch.length === 0) return
      waiting.current = waiting.current.slice(batch.length)
      const now = Date.now()
      const request = sendMonitoring(
        attemptId,
        windowId(attemptId),
        batch.map(({ at: when, ...e }) => ({ ...e, ago_ms: Math.max(0, now - when) })),
        keepalive,
      ).catch((e: unknown) => {
        if (e instanceof ApiError && e.messagesFor('window').length) movedElsewhere()
        // Refused for good (the test is over); anything else is a blip and is tried again.
        else if (!(e instanceof ApiError && e.status === 422)) waiting.current = [...batch, ...waiting.current]
      })
      sending.current = request
      await request
      if (sending.current === request) sending.current = null
    },
    [attemptId, movedElsewhere],
  )

  const back = useCallback(() => {
    if (awaySince.current === null) return
    const time = Date.now() - awaySince.current
    awaySince.current = null
    setAway(false)
    if (time < MIN_AWAY_MS) return
    note('left_page', { seconds: Math.round(time / 1000) })
    setLeft(true)
  }, [note])

  /** Sends everything noticed so far, before submitting. */
  const flush = useCallback(async () => {
    if (!enabled) return
    back()
    await send()
  }, [enabled, back, send])

  /** Makes this window the one that answers. */
  const open = useCallback(async () => {
    setState('opening')
    try {
      await openAssessment(attemptId, windowId(attemptId))
      stopped.current = false
      setState('ready')
    } catch {
      setState('failed')
    }
  }, [attemptId])

  useEffect(() => {
    if (!enabled) return
    let current = true
    openAssessment(attemptId, windowId(attemptId)).then(
      () => current && setState('ready'),
      () => current && setState('failed'),
    )
    return () => {
      current = false
    }
  }, [enabled, attemptId])

  useEffect(() => {
    if (!enabled) return
    const leave = () => {
      if (prompting.current && !document.hidden) return
      awaySince.current ??= Date.now()
      setAway(true)
    }
    const visibility = () => (document.hidden ? leave() : document.hasFocus() && back())
    const focus = () => !document.hidden && back()
    const screenChange = () => {
      const on = document.fullscreenElement !== null
      setFullScreen(on)
      if (!on) note('fullscreen_exit')
    }
    let hideNotice: number | undefined
    const blocked = (what: string) => {
      setNotice(`${what} is off during this test. The hiring team can see that it was tried.`)
      window.clearTimeout(hideNotice)
      hideNotice = window.setTimeout(() => setNotice(null), NOTICE_MS)
    }
    const copy = (e: ClipboardEvent) => {
      e.preventDefault()
      const el = e.target
      const characters =
        el instanceof HTMLTextAreaElement ? el.selectionEnd - el.selectionStart : String(document.getSelection() ?? '').length
      note('copy_blocked', characters ? { characters } : {})
      blocked('Copying')
    }
    const paste = (e: ClipboardEvent) => {
      e.preventDefault()
      note('paste_blocked', { characters: (e.clipboardData?.getData('text/plain') ?? '').length })
      blocked('Pasting')
    }
    const drop = (e: DragEvent) => {
      e.preventDefault()
      note('paste_blocked', { characters: (e.dataTransfer?.getData('text/plain') ?? '').length })
      blocked('Pasting')
    }
    // Text can be selected in an answer and dragged out, or to another place: the same as copying.
    const drag = (e: Event) => e.preventDefault()
    const menu = (e: Event) => e.preventDefault()
    const print = () => {
      note('print_blocked')
      blocked('Printing')
    }
    const shortcut = (e: KeyboardEvent) => {
      if (!(e.ctrlKey || e.metaKey) || e.altKey) return
      const pressed = e.key.toLowerCase()
      if (pressed !== 'p' && pressed !== 's') return
      e.preventDefault() // the browser's print and save windows
      if (pressed === 'p' && !e.repeat) print()
    }
    const key = (e: KeyboardEvent) => {
      if (e.key === 'PrintScreen') note('screenshot_key')
    }
    const unload = () => {
      back()
      void send(true)
    }

    // Chromium only; elsewhere it's undefined and nothing is recorded.
    const extended = window.screen as Screen & { isExtended?: boolean } & Partial<EventTarget>
    let secondScreen = false
    const screens = () => {
      if (extended.isExtended && !secondScreen) note('second_screen')
      secondScreen = extended.isExtended === true
    }
    screens()

    window.addEventListener('blur', leave)
    window.addEventListener('focus', focus)
    window.addEventListener('pagehide', unload)
    window.addEventListener('keyup', key)
    window.addEventListener('keydown', shortcut)
    window.addEventListener('beforeprint', print) // from the menu: the page prints empty
    document.addEventListener('visibilitychange', visibility)
    document.addEventListener('fullscreenchange', screenChange)
    document.addEventListener('copy', copy)
    document.addEventListener('cut', copy)
    document.addEventListener('paste', paste)
    document.addEventListener('drop', drop)
    document.addEventListener('dragstart', drag)
    document.addEventListener('contextmenu', menu)
    extended.addEventListener?.('change', screens)
    const timer = window.setInterval(() => void send(), SEND_EVERY)
    return () => {
      window.clearTimeout(hideNotice)
      window.removeEventListener('blur', leave)
      window.removeEventListener('focus', focus)
      window.removeEventListener('pagehide', unload)
      window.removeEventListener('keyup', key)
      window.removeEventListener('keydown', shortcut)
      window.removeEventListener('beforeprint', print)
      document.removeEventListener('visibilitychange', visibility)
      document.removeEventListener('fullscreenchange', screenChange)
      document.removeEventListener('copy', copy)
      document.removeEventListener('cut', copy)
      document.removeEventListener('paste', paste)
      document.removeEventListener('drop', drop)
      document.removeEventListener('dragstart', drag)
      document.removeEventListener('contextmenu', menu)
      extended.removeEventListener?.('change', screens)
      window.clearInterval(timer)
    }
  }, [enabled, note, back, send])

  /** Asks for full screen. False when the browser won't. */
  const enterFullScreen = useCallback(async (): Promise<boolean> => {
    if (!fullScreenSupported()) return false
    try {
      await document.documentElement.requestFullscreen()
      return true
    } catch {
      return false
    }
  }, [])

  const continueWithout = useCallback(() => {
    note('no_fullscreen')
    setWithout(true)
  }, [note])

  const typed = useCallback(
    (before: string, after: string) => {
      const characters = suddenText(before, after)
      if (characters !== null) note('sudden_text', { characters })
    },
    [note],
  )

  /** They are back at the test and have read that leaving isn't allowed. */
  const comeBack = useCallback(() => setLeft(false), [])

  const onPrompt = useCallback((asking: boolean) => {
    prompting.current = asking
  }, [])

  return {
    state,
    needsFullScreen: enabled && !fullScreen && !without,
    enterFullScreen,
    continueWithout,
    away,
    left,
    comeBack,
    notice,
    note,
    onPrompt,
    typed,
    flush,
    open,
    movedElsewhere,
  }
}

/** Leaves full screen when the test is over. */
export function leaveFullScreen() {
  if (document.fullscreenElement) void document.exitFullscreen().catch(() => {})
}
