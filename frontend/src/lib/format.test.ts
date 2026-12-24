import { describe, expect, it } from 'vitest'
import { formatBytes, formatDuration, formatRelative } from './format'

describe('formatRelative', () => {
  const now = new Date('2026-12-23T12:00:00Z')
  const ago = (seconds: number) => new Date(now.getTime() - seconds * 1000).toISOString()

  it('reads naturally for recent times', () => {
    expect(formatRelative(ago(10), now)).toBe('just now')
    expect(formatRelative(ago(5 * 60), now)).toBe('5 min ago')
    expect(formatRelative(ago(3 * 3600), now)).toBe('3 h ago')
    expect(formatRelative(ago(26 * 3600), now)).toBe('yesterday')
    expect(formatRelative(ago(3 * 86400), now)).toBe('3 days ago')
  })

  it('falls back to a date after a week, and says never for no date', () => {
    expect(formatRelative(ago(30 * 86400), now)).not.toMatch(/ago/)
    expect(formatRelative(null, now)).toBe('never')
  })
})

describe('formatDuration', () => {
  it('uses the largest sensible units', () => {
    expect(formatDuration(42)).toBe('42 s')
    expect(formatDuration(75)).toBe('1 min 15 s')
    expect(formatDuration(600)).toBe('10 min')
    expect(formatDuration(3700)).toBe('1 h 1 min')
    expect(formatDuration(-5)).toBe('0 s')
  })
})

describe('formatBytes', () => {
  it('formats file sizes', () => {
    expect(formatBytes(900)).toBe('900 B')
    expect(formatBytes(2048)).toBe('2 KB')
    expect(formatBytes(5 * 1024 * 1024)).toBe('5.0 MB')
  })
})
