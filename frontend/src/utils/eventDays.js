// Registration and check-in are daily: each registration is for one day of its event
// (attendance_date, a YYYY-MM-DD calendar day at the organisation). These helpers format
// those days; they are plain dates, so they are read as local dates, never shifted by time zone.

/** A YYYY-MM-DD day as a local Date at midnight, or null. */
export const dayDate = (value) => {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''))
  return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : null
}

/** "Tue, Dec 2" (or with the year). */
export const formatDay = (value, { year = false, weekday = 'short' } = {}) => {
  const date = dayDate(value)
  return date ? date.toLocaleDateString(undefined, { weekday, month: 'short', day: 'numeric', ...(year ? { year: 'numeric' } : {}) }) : ''
}

/** "Day 2 · Tue, Dec 2" for a day of a multi-day event, the date alone otherwise. */
export const dayLabel = (day, { year = false, multiDay = true } = {}) => {
  if (!day) return ''
  const date = formatDay(day.date, { year })
  return multiDay && day.day_number ? `Day ${day.day_number} · ${date}` : date
}

/** The day number of a date within a list of event days ({ date, day_number }). */
export const dayNumberOf = (days, date) => (days || []).find((day) => day.date === date)?.day_number ?? null

/** Today as YYYY-MM-DD in the viewer's time zone. */
export const todayKey = () => {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

/** Check-in date and time split for reports and exports, in the viewer's local time. */
export const checkInParts = (iso) => {
  const date = iso ? new Date(iso) : null
  if (!date || Number.isNaN(date.getTime())) return { date: '', time: '' }
  return {
    date: date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }),
    time: date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }),
  }
}
