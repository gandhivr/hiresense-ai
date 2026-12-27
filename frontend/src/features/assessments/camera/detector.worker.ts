/**
 * Looks at camera pictures off the page's main thread, so typing never waits for it. The model and
 * its runtime come from this site; pictures arrive from the page, are read, and are dropped.
 */
import { env, InferenceSession, Tensor } from 'onnxruntime-web/wasm'
import wasmUrl from 'onnxruntime-web/ort-wasm-simd-threaded.wasm?url'
import modelUrl from './yolox_tiny.onnx?url'
import { decode, SIZE, toInput, toLook } from './yolox'

env.wasm.wasmPaths = { wasm: wasmUrl }
env.wasm.numThreads = 1 // more would need cross-origin isolation, and once a second is easy work

const page = self as unknown as {
  postMessage(message: unknown): void
  onmessage: ((e: MessageEvent<{ id: number; pixels: ArrayBuffer }>) => void) | null
}

const model = InferenceSession.create(modelUrl, { executionProviders: ['wasm'] })
model.then(
  () => page.postMessage({ ready: true }),
  () => page.postMessage({ ready: false }),
)

page.onmessage = async ({ data: { id, pixels } }) => {
  try {
    const session = await model
    const input = new Tensor('float32', toInput(new Uint8ClampedArray(pixels)), [1, 3, SIZE, SIZE])
    const results = await session.run({ [session.inputNames[0]]: input })
    page.postMessage({ id, look: toLook(decode(results[session.outputNames[0]].data as Float32Array)) })
  } catch {
    page.postMessage({ id, look: null })
  }
}
