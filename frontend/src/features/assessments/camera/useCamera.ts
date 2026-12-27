import { useCallback, useEffect, useRef, useState } from 'react'
import type { MonitoringType } from '../hooks'
import { holdCamera, isLive, openCamera, releaseCamera, type CameraProblem } from './camera'
import { look, startDetector, stopDetector } from './detector'
import { CameraJudge, type CameraFact } from './judge'

export type CameraState = 'starting' | 'on' | 'off'
/** Whether the picture can be looked at: the object finder downloads the first time. */
export type FinderState = 'loading' | 'ready' | 'failed'

const LOOK_EVERY = 600
/** A test can start without the finder after this long; it goes on loading. */
const FINDER_PATIENCE = 45_000
/** After "that isn't a phone", the questions aren't covered for a phone again for this long. */
const DISPUTE_MS = 120_000
/** Laptops pause the picture for a moment by themselves; longer than this, the camera is off. */
const PAUSE_MS = 2000

/** Turning the camera on, and noticing when it goes off. */
export function useCameraStream(needed: boolean, autoStart: boolean, onPrompt?: (asking: boolean) => void) {
  const [stream, setStream] = useState<MediaStream | null>(null)
  const [state, setState] = useState<CameraState>(needed && autoStart ? 'starting' : 'off')
  const [problem, setProblem] = useState<CameraProblem | null>(null)
  const ask = useRef(onPrompt)
  useEffect(() => {
    ask.current = onPrompt
  }, [onPrompt])

  const opened = useCallback((r: Awaited<ReturnType<typeof openCamera>>) => {
    ask.current?.(false)
    if ('stream' in r) {
      setStream(r.stream)
      setProblem(null)
      setState('on')
    } else {
      setProblem(r.problem)
      setState('off')
    }
  }, [])

  const turnOn = useCallback(() => {
    setState('starting')
    // The browser's own question takes the focus; that isn't leaving the test.
    ask.current?.(true)
    void openCamera().then(opened)
  }, [opened])

  useEffect(() => {
    if (!needed) return
    holdCamera()
    if (!autoStart) return
    ask.current?.(true)
    void openCamera().then(opened)
  }, [needed, autoStart, opened])

  useEffect(() => {
    const track = stream?.getVideoTracks()[0]
    if (!track) return
    let pause: number | undefined
    const ended = () => {
      setProblem(null)
      setState('off')
    }
    const muted = () => {
      pause = window.setTimeout(ended, PAUSE_MS)
    }
    const unmuted = () => {
      window.clearTimeout(pause)
      if (isLive(stream)) setState('on')
    }
    track.addEventListener('ended', ended)
    track.addEventListener('mute', muted)
    track.addEventListener('unmute', unmuted)
    return () => {
      window.clearTimeout(pause)
      track.removeEventListener('ended', ended)
      track.removeEventListener('mute', muted)
      track.removeEventListener('unmute', unmuted)
    }
  }, [stream])

  return { stream, state, problem, turnOn }
}

/** Loads the object finder while `needed`. */
export function useFinder(needed: boolean): FinderState {
  const [state, setState] = useState<FinderState>('loading')
  useEffect(() => {
    if (!needed) return
    let current = true
    const settle = (s: FinderState) => current && setState(s)
    void startDetector().then((ok) => settle(ok ? 'ready' : 'failed'))
    const patience = window.setTimeout(() => setState((s) => (s === 'loading' && current ? 'failed' : s)), FINDER_PATIENCE)
    return () => {
      current = false
      window.clearTimeout(patience)
    }
  }, [needed])
  return state
}

/**
 * The camera during a test that needs it. Every second or so the picture is looked at in this
 * browser for a phone, a second person, or nobody; `note` gets the facts. The pictures themselves
 * are never sent or kept.
 */
export function useCamera(
  needed: boolean,
  note: (type: MonitoringType, extra?: { seconds?: number }) => void,
  onPrompt: (asking: boolean) => void,
) {
  const camera = useCameraStream(needed, true, onPrompt)
  const finder = useFinder(needed)
  const { stream, state } = camera
  const [phone, setPhone] = useState(false)
  const judge = useRef(new CameraJudge())
  /** They said it isn't a phone: believed until it is gone, and at least until this time. */
  const disputed = useRef<number | null>(null)
  const offSince = useRef<number | null>(null)
  const wasOn = useRef(false)

  const report = useCallback(
    (facts: CameraFact[]) => facts.forEach((f) => note(f.type, 'seconds' in f ? { seconds: f.seconds } : {})),
    [note],
  )

  /** How long the camera was off, once it is back (or the test ends). */
  const offTime = useCallback(() => {
    if (offSince.current === null) return
    note('camera_off', { seconds: Math.max(1, Math.round((Date.now() - offSince.current) / 1000)) })
    offSince.current = null
  }, [note])

  useEffect(() => {
    if (!needed) return
    if (state === 'on') {
      if (!wasOn.current) note('camera_on')
      wasOn.current = true
      offTime()
    } else if (wasOn.current && offSince.current === null) {
      offSince.current = Date.now()
      report(judge.current.end(Date.now()))
    }
  }, [needed, state, note, offTime, report])

  useEffect(() => {
    if (needed && state === 'on' && finder === 'failed') note('camera_unchecked')
  }, [needed, state, finder, note])

  useEffect(() => {
    if (!needed || state !== 'on' || finder !== 'ready' || !stream) return
    const video = document.createElement('video')
    video.muted = true
    video.playsInline = true
    video.srcObject = stream
    void video.play().catch(() => {})
    let stopped = false
    let timer: number | undefined
    const next = async () => {
      const seen = await look(video, video.videoWidth, video.videoHeight)
      if (stopped) return
      if (seen) {
        const now = Date.now()
        report(judge.current.see(seen, now))
        const { phoneInView } = judge.current
        if (!phoneInView && disputed.current !== null && now > disputed.current) disputed.current = null
        setPhone(phoneInView && disputed.current === null)
      }
      timer = window.setTimeout(() => void next(), LOOK_EVERY)
    }
    void next()
    return () => {
      stopped = true
      window.clearTimeout(timer)
      video.srcObject = null
    }
  }, [needed, state, finder, stream, report])

  // Off as soon as the test page goes.
  useEffect(() => {
    if (!needed) return
    return () => {
      releaseCamera()
      stopDetector()
    }
  }, [needed])

  const notAPhone = useCallback(() => {
    note('phone_disputed')
    disputed.current = Date.now() + DISPUTE_MS
    setPhone(false)
  }, [note])

  /** Reports what is still going on, before submitting. */
  const flush = useCallback(() => {
    report(judge.current.end(Date.now()))
    offTime()
  }, [report, offTime])

  return { ...camera, needed, finder, phoneInView: phone, notAPhone, flush }
}
