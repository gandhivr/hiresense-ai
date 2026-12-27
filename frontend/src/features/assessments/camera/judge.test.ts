import { describe, expect, it } from 'vitest'
import { CameraJudge, EMPTY_MS } from './judge'

const nothing = { people: 1, phone: 0 }
const looks = (judge: CameraJudge, seen: { people: number; phone: number }[], every = 800) =>
  seen.flatMap((s, i) => judge.see(s, i * every).map((f) => f.type))

describe('CameraJudge', () => {
  it('covers for a clear phone at once, and until it has been gone for a few looks', () => {
    const judge = new CameraJudge()
    expect(looks(judge, [nothing, { people: 1, phone: 0.8 }])).toEqual(['phone_seen'])
    expect(judge.phoneInView).toBe(true)
    expect(looks(judge, [nothing, nothing])).toEqual([])
    expect(judge.phoneInView).toBe(true)
    looks(judge, [nothing])
    expect(judge.phoneInView).toBe(false)
  })

  it('needs an unsure phone twice, so one odd frame does nothing', () => {
    const unsure = { people: 1, phone: 0.35 }
    expect(looks(new CameraJudge(), [unsure, nothing, nothing, unsure, nothing])).toEqual([])
    expect(looks(new CameraJudge(), [unsure, nothing, unsure])).toEqual(['phone_seen'])
  })

  it('reports each phone once', () => {
    const phone = { people: 1, phone: 0.9 }
    expect(looks(new CameraJudge(), [phone, phone, nothing, phone, nothing, nothing, nothing, phone])).toEqual(['phone_seen', 'phone_seen'])
  })

  it('reports a second person who stays, not one walking past', () => {
    const two = { people: 2, phone: 0 }
    expect(looks(new CameraJudge(), [two, two, nothing, two])).toEqual([])
    expect(looks(new CameraJudge(), [two, two, two, two, nothing, two])).toEqual(['second_person'])
  })

  it('says how long nobody was there, once they are back or the test ends', () => {
    const nobody = { people: 0, phone: 0 }
    const judge = new CameraJudge()
    judge.see(nobody, 0)
    expect(judge.see(nothing, EMPTY_MS - 1)).toEqual([])
    judge.see(nobody, 20_000)
    judge.see(nobody, 25_000)
    expect(judge.see(nothing, 34_000)).toEqual([{ type: 'nobody_seen', seconds: 14 }])
    judge.see(nobody, 40_000)
    expect(judge.end(52_000)).toEqual([{ type: 'nobody_seen', seconds: 12 }])
    expect(judge.end(99_000)).toEqual([])
  })
})
