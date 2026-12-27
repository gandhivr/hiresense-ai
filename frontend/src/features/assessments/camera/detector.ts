import { SIZE, type Look } from './yolox'

/** The page's side of detector.worker.ts: one worker, started when first needed. */
let worker: Worker | null = null
let ready: Promise<boolean> | null = null
let nextId = 1
const waiting = new Map<number, (look: Look | null) => void>()
let canvas: CanvasRenderingContext2D | null = null

/** Loads the object finder (about 25 MB, kept by the browser after the first time). False when this browser can't run it. */
export function startDetector(): Promise<boolean> {
  ready ??= new Promise((resolve) => {
    const failed = () => {
      resolve(false)
      waiting.forEach((done) => done(null))
      waiting.clear()
    }
    try {
      worker = new Worker(new URL('./detector.worker.ts', import.meta.url), { type: 'module' })
    } catch {
      failed()
      return
    }
    worker.onerror = failed
    worker.onmessage = ({ data }: MessageEvent<{ ready?: boolean; id?: number; look?: Look | null }>) => {
      if (data.ready !== undefined) resolve(data.ready)
      if (data.id === undefined) return
      waiting.get(data.id)?.(data.look ?? null)
      waiting.delete(data.id)
    }
  })
  return ready
}

export function stopDetector() {
  worker?.terminate()
  worker = null
  ready = null
  waiting.forEach((done) => done(null))
  waiting.clear()
}

/** People and phones in the picture now, or null if it couldn't be read. */
export async function look(picture: CanvasImageSource, width: number, height: number): Promise<Look | null> {
  if (!width || !height || !(await startDetector()) || !worker) return null
  canvas ??= Object.assign(document.createElement('canvas'), { width: SIZE, height: SIZE }).getContext('2d', { willReadFrequently: true })
  if (!canvas) return null
  // The whole picture in the top left corner of a grey square, as the model was trained.
  const scale = Math.min(SIZE / width, SIZE / height)
  canvas.fillStyle = 'rgb(114 114 114)'
  canvas.fillRect(0, 0, SIZE, SIZE)
  canvas.drawImage(picture, 0, 0, Math.round(width * scale), Math.round(height * scale))
  const pixels = canvas.getImageData(0, 0, SIZE, SIZE).data.buffer
  const id = nextId++
  return new Promise((resolve) => {
    waiting.set(id, resolve)
    worker!.postMessage({ id, pixels }, [pixels])
  })
}
