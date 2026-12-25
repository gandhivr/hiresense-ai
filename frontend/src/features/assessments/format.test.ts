import { describe, expect, it } from 'vitest'
import { formatCountdown, formatMarks, isAnswered, keyPointTotal, marksSummary, timeTone } from './format'
import { clockOffset } from './hooks'

describe('the countdown', () => {
  it('shows minutes and seconds, with hours only when there are some', () => {
    expect(formatCountdown(12 * 60_000 + 4_000)).toBe('12:04')
    expect(formatCountdown(3_909_000)).toBe('1:05:09')
    expect(formatCountdown(9_000)).toBe('0:09')
  })

  it('rounds up, so it never shows 0:00 while time is left, and never goes negative', () => {
    expect(formatCountdown(100)).toBe('0:01')
    expect(formatCountdown(-5_000)).toBe('0:00')
  })

  it('warns in the last five minutes and again in the last one', () => {
    expect(timeTone(10 * 60_000)).toBe('calm')
    expect(timeTone(5 * 60_000)).toBe('soon')
    expect(timeTone(60_000)).toBe('last')
  })
})

describe('the clock offset', () => {
  it('is how far the server is ahead of this device', () => {
    const received = Date.parse('2026-12-24T10:00:00Z')
    expect(clockOffset('2026-12-24T10:00:30Z', received)).toBe(30_000)
    expect(clockOffset('2026-12-24T09:59:50Z', received)).toBe(-10_000)
  })
})

describe('marks', () => {
  it('drops needless decimals', () => {
    expect(formatMarks(2)).toBe('2')
    expect(formatMarks(1.5)).toBe('1.5')
    expect(marksSummary(3, 8)).toBe('3 of 8 marks (38%)')
    expect(marksSummary(0, 0)).toBe('0 of 0 marks (0%)')
  })

  it('checks that a marking guide adds up to the question’s marks', () => {
    expect(keyPointTotal([{ marks: 1 }, { marks: '1.5' }], 2.5)).toEqual({ total: 2.5, matches: true })
    expect(keyPointTotal([{ marks: 1 }], 3)).toEqual({ total: 1, matches: false })
    expect(keyPointTotal([], 3)).toEqual({ total: 0, matches: true })
  })
})

describe('isAnswered', () => {
  it('counts a choice or non-blank text', () => {
    expect(isAnswered({ type: 'single_choice' }, { selected_options: ['b'] })).toBe(true)
    expect(isAnswered({ type: 'multiple_choice' }, { selected_options: [] })).toBe(false)
    expect(isAnswered({ type: 'long_text' }, { text: '   ' })).toBe(false)
    expect(isAnswered({ type: 'code' }, { text: 'print(1)' })).toBe(true)
    expect(isAnswered({ type: 'short_text' }, undefined)).toBe(false)
  })
})
