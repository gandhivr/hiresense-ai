import type { Look } from './yolox'

/** One look this sure is enough: taking a photo takes a second or two. */
export const PHONE_SURE = 0.5
/** Less sure than that, it has to be there in two of the last three looks. */
export const PHONE_LIKELY = 0.3
/** Looks without a phone before the questions come back, so they don't flicker. */
const PHONE_GONE = 3
const CROWD_LOOKS = 3
const CROWD_GONE = 5
/** Leaning out of the picture for less than this isn't worth telling anyone. */
export const EMPTY_MS = 10_000

export type CameraFact = { type: 'phone_seen' } | { type: 'second_person' } | { type: 'nobody_seen'; seconds: number }

/**
 * Turns single looks at the camera picture, each of which can be wrong, into facts worth
 * recording: a phone, a second person, nobody there for a while. Each is reported once until it
 * has gone away and come back.
 */
export class CameraJudge {
  phoneInView = false
  private phones: boolean[] = []
  private withoutPhone = 0
  private crowdLooks = 0
  private aloneLooks = 0
  private crowd = false
  private emptySince: number | null = null

  see(look: Look, now: number): CameraFact[] {
    const facts: CameraFact[] = []

    this.phones = [...this.phones, look.phone >= PHONE_LIKELY].slice(-3)
    const phone = look.phone >= PHONE_SURE || this.phones.filter(Boolean).length >= 2
    this.withoutPhone = look.phone >= PHONE_LIKELY ? 0 : this.withoutPhone + 1
    if (!this.phoneInView && phone) {
      this.phoneInView = true
      facts.push({ type: 'phone_seen' })
    } else if (this.phoneInView && this.withoutPhone >= PHONE_GONE) {
      this.phoneInView = false
    }

    this.crowdLooks = look.people > 1 ? this.crowdLooks + 1 : 0
    this.aloneLooks = look.people > 1 ? 0 : this.aloneLooks + 1
    if (!this.crowd && this.crowdLooks >= CROWD_LOOKS) {
      this.crowd = true
      facts.push({ type: 'second_person' })
    } else if (this.crowd && this.aloneLooks >= CROWD_GONE) {
      this.crowd = false
    }

    // Someone holding a phone in front of the camera is there, even if the phone hides them.
    if (look.people === 0 && !phone) this.emptySince ??= now
    else facts.push(...this.backAgain(now))
    return facts
  }

  /** The test is being submitted, or the camera went off: report what was still going on. */
  end(now: number): CameraFact[] {
    return this.backAgain(now)
  }

  private backAgain(now: number): CameraFact[] {
    const away = this.emptySince === null ? 0 : now - this.emptySince
    this.emptySince = null
    return away >= EMPTY_MS ? [{ type: 'nobody_seen', seconds: Math.round(away / 1000) }] : []
  }
}
