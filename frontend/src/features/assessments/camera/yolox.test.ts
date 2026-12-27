import { describe, expect, it } from 'vitest'
import { decode, SIZE, toInput, toLook } from './yolox'

const ROWS = 52 * 52 + 26 * 26 + 13 * 13
const PERSON = 5
const PHONE = 5 + 67

/** The model's output with these objects in it. The last grid (32 pixels a cell) comes after the finer two. */
function output(objects: { x: number; y: number; w: number; h: number; kind: number; score: number }[]) {
  const out = new Float32Array(ROWS * 85)
  for (const o of objects) {
    const at = (52 * 52 + 26 * 26 + Math.floor(o.y / 32) * 13 + Math.floor(o.x / 32)) * 85
    out[at] = (o.x % 32) / 32
    out[at + 1] = (o.y % 32) / 32
    out[at + 2] = Math.log(o.w / 32)
    out[at + 3] = Math.log(o.h / 32)
    out[at + 4] = 1
    out[at + o.kind] = o.score
  }
  return out
}

describe('decode', () => {
  it('finds a person and a phone where they are', () => {
    const found = decode(output([
      { x: 200, y: 220, w: 180, h: 300, kind: PERSON, score: 0.9 },
      { x: 300, y: 120, w: 40, h: 70, kind: PHONE, score: 0.6 },
    ]))
    expect(found.map((f) => f.kind)).toEqual(['person', 'phone'])
    found[1].box.forEach((v, i) => expect(v).toBeCloseTo([300, 120, 40, 70][i], 2))
    const look = toLook(found)
    expect(look.people).toBe(1)
    expect(look.phone).toBeCloseTo(0.6)
  })

  it('counts one person once, two people twice, and nobody for something tiny or unsure', () => {
    const one = { x: 150, y: 220, w: 180, h: 300, kind: PERSON, score: 0.9 }
    expect(toLook(decode(output([one, { ...one, x: 170, score: 0.7 }]))).people).toBe(1)
    expect(toLook(decode(output([one, { ...one, x: 380, w: 120 }]))).people).toBe(2)
    expect(toLook(decode(output([{ ...one, w: 20, h: 40 }]))).people).toBe(0)
    expect(toLook(decode(output([{ ...one, score: 0.2 }])))).toEqual({ people: 0, phone: 0 })
  })
})

describe('toInput', () => {
  it('puts the colours in the order the model learned: blue, green, red', () => {
    const rgba = new Uint8ClampedArray(SIZE * SIZE * 4)
    rgba.set([10, 20, 30, 255])
    const input = toInput(rgba)
    expect([input[0], input[SIZE * SIZE], input[2 * SIZE * SIZE]]).toEqual([30, 20, 10])
  })
})
