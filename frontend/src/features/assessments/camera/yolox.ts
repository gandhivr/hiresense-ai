/**
 * Reading the YOLOX-Tiny object finder: turning a picture into its input and its output into the
 * two things the test page looks for, people and phones. The model (yolox_tiny.onnx, Apache 2.0,
 * © Megvii Inc.) was trained on the public COCO photos. It finds kinds of objects; it can't tell
 * who somebody is.
 */

/** The model takes a square picture of this size. */
export const SIZE = 416

const STRIDES = [8, 16, 32]
const VALUES = 85 // box (4), "something is here", then 80 kinds of object
const PERSON = 0
const PHONE = 67

export interface Found {
  kind: 'person' | 'phone'
  score: number
  /** Centre, width and height, in pixels of the square picture. */
  box: [number, number, number, number]
}

/** What one look at the camera picture found. */
export interface Look {
  people: number
  /** How sure the model is that it sees a phone, 0 to 1. */
  phone: number
}

/** Below this a person is more likely a coat on a chair. */
const PERSON_SCORE = 0.45
/** Someone tiny in the picture is a poster or a passer-by far behind. */
const PERSON_AREA = 0.02 * SIZE * SIZE
const ANY_SCORE = 0.1

/** The canvas's pixels (RGBA) as the model wants them: blue, green, red planes, 0 to 255. */
export function toInput(rgba: Uint8ClampedArray): Float32Array {
  const plane = SIZE * SIZE
  const input = new Float32Array(3 * plane)
  for (let i = 0; i < plane; i++) {
    input[i] = rgba[i * 4 + 2]
    input[plane + i] = rgba[i * 4 + 1]
    input[2 * plane + i] = rgba[i * 4]
  }
  return input
}

/** People and phones in the model's raw output, overlapping boxes merged. */
export function decode(output: Float32Array): Found[] {
  const found: Found[] = []
  let row = 0
  for (const stride of STRIDES) {
    const cells = SIZE / stride
    for (let y = 0; y < cells; y++) {
      for (let x = 0; x < cells; x++, row++) {
        const at = row * VALUES
        const here = output[at + 4]
        for (const [kind, index] of [
          ['person', PERSON],
          ['phone', PHONE],
        ] as const) {
          const score = here * output[at + 5 + index]
          if (score < ANY_SCORE) continue
          found.push({
            kind,
            score,
            box: [
              (output[at] + x) * stride,
              (output[at + 1] + y) * stride,
              Math.exp(output[at + 2]) * stride,
              Math.exp(output[at + 3]) * stride,
            ],
          })
        }
      }
    }
  }
  return merge(found)
}

/** Keeps the surest box of each group that covers the same thing. */
function merge(found: Found[]): Found[] {
  const kept: Found[] = []
  for (const f of [...found].sort((a, b) => b.score - a.score)) {
    if (!kept.some((k) => k.kind === f.kind && overlap(k.box, f.box) > 0.45)) kept.push(f)
  }
  return kept
}

/** Shared area over total area, 0 to 1. */
function overlap(a: Found['box'], b: Found['box']): number {
  const side = (i: 0 | 1) =>
    Math.max(0, Math.min(a[i] + a[i + 2] / 2, b[i] + b[i + 2] / 2) - Math.max(a[i] - a[i + 2] / 2, b[i] - b[i + 2] / 2))
  const shared = side(0) * side(1)
  return shared / (a[2] * a[3] + b[2] * b[3] - shared)
}

export function toLook(found: Found[]): Look {
  return {
    people: found.filter((f) => f.kind === 'person' && f.score >= PERSON_SCORE && f.box[2] * f.box[3] >= PERSON_AREA).length,
    phone: Math.max(0, ...found.filter((f) => f.kind === 'phone').map((f) => f.score)),
  }
}
