import { describe, expect, it, vi } from 'vitest'
import { dayDate, dayLabel, dayNumberOf, todayKey } from '../../src/utils/eventDays'

describe('event days', () => {
  it('reads a plain YYYY-MM-DD as that local day, never shifted by time zone', () => {
    const date = dayDate('2026-12-02')
    expect([date.getFullYear(), date.getMonth(), date.getDate(), date.getHours()]).toEqual([2026, 11, 2, 0])
    expect(dayDate('not a date')).toBeNull()
  })

  it('finds a day number in an event', () => {
    const days = [{ date: '2026-12-02', day_number: 1 }, { date: '2026-12-03', day_number: 2 }]
    expect(dayNumberOf(days, '2026-12-03')).toBe(2)
    expect(dayNumberOf(days, '2026-12-04')).toBeNull()
  })

  it('labels a day of a multi-day event with its number', () => {
    expect(dayLabel({ date: '2026-12-03', day_number: 2 })).toMatch(/^Day 2 · /)
    expect(dayLabel({ date: '2026-12-03', day_number: 2 }, { multiDay: false })).not.toMatch(/Day 2/)
  })

  it('gives today in the viewer’s own calendar', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 0, 5, 23, 30))
    expect(todayKey()).toBe('2026-01-05')
    vi.useRealTimers()
  })
})
