import { describe, expect, it } from 'vitest'
import type { MonitoringFact } from './hooks'
import { countFacts, isOwnText, suddenText } from './monitoring'

const fact = (over: Partial<MonitoringFact>): MonitoringFact => ({
  id: 1,
  type: 'left_page',
  label: 'Left the test page',
  position: null,
  seconds: null,
  characters: null,
  occurred_at: null,
  ...over,
})

describe('suddenText', () => {
  it('ignores typing, word completion and deleting', () => {
    expect(suddenText('A proces', 'A process')).toBeNull()
    expect(suddenText('A pro', 'A process has its own memory')).toBeNull()
    expect(suddenText('x'.repeat(500), '')).toBeNull()
  })
  it('counts a block of text that arrives at once', () => {
    expect(suddenText('Hi', `Hi${'x'.repeat(200)}`)).toBe(200)
  })
})

describe('isOwnText', () => {
  it('allows only what they copied from their own answer', () => {
    expect(isOwnText('for x in y:\r\n    pass', 'for x in y:\n    pass')).toBe(true)
    expect(isOwnText('from a website', 'my words')).toBe(false)
    expect(isOwnText('', null)).toBe(false)
  })
})

describe('countFacts', () => {
  it('totals each kind, most frequent first', () => {
    const counts = countFacts([
      fact({ type: 'paste_blocked', label: 'Tried to paste' }),
      fact({ seconds: 5 }),
      fact({ seconds: 7 }),
    ])
    expect(counts.map((c) => [c.type, c.count, c.seconds])).toEqual([
      ['left_page', 2, 12],
      ['paste_blocked', 1, 0],
    ])
  })
})
