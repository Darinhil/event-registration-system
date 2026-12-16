import { eventPhase } from './eventStats'

/**
 * Where a registration stands: 'in' (checked in), 'no-show' (the event is over and they never
 * came) or 'not-in' (not checked in yet, or the event was cancelled so nobody is a no-show).
 */
export const attendanceOf = (checkedIn, event, now = Date.now()) => {
  if (checkedIn) return 'in'
  return event?.status !== 'cancelled' && eventPhase(event, now) === 'past' ? 'no-show' : 'not-in'
}

export const attendanceLabels = { in: 'Checked in', 'no-show': 'No-show', 'not-in': 'Not checked in' }

/** People who missed at least this many of their recent finished events are flagged. */
export const REPEAT_NO_SHOW_MIN = 2

/** "Missed 3 of their last 4 events" for a repeat no-show, otherwise ''. History comes from the backend. */
export const repeatNoShowLabel = (history) => {
  const missed = Number(history?.missed) || 0
  const events = Number(history?.events) || 0
  if (missed < REPEAT_NO_SHOW_MIN) return ''
  return missed === events ? `Missed all of their last ${events} events` : `Missed ${missed} of their last ${events} events`
}
