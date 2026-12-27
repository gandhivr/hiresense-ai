/**
 * The one camera stream a test uses. It is turned on during the check before the timer starts and
 * handed on to the test page, so the browser doesn't ask twice; it is turned off as soon as no
 * page holds it.
 */
let stream: MediaStream | null = null
let opening: Promise<{ stream: MediaStream } | { problem: CameraProblem }> | null = null
let held = false
let closing: number | undefined

/** Why the camera isn't on. */
export type CameraProblem = 'blocked' | 'missing' | 'busy' | 'unsupported' | 'failed'

export const CAMERA_HELP: Record<CameraProblem, string> = {
  blocked:
    'This browser is not allowed to use your camera. Click the camera or lock symbol next to the web address, allow the camera for this site, then try again.',
  missing: 'No camera was found. Connect one, or open its cover or switch, then try again.',
  busy: 'Another program is using the camera, such as a video call. Close it, then try again.',
  unsupported: 'This browser can’t use a camera on this page. Use a current version of Chrome, Edge or Firefox on a computer.',
  failed: 'The camera didn’t start. Try again.',
}

export const isLive = (s: MediaStream | null): s is MediaStream => !!s?.getVideoTracks().some((t) => t.readyState === 'live')

export function problemFrom(error: unknown): CameraProblem {
  const name = error instanceof Error || error instanceof DOMException ? error.name : ''
  if (name === 'NotAllowedError' || name === 'SecurityError') return 'blocked'
  if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'missing'
  if (name === 'NotReadableError' || name === 'AbortError') return 'busy'
  return 'failed'
}

/** The running stream, or a new one. Picture only: the microphone is never asked for. */
export async function openCamera(): Promise<{ stream: MediaStream } | { problem: CameraProblem }> {
  if (isLive(stream) && !stream.getVideoTracks()[0].muted) return { stream }
  // Asked twice at once, it opens once.
  opening ??= start().finally(() => (opening = null))
  return opening
}

async function start(): Promise<{ stream: MediaStream } | { problem: CameraProblem }> {
  // Browsers offer the camera only on https addresses and on this computer.
  if (!navigator.mediaDevices?.getUserMedia) return { problem: 'unsupported' }
  stream?.getTracks().forEach((t) => t.stop())
  stream = null
  try {
    const opened = await navigator.mediaDevices.getUserMedia({
      video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' },
      audio: false,
    })
    // They left the page while the browser was asking: don't leave the camera on.
    if (!held) {
      opened.getTracks().forEach((t) => t.stop())
      return { problem: 'failed' }
    }
    stream = opened
    return { stream }
  } catch (e) {
    return { problem: problemFrom(e) }
  }
}

/** A page is using the camera: it stays on. */
export function holdCamera() {
  held = true
  window.clearTimeout(closing)
}

/** The page is done with it. `after` leaves time for the next page to take it over. */
export function releaseCamera(after = 0) {
  window.clearTimeout(closing)
  closing = window.setTimeout(() => {
    held = false
    stream?.getTracks().forEach((t) => t.stop())
    stream = null
  }, after)
}
