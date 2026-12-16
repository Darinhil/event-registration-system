import { describe, expect, it } from 'vitest'
import { attendanceOf, repeatNoShowLabel } from '../../src/utils/noShows'

const now = Date.parse('2026-06-10T12:00:00Z')
const event = (startsAt, endsAt, status = 'published') => ({ starts_at: startsAt, ends_at: endsAt, status })
const finished = event('2026-06-01T08:00:00Z', '2026-06-01T17:00:00Z')

describe('attendanceOf', () => {
  it('counts someone who checked in as in, whatever the event', () => {
    expect(attendanceOf(true, finished, now)).toBe('in')
  })

  it('only calls someone a no-show once the event is over', () => {
    expect(attendanceOf(false, finished, now)).toBe('no-show')
    expect(attendanceOf(false, event('2026-06-10T08:00:00Z', '2026-06-12T17:00:00Z'), now)).toBe('not-in')
    expect(attendanceOf(false, event('2026-07-01T08:00:00Z', '2026-07-01T17:00:00Z'), now)).toBe('not-in')
  })

  it('never calls anyone a no-show for a cancelled event', () => {
    expect(attendanceOf(false, { ...finished, status: 'cancelled' }, now)).toBe('not-in')
  })
})

describe('repeatNoShowLabel', () => {
  it('flags people who missed two or more of their recent events', () => {
    expect(repeatNoShowLabel({ events: 4, missed: 3 })).toBe('Missed 3 of their last 4 events')
    expect(repeatNoShowLabel({ events: 2, missed: 2 })).toBe('Missed all of their last 2 events')
  })

  it('stays quiet for a single miss or no history', () => {
    expect(repeatNoShowLabel({ events: 5, missed: 1 })).toBe('')
    expect(repeatNoShowLabel(undefined)).toBe('')
  })
})
