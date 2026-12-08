<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AdminLayout from '../../layouts/AdminLayout.vue'
import AppIcon from '../../components/AppIcon.vue'
import { getEventReportAttendees, getReports } from '../../services/adminService'
import { requestErrorMessage } from '../../utils/apiError'
import { formatDate } from '../../utils/formatDate'
import { eventPhase, phaseLabels } from '../../utils/eventStats'
import { checkInParts, dayLabel, formatDay } from '../../utils/eventDays'
import { downloadTablePdf } from '../../utils/pdfDownload'

const route = useRoute()
const router = useRouter()

/**
 * Write rows as a styled .xlsx: bold header, sized columns, autofilter, frozen header row.
 * `extraSheets` ([{ name, headers, rows, widths }]) adds more sheets after the first.
 */
const saveXlsx = async (headers, rows, fileName, sheetName, columnWidths, extraSheets = []) => {
  const XLSX = await import('xlsx')
  const workbook = XLSX.utils.book_new()
  const addSheet = (sheetHeaders, sheetRows, name, widths) => {
    const worksheet = XLSX.utils.aoa_to_sheet([sheetHeaders, ...sheetRows])
    worksheet['!cols'] = widths || sheetHeaders.map(() => ({ wch: 18 }))
    worksheet['!autofilter'] = { ref: `A1:${XLSX.utils.encode_col(sheetHeaders.length - 1)}${sheetRows.length + 1}` }
    worksheet['!freeze'] = { xSplit: 0, ySplit: 1 }
    sheetHeaders.forEach((_, columnIndex) => {
      const cell = worksheet[XLSX.utils.encode_cell({ r: 0, c: columnIndex })]
      if (cell) cell.s = { font: { bold: true, color: { rgb: 'FFFFFF' } }, fill: { fgColor: { rgb: '0B7F62' } }, alignment: { horizontal: 'center' } }
    })
    XLSX.utils.book_append_sheet(workbook, worksheet, name)
  }
  addSheet(headers, rows, sheetName, columnWidths)
  extraSheets.forEach((sheet) => addSheet(sheet.headers, sheet.rows, sheet.name, sheet.widths))
  XLSX.writeFile(workbook, `${fileName}.xlsx`, { cellStyles: true })
}

// Absent only once a day is over; before that people may still arrive.
const dayAbsentLabel = (day) => day.is_past ? Number(day.absent || 0) : 'Day not over'

const excelDate = (value) => (value ? formatDate(value) : '')
const today = () => new Date().toISOString().slice(0, 10)

const loading = ref(true)
const error = ref('')
const reports = ref([])
// Filters live in the URL so they survive a refresh or a trip to another page and back.
const searchQuery = ref(typeof route.query.q === 'string' ? route.query.q : '')
const statusFilter = ref(typeof route.query.status === 'string' ? route.query.status : 'all')
const timingFilter = ref(typeof route.query.when === 'string' ? route.query.when : 'all')
const exporting = ref(false)
const exportingPdf = ref(false)
const notice = ref('')
const exportError = ref('')

const selectedEvent = ref(null)
const detail = ref(null)
const detailLoading = ref(false)
const detailError = ref('')
const attendeeSearch = ref('')
const demographicFilters = ref({ age: '', ethnicity: '', disability: '' })
const attendeePage = ref(1)
const attendeePageSize = 10
// Each day of an event is registered for and attended separately; 'all' shows every day.
const attendeeDay = ref(typeof route.query.day === 'string' ? route.query.day : 'all')
// Who the list shows: 'any' (checked in on at least one day), 'day:<date>' (checked in that day), 'every' (every
// event day), 'none' (no check-in) or 'all' (everyone registered). Combines with the gender filter, the search
// and the day picker. By default only people who checked in are listed: on the chosen day, or on any day.
const checkedInFor = (day) => (day === 'all' ? 'any' : `day:${day}`)
const attendeeShow = ref(typeof route.query.show === 'string' ? route.query.show : checkedInFor(attendeeDay.value))
const attendeeGender = ref(['male', 'female'].includes(route.query.gender) ? route.query.gender : 'all')
const attendeePanel = ref(null)
let detailRequest = 0

const statusLabel = (value) => ({
  published: 'Published',
  closed: 'Closed',
  cancelled: 'Cancelled',
  draft: 'Draft',
}[value] || (value ? value.charAt(0).toUpperCase() + value.slice(1) : 'Unknown'))
// Only offer statuses that actually exist in the report.
const statusOptions = computed(() => [...new Set(reports.value.map((row) => row.status).filter(Boolean))].sort().map((value) => ({ value, label: statusLabel(value) })))
const timingOptions = [
  { value: 'all', label: 'Any time' },
  { value: 'upcoming', label: 'Upcoming' },
  { value: 'ongoing', label: 'Happening now' },
  { value: 'past', label: 'Ended' },
]

const phaseOf = (row) => eventPhase(row)
const hasStarted = (row) => ['ongoing', 'past'].includes(phaseOf(row))
const dateLine = (value) => value ? new Date(value).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }) : 'Date to be confirmed'

const filteredReports = computed(() => {
  const query = searchQuery.value.trim().toLowerCase()
  return reports.value.filter((row) => {
    const haystack = `${row.name} ${row.location || ''} ${statusLabel(row.status)} ${phaseLabels[phaseOf(row)]} ${dateLine(row.starts_at)}`.toLowerCase()
    return (!query || haystack.includes(query))
      && (statusFilter.value === 'all' || row.status === statusFilter.value)
      && (timingFilter.value === 'all' || phaseOf(row) === timingFilter.value)
  })
})
const hasFilters = computed(() => Boolean(searchQuery.value.trim()) || statusFilter.value !== 'all' || timingFilter.value !== 'all')
const clearFilters = () => { searchQuery.value = ''; statusFilter.value = 'all'; timingFilter.value = 'all' }
watch([searchQuery, statusFilter, timingFilter], () => {
  const query = { ...route.query, q: searchQuery.value.trim() || undefined, status: statusFilter.value !== 'all' ? statusFilter.value : undefined, when: timingFilter.value !== 'all' ? timingFilter.value : undefined }
  router.replace({ query }).catch(() => {})
})

// KPI totals use the same rows the table shows, so cards and table always reconcile.
const totals = computed(() => filteredReports.value.reduce((sum, row) => {
  const registrations = Number(row.registrations || 0)
  const checkedIn = Number(row.checked_in || 0)
  const phase = phaseOf(row)
  return {
    events: sum.events + 1,
    upcoming: sum.upcoming + (phase === 'upcoming' || phase === 'draft' || phase === 'unscheduled' ? 1 : 0),
    ongoing: sum.ongoing + (phase === 'ongoing' ? 1 : 0),
    ended: sum.ended + (phase === 'past' ? 1 : 0),
    registrations: sum.registrations + registrations,
    capacity: sum.capacity + Number(row.capacity || 0),
    checked_in: sum.checked_in + checkedIn,
    no_show: sum.no_show + Number(row.no_show || 0),
    startedRegistrations: sum.startedRegistrations + (hasStarted(row) ? registrations : 0),
    startedCheckedIn: sum.startedCheckedIn + (hasStarted(row) ? checkedIn : 0),
    started: sum.started + (hasStarted(row) ? 1 : 0),
  }
}, { events: 0, upcoming: 0, ongoing: 0, ended: 0, registrations: 0, capacity: 0, checked_in: 0, no_show: 0, startedRegistrations: 0, startedCheckedIn: 0, started: 0 }))
// Attendance rate = checked in ÷ registered, for events that have started (future events would drag it to 0).
const overallRate = computed(() => totals.value.startedRegistrations ? Math.round((totals.value.startedCheckedIn / totals.value.startedRegistrations) * 1000) / 10 : null)

const rateTone = (rate) => (Number(rate) >= 70 ? 'good' : Number(rate) >= 40 ? 'mid' : 'low')
const rateWord = { good: 'Strong', mid: 'Moderate', low: 'Low' }
const capacityPercent = (row) => row.capacity ? Math.min(100, Math.round((Number(row.registrations || 0) / Number(row.capacity)) * 100)) : null

const loadReports = async () => {
  loading.value = true
  error.value = ''
  try {
    const { data } = await getReports()
    reports.value = data.data || data || []
    if (statusFilter.value !== 'all' && !reports.value.some((row) => row.status === statusFilter.value)) statusFilter.value = 'all'
    const requested = reports.value.find((row) => String(row.id) === String(route.query.event))
    if (requested && !selectedEvent.value) selectEvent(requested, { scroll: false })
  } catch (requestError) {
    error.value = requestErrorMessage(requestError, 'the reports')
  } finally {
    loading.value = false
  }
}

const flash = (message) => {
  notice.value = message
  setTimeout(() => { if (notice.value === message) notice.value = '' }, 4000)
}

const exportReport = async () => {
  if (exporting.value || !filteredReports.value.length) return
  exporting.value = true
  exportError.value = ''
  try {
    const headers = ['No.', 'Event', 'Starts', 'Ends', 'Location', 'Status', 'Timing', 'Capacity', 'Registrations', 'Checked In', 'Not Checked In', 'No Show', 'Attendance Rate %']
    const rows = filteredReports.value.map((row, index) => [
      index + 1,
      row.name,
      excelDate(row.starts_at),
      excelDate(row.ends_at),
      row.location || '',
      statusLabel(row.status),
      phaseLabels[phaseOf(row)],
      row.capacity ?? '',
      Number(row.registrations || 0),
      Number(row.checked_in || 0),
      Number(row.not_checked_in ?? Math.max(Number(row.registrations || 0) - Number(row.checked_in || 0), 0)),
      row.no_show ?? 'Not ended',
      hasStarted(row) ? Number(row.attendance_rate || 0) : 'Not started',
    ])
    // Registration and attendance are daily, so a second sheet has one row per event per day.
    const dailyRows = filteredReports.value.flatMap((row) => (row.days || []).map((day) => [
      row.name,
      day.date,
      day.day_number ? `Day ${day.day_number}` : '',
      Number(day.registered || 0),
      Number(day.present || 0),
      dayAbsentLabel(day),
      Number(day.not_yet || 0),
      Number(day.rate || 0),
    ]))
    await saveXlsx(headers, rows, `event-reports${hasFilters.value ? '-filtered' : ''}-${today()}`, 'Event Reports', [
      { wch: 5 }, { wch: 36 }, { wch: 20 }, { wch: 20 }, { wch: 30 }, { wch: 12 }, { wch: 14 }, { wch: 10 }, { wch: 13 }, { wch: 11 }, { wch: 14 }, { wch: 11 }, { wch: 17 },
    ], [{
      name: 'Daily Attendance',
      headers: ['Event', 'Date', 'Day', 'Registered', 'Present', 'Absent', 'Not Yet Checked In', 'Attendance Rate %'],
      rows: dailyRows,
      widths: [{ wch: 36 }, { wch: 12 }, { wch: 8 }, { wch: 12 }, { wch: 10 }, { wch: 13 }, { wch: 19 }, { wch: 17 }],
    }])
    flash(`Exported ${rows.length} ${rows.length === 1 ? 'event' : 'events'} to Excel.`)
  } catch {
    exportError.value = 'The Excel file couldn’t be created. Please try again.'
  } finally {
    exporting.value = false
  }
}

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]))
// The event list as shown (search and filters applied), for the PDF file and the print view alike.
const eventsTable = () => ({
  title: 'Event reports',
  subtitle: `${filteredReports.value.length} ${filteredReports.value.length === 1 ? 'event' : 'events'} · ${hasFilters.value ? 'Filtered report' : 'All events'}`,
  headers: ['Event', 'Status', 'Starts', 'Registered', 'Checked in', 'No-show', 'Attendance'],
  rows: filteredReports.value.map((row) => [
    row.name, `${statusLabel(row.status)} · ${phaseLabels[phaseOf(row)]}`, excelDate(row.starts_at),
    Number(row.registrations || 0), Number(row.checked_in || 0), row.no_show == null ? 'Not ended' : Number(row.no_show),
    hasStarted(row) ? `${Number(row.attendance_rate || 0)}%` : 'Not started',
  ]),
})

/** Downloads the event list as a .pdf file straight away (Print needs the browser's "Save as PDF"). */
const exportReportPdf = async () => {
  if (exportingPdf.value || !filteredReports.value.length) return
  exportingPdf.value = true
  exportError.value = ''
  try {
    const table = eventsTable()
    await downloadTablePdf({ ...table, fileName: `event-reports${hasFilters.value ? '-filtered' : ''}-${today()}` })
    flash(`Downloaded a PDF of ${table.rows.length} ${table.rows.length === 1 ? 'event' : 'events'}.`)
  } catch {
    exportError.value = 'This browser couldn’t create the PDF file. Use Print and choose “Save as PDF” instead.'
  } finally {
    exportingPdf.value = false
  }
}

const printReport = () => {
  if (!filteredReports.value.length) return
  exportError.value = ''
  const popup = window.open('', '_blank')
  if (!popup) {
    exportError.value = 'Allow pop-ups to print this report.'
    return
  }
  const { title, subtitle, headers, rows } = eventsTable()
  const rowsHtml = rows.map((values) => `<tr>${values.map((value) => `<td>${escapeHtml(value)}</td>`).join('')}</tr>`).join('')
  popup.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${escapeHtml(title)}</title><style>body{font:14px Arial,sans-serif;color:#152238;padding:24px}h1{font-size:22px}p{color:#64748b}table{width:100%;border-collapse:collapse;margin-top:20px}th,td{padding:10px;text-align:left;border:1px solid #dbe3ec}th{background:#f1f5f9}@media print{body{padding:0}tr{break-inside:avoid}}</style></head><body><h1>${escapeHtml(title)}</h1><p>${escapeHtml(subtitle)}</p><table><thead><tr>${headers.map((header) => `<th>${escapeHtml(header)}</th>`).join('')}</tr></thead><tbody>${rowsHtml}</tbody></table><script>window.onload=()=>{window.print();window.onafterprint=()=>window.close()}<\/script></body></html>`)
  popup.document.close()
}

/* ---------- Per-event attendee report ---------- */

const loadAttendees = async () => {
  if (!selectedEvent.value) return
  const ticket = ++detailRequest
  const eventId = selectedEvent.value.id
  detailLoading.value = true
  detailError.value = ''
  try {
    const { data } = await getEventReportAttendees(eventId)
    // Ignore a slow response for an event the user has already moved away from.
    if (ticket === detailRequest) detail.value = data.data || data
  } catch {
    if (ticket === detailRequest) detailError.value = 'We couldn’t load the attendee list for this event.'
  } finally {
    if (ticket === detailRequest) detailLoading.value = false
  }
}

async function selectEvent(row, { scroll = true } = {}) {
  if (selectedEvent.value?.id === row.id) {
    if (scroll) attendeePanel.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    return
  }
  selectedEvent.value = row
  detail.value = null
  expandedId.value = null
  attendeeSearch.value = ''
  demographicFilters.value = { age: '', ethnicity: '', disability: '' }
  attendeePage.value = 1
  if (String(route.query.event) !== String(row.id)) {
    attendeeDay.value = 'all'
    attendeeShow.value = checkedInFor('all')
    attendeeGender.value = 'all'
  }
  router.replace({ query: { ...route.query, event: row.id } }).catch(() => {})
  const loadingList = loadAttendees()
  if (scroll) {
    await nextTick()
    attendeePanel.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    attendeePanel.value?.focus({ preventScroll: true })
  }
  await loadingList
}
// Row clicks open the report too, but never when the click came from a control inside the row.
const onRowClick = (event, row) => {
  if (event.target.closest('button, a, input, select')) return
  selectEvent(row)
}

const closeAttendees = () => {
  const id = selectedEvent.value?.id
  detailRequest++
  selectedEvent.value = null
  detail.value = null
  expandedId.value = null
  attendeeSearch.value = ''
  demographicFilters.value = { age: '', ethnicity: '', disability: '' }
  attendeePage.value = 1
  attendeeDay.value = 'all'
  attendeeShow.value = checkedInFor('all')
  attendeeGender.value = 'all'
  detailLoading.value = false
  router.replace({ query: { ...route.query, event: undefined, day: undefined, show: undefined, gender: undefined } }).catch(() => {})
  nextTick(() => document.querySelector(`[data-report-action="${id}"]`)?.focus())
}

const reportDays = computed(() => detail.value?.days || [])
const multiDayReport = computed(() => reportDays.value.length > 1)
const selectedReportDay = computed(() => reportDays.value.find((day) => day.date === attendeeDay.value) || null)
// Writes the event too: route.query may not yet show an event selected in the same tick.
watch([attendeeDay, attendeeShow, attendeeGender], ([day, show, gender]) => {
  router.replace({ query: { ...route.query, event: selectedEvent.value?.id ?? undefined, day: day !== 'all' ? day : undefined, show: show !== checkedInFor(day) ? show : undefined, gender: gender !== 'all' ? gender : undefined } }).catch(() => {})
})
// Choosing a day while the list shows who checked in shows who checked in that day (and back on all days).
watch(attendeeDay, (day, previous) => {
  if (attendeeShow.value === checkedInFor(previous)) attendeeShow.value = checkedInFor(day)
})
// Everyone registers once and is expected every day. A person's status on a day is present,
// absent once that day is over, or not yet; "All days" shows each day side by side.
const statusWords = { present: 'Present', absent: 'Absent', not_yet: 'Not yet checked in' }
const statusClass = { present: 'checked', absent: 'absent', not_yet: 'pending' }
const combined = computed(() => attendeeDay.value === 'all' && multiDayReport.value)
// "All days" check-ins list every check-in: one row per person per day they came, so the list matches the
// total (someone who came on Day 1 and Day 2 is listed twice). Other all-days views keep one row per person.
const perCheckIn = computed(() => combined.value && attendeeShow.value === 'any')
const dayGrid = computed(() => combined.value && !perCheckIn.value)
const rowKey = (row) => row.checkInDate ? `${row.id}:${row.checkInDate}` : row.id
// The day shown in the single-day columns: the row's check-in day, the chosen day, or the event's only day.
const shownDate = computed(() => attendeeDay.value !== 'all' ? attendeeDay.value : reportDays.value[0]?.date)
const dayOf = (row, date = row.checkInDate || shownDate.value) => row.days?.[date] || { status: row.checked_in_at ? 'present' : 'not_yet', checked_in_at: row.checked_in_at, checked_in_by: row.checked_in_by }
const daysPresent = (row) => row.days_present ?? reportDays.value.filter((day) => dayOf(row, day.date).status === 'present').length
const isPresent = (row) => combined.value ? daysPresent(row) > 0 : dayOf(row).status === 'present'
// A check-in on a date outside the event's days (its dates were changed later) has no day number.
const dayColumnLabel = (day) => day.day_number ? `Day ${day.day_number}` : formatDay(day.date)
const checkInDayLabel = (row) => {
  const day = reportDays.value.find((item) => item.date === row.checkInDate)
  return day ? dayColumnLabel(day) : formatDay(row.checkInDate)
}
// "Attended every event day" counts the event's own days only.
const eventDayList = computed(() => reportDays.value.filter((day) => day.day_number))

// Gender as the server read it (column, else the form answer); a missing one is never counted as male or female.
const genderWords = { male: 'Male', female: 'Female', other: 'Other' }
const genderLabel = (value) => genderWords[value] || 'Not stated'

const summary = computed(() => {
  const rows = detail.value?.attendees || []
  return { total: rows.length, checked_in: rows.filter(isPresent).length }
})
// Whole-event attendance from the server, whatever the filters.
const stats = computed(() => detail.value?.attendance || null)
const percent = (part, whole) => whole ? Math.round((part / whole) * 100) : 0
const showMatches = {
  all: () => true,
  any: (row) => daysPresent(row) > 0,
  every: (row) => eventDayList.value.length > 0 && eventDayList.value.every((day) => dayOf(row, day.date).status === 'present'),
  none: (row) => daysPresent(row) === 0,
}
const matchesShow = (row, show = attendeeShow.value) => show.startsWith('day:') ? dayOf(row, show.slice(4)).status === 'present' : (showMatches[show] || showMatches.all)(row)
const showOptions = computed(() => {
  const rows = detail.value?.attendees || []
  const option = (value, label) => ({ value, label: `${label} (${rows.filter((row) => matchesShow(row, value)).length})` })
  return [
    multiDayReport.value && attendeeDay.value === 'all'
      ? { value: 'any', label: `All check-ins (${rows.reduce((total, row) => total + daysPresent(row), 0)})` }
      : option('any', multiDayReport.value ? 'Checked in (any day)' : 'Checked in'),
    ...(multiDayReport.value ? reportDays.value.map((day) => option(`day:${day.date}`, `Checked in on ${dayColumnLabel(day)}`)) : []),
    ...(eventDayList.value.length > 1 ? [option('every', 'Checked in every day')] : []),
    option('none', 'Not checked in'),
    option('all', 'Everyone registered'),
  ]
})
// A filter left in the URL for a day this event doesn't have goes back to who checked in.
watch(reportDays, (days) => {
  if (attendeeShow.value.startsWith('day:') && !days.some((day) => `day:${day.date}` === attendeeShow.value)) attendeeShow.value = checkedInFor('all')
})
// The list's usual view: who checked in (on the chosen day). Anything else counts as a filter.
const defaultShow = computed(() => checkedInFor(attendeeDay.value))
// Registered counted the way check-ins are: once per person per day (13 people × 2 days = 26), so "All days"
// compares like with like. The number of people is shown beside it.
// All days added up, once per person per day: the "All days" column, card and the male / female cards.
const allDays = computed(() => {
  const days = reportDays.value
  const sum = (key) => days.reduce((total, day) => total + Number(day[key] || 0), 0)
  const registered = sum('registered') || Number(stats.value?.registered || 0)
  const present = sum('present')
  const dayCount = Math.max(days.length, 1)
  return {
    registered,
    present,
    male: sum('male_present'),
    female: sum('female_present'),
    absent: sum('absent'),
    notYet: sum('not_yet'),
    maleRegistered: Number(stats.value?.male_registered || 0) * dayCount,
    femaleRegistered: Number(stats.value?.female_registered || 0) * dayCount,
    rate: registered ? Math.round((present / registered) * 1000) / 10 : 0,
  }
})
const registeredAllDays = computed(() => allDays.value.registered)
const registeredPeopleNote = computed(() => {
  const people = Number(stats.value?.registered || 0)
  const days = reportDays.value.length
  return `${people} ${people === 1 ? 'person' : 'people'}${days > 1 ? ` × ${days} days` : ''}`
})
// The tabs above the list: everyone registered, or who checked in on all days / one day.
const showingRegistered = computed(() => attendeeShow.value === 'all' && attendeeDay.value === 'all')
const showRegistered = () => { attendeeDay.value = 'all'; attendeeShow.value = 'all' }
const showCheckedIn = (day) => { attendeeDay.value = day; attendeeShow.value = checkedInFor(day) }
const hasAttendeeFilters = computed(() => attendeeShow.value !== defaultShow.value || attendeeGender.value !== 'all' || Boolean(attendeeSearch.value.trim())
  || Object.values(demographicFilters.value).some(Boolean))
const clearAttendeeFilters = () => {
  attendeeShow.value = defaultShow.value
  attendeeGender.value = 'all'
  attendeeSearch.value = ''
  demographicFilters.value = { age: '', ethnicity: '', disability: '' }
}
const expandedId = ref(null)
const toggleProfile = (row) => { expandedId.value = expandedId.value === rowKey(row) ? null : rowKey(row) }
const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase() || '?'
const avatarHue = (name) => Array.from(String(name || '')).reduce((hash, char) => (hash * 31 + char.charCodeAt(0)) % 360, 7)
const profileEntries = (row) => Object.entries(row.profile || {})
const formEntries = (row) => Object.entries(row.form_answers || {})
const hasProfileData = (row) => profileEntries(row).length > 0 || formEntries(row).length > 0

const demographicValue = (row, keys) => {
  const normalize = (value) => String(value || '').trim().toLowerCase().replace(/[_-]+/g, ' ')
  // Whole words: "age" must not match the "Language" question.
  const asks = (label, key) => new RegExp(`(^|[^\\p{L}])${key}([^\\p{L}]|$)`, 'u').test(normalize(label))
  for (const key of keys) {
    const answer = Object.entries(row.form_answers || {}).find(([name, value]) => asks(name, key) && value !== null && value !== '')?.[1]
    if (answer !== undefined) return String(answer).trim()
    const profile = Object.entries(row.profile || {}).find(([name, value]) => normalize(name) === key && value !== null && value !== '')?.[1]
    if (profile !== undefined) {
      if (key === 'disability type') {
        let codes = profile
        if (typeof codes === 'string') {
          try { codes = JSON.parse(codes) } catch { codes = codes.split(/,\s*/) }
        }
        if (Array.isArray(codes)) {
          const availableOptions = detail.value?.demographic_options?.disability || []
          return codes.map((code) => {
            const normalizedCode = String(code).trim().replace(/^\[|\]$/g, '').replace(/^"|"$/g, '')
            return availableOptions.find((option) => option.trim().startsWith(`${normalizedCode}:`)) || normalizedCode
          }).join(', ')
        }
      }
      return String(profile).trim()
    }
  }
  return ''
}
// Gender has its own filter (from the server's reading of the gender field), so it is not repeated here.
const demographicFields = {
  age: ['age group', 'age'],
  ethnicity: ['ethnicity', 'nationality', 'race'],
  disability: ['disability type', 'disability'],
}
const demographicLabels = { age: 'Age', ethnicity: 'Ethnicity', disability: 'Disability' }
const demographicOptions = computed(() => Object.fromEntries(Object.entries(demographicFields).map(([field, keys]) => [
  field,
  [...new Set([
    ...(detail.value?.demographic_options?.[field] || []),
    ...(detail.value?.attendees || []).flatMap((row) => demographicValue(row, keys).split(/,\s*/).filter(Boolean)),
  ])].sort((a, b) => a.localeCompare(b)),
])))

const attendeeRows = computed(() => {
  const query = attendeeSearch.value.trim().toLowerCase()
  const matchesDemographics = (row) => Object.entries(demographicFields).every(([field, keys]) => {
    const selected = demographicFilters.value[field]
    const value = demographicValue(row, keys)
    return !selected || (field === 'disability' ? value.includes(selected) : value === selected)
  })
  const people = (detail.value?.attendees || []).filter((row) => matchesShow(row)
    && (attendeeGender.value === 'all' || row.gender === attendeeGender.value)
    && matchesDemographics(row)
    && (!query || `${row.name} ${row.email} ${row.phone} ${row.registration_code}`.toLowerCase().includes(query)))
  if (!perCheckIn.value) return people
  // Day 1's check-ins, then Day 2's, and so on.
  return reportDays.value.flatMap((day) => people
    .filter((row) => dayOf(row, day.date).status === 'present')
    .map((row) => ({ ...row, checkInDate: day.date })))
})
const listedPeople = computed(() => new Set(attendeeRows.value.map((row) => row.id)).size)
// The table shows ten people at a time; Excel and Print always cover every filtered person.
const attendeePageCount = computed(() => Math.max(1, Math.ceil(attendeeRows.value.length / attendeePageSize)))
const attendeePageRows = computed(() => attendeeRows.value.slice((attendeePage.value - 1) * attendeePageSize, attendeePage.value * attendeePageSize))
const resetAttendeePage = () => { attendeePage.value = 1 }
watch([attendeeSearch, attendeeShow, attendeeGender, attendeeDay], resetAttendeePage)
watch(demographicFilters, resetAttendeePage, { deep: true })
watch(attendeePageCount, (count) => { if (attendeePage.value > count) attendeePage.value = count })

// The filters in words, for the export's summary sheet and file name.
const filterDescription = computed(() => [
  attendeeShow.value !== 'all' ? showOptions.value.find((option) => option.value === attendeeShow.value)?.label.replace(/ \(\d+\)$/, '') : '',
  attendeeGender.value !== 'all' ? genderLabel(attendeeGender.value) : '',
  ...Object.keys(demographicFields).map((field) => demographicFilters.value[field] ? `${demographicLabels[field]}: ${demographicFilters.value[field]}` : ''),
  attendeeSearch.value.trim() ? `search “${attendeeSearch.value.trim()}”` : '',
].filter(Boolean).join(' · '))

/** The filtered list with every day's status, plus a summary sheet of male/female attendance per day. */
const exportAttendeesCsv = async () => {
  const days = reportDays.value
  // One row per check-in in the "All days" check-in list, with that check-in's day first.
  const checkInHeaders = perCheckIn.value ? ['Check-in Day', 'Check-in Date', 'Check-in Time'] : []
  const headers = ['No.', 'Name', 'Gender', ...Object.values(demographicLabels), 'Phone', 'Email', 'Registration Code', ...checkInHeaders, ...days.flatMap((day) => [`${dayColumnLabel(day)} (${day.date})`, `${dayColumnLabel(day)} Check-in Time`]), 'Days Attended']
  const rows = attendeeRows.value.map((row, index) => [
    index + 1, row.name || '', genderLabel(row.gender), ...Object.values(demographicFields).map((keys) => demographicValue(row, keys)),
    row.phone || '', row.email || '', row.registration_code || '',
    ...(perCheckIn.value ? [checkInDayLabel(row), row.checkInDate, checkInParts(dayOf(row).checked_in_at).time] : []),
    ...days.flatMap((day) => [statusWords[dayOf(row, day.date).status], checkInParts(dayOf(row, day.date).checked_in_at).time]),
    daysPresent(row),
  ])
  const widths = [{ wch: 5 }, { wch: 26 }, { wch: 11 }, { wch: 22 }, { wch: 28 }, { wch: 36 }, { wch: 16 }, { wch: 28 }, { wch: 24 }, ...checkInHeaders.map(() => ({ wch: 14 })), ...days.flatMap(() => [{ wch: 20 }, { wch: 16 }]), { wch: 13 }]
  const total = stats.value || {}
  const summaryRows = [
    ['Event', selectedEvent.value?.name || ''],
    ['Exported', new Date().toLocaleString()],
    perCheckIn.value
      ? ['Check-ins in this file', `${rows.length} (${listedPeople.value} people)${filterDescription.value ? ` · ${filterDescription.value}` : ''}`]
      : ['Attendees in this file', `${rows.length}${filterDescription.value ? ` (${filterDescription.value})` : ' (everyone)'}`],
    [],
    ['Whole event', ''],
    ['Registered', total.registered ?? ''],
    ['Attended at least one day (unique)', total.attended ?? ''],
    ['Total check-ins (all days)', total.check_ins ?? ''],
    ['Male attended', `${total.male_attended ?? 0} of ${total.male_registered ?? 0} registered`],
    ['Female attended', `${total.female_attended ?? 0} of ${total.female_registered ?? 0} registered`],
    ['Gender not stated / other (registered)', `${total.unknown_registered ?? 0} / ${total.other_registered ?? 0}`],
    [],
    ['Daily attendance', ...days.map((day) => `${dayColumnLabel(day)} (${day.date})`)],
    ['Registered', ...days.map((day) => day.registered)],
    ['Male present', ...days.map((day) => day.male_present ?? '')],
    ['Female present', ...days.map((day) => day.female_present ?? '')],
    ['Total present', ...days.map((day) => day.present)],
    ['Absent', ...days.map((day) => day.is_past ? day.absent : 'Day not over')],
    ['Not yet checked in', ...days.map((day) => day.not_yet)],
    ['Attendance rate %', ...days.map((day) => day.rate)],
  ]
  const slug = String(selectedEvent.value?.name || `event-${selectedEvent.value?.id}`).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')
  const scope = hasAttendeeFilters.value ? 'filtered' : attendeeShow.value === 'all' ? 'all' : 'checked-in'
  try {
    await saveXlsx(headers, rows, `${slug}-attendance-${scope}-${today()}`, 'Attendees', widths, [{
      name: 'Summary',
      headers: ['Attendance summary', ''],
      rows: summaryRows,
      widths: [{ wch: 36 }, ...days.map(() => ({ wch: 20 })), { wch: 20 }],
    }])
    flash(perCheckIn.value
      ? `Exported ${rows.length} ${rows.length === 1 ? 'check-in' : 'check-ins'} to Excel.`
      : `Exported ${rows.length} ${rows.length === 1 ? 'attendee' : 'attendees'} to Excel.`)
  } catch {
    detailError.value = 'The Excel file couldn’t be created. Please try again.'
  }
}

/** Print the attendee list as shown (day, segment and search applied), e.g. to save as PDF. */
/**
 * The list as shown (day, filters and search applied; every page, not only the ten on screen), for the
 * PDF file and the print view alike.
 */
const reportTable = () => {
  const dayText = combined.value ? 'All days' : selectedReportDay.value && multiDayReport.value ? dayLabel(selectedReportDay.value, { year: true }) : ''
  const cell = (attendance) => `${statusWords[attendance.status]}${attendance.checked_in_at ? ` · ${checkInParts(attendance.checked_in_at).time}` : ''}`
  const totals = stats.value ? `Event: ${stats.value.attended} of ${stats.value.registered} attended (male ${stats.value.male_attended}, female ${stats.value.female_attended}) · ${stats.value.check_ins} check-ins` : ''
  return {
    title: `${selectedEvent.value?.name || 'Event'} — attendance`,
    subtitle: [dayText, perCheckIn.value ? `${attendeeRows.value.length} check-ins (${listedPeople.value} people)` : `${attendeeRows.value.length} listed`, filterDescription.value ? `Showing: ${filterDescription.value}` : '', totals].filter(Boolean).join(' · '),
    headers: ['#', 'Participant', 'Gender', 'Code', 'Phone', ...(dayGrid.value ? [...reportDays.value.map((day) => dayLabel(day)), 'Days'] : [perCheckIn.value ? 'Day' : 'Status', 'Check-in date', 'Check-in time'])],
    rows: attendeeRows.value.map((row, index) => [
      index + 1, row.name || 'Unnamed attendee', genderLabel(row.gender), row.registration_code || '', row.phone || '',
      ...(perCheckIn.value
        ? [checkInDayLabel(row), checkInParts(dayOf(row).checked_in_at).date, checkInParts(dayOf(row).checked_in_at).time]
        : dayGrid.value
        ? [...reportDays.value.map((day) => cell(dayOf(row, day.date))), `${daysPresent(row)} of ${eventDayList.value.length || reportDays.value.length}`]
        : [statusWords[dayOf(row).status], checkInParts(dayOf(row).checked_in_at).date, checkInParts(dayOf(row).checked_in_at).time]),
    ]),
  }
}

/** Downloads the list as a .pdf file straight away (Print needs the browser's "Save as PDF"). */
const downloadingPdf = ref('')
const downloadAttendeesPdf = async () => {
  if (!attendeeRows.value.length || downloadingPdf.value) return
  detailError.value = ''
  downloadingPdf.value = 'Creating PDF…'
  try {
    const table = reportTable()
    const slug = String(selectedEvent.value?.name || `event-${selectedEvent.value?.id}`).replace(/[\\/:*?"<>|]+/g, '').trim()
    const scope = combined.value ? 'all days' : selectedReportDay.value && multiDayReport.value ? dayColumnLabel(selectedReportDay.value) : ''
    const pages = await downloadTablePdf({
      ...table,
      fileName: `${slug} - attendance${scope ? ` - ${scope}` : ''}${hasAttendeeFilters.value ? ' (filtered)' : attendeeShow.value === 'all' ? '' : ' (checked in)'}`,
      onProgress: (done, total) => { downloadingPdf.value = total > 1 ? `Page ${done} of ${total}…` : 'Creating PDF…' },
    })
    flash(`Downloaded a ${pages}-page PDF of ${table.rows.length} ${perCheckIn.value ? (table.rows.length === 1 ? 'check-in' : 'check-ins') : (table.rows.length === 1 ? 'attendee' : 'attendees')}.`)
  } catch {
    detailError.value = 'This browser couldn’t create the PDF file. Use Print and choose “Save as PDF” instead.'
  } finally {
    downloadingPdf.value = ''
  }
}

/** Print the list as shown, e.g. on paper. */
const printAttendees = () => {
  const popup = window.open('', '_blank')
  if (!popup) { detailError.value = 'Allow pop-ups to print this report.'; return }
  const { title, subtitle, headers, rows } = reportTable()
  const rowsHtml = rows.map((values) => `<tr>${values.map((value) => `<td>${escapeHtml(value)}</td>`).join('')}</tr>`).join('')
  popup.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Attendance report</title><style>body{font:14px Arial,sans-serif;color:#152238;padding:24px}h1{font-size:22px;margin:0}p{color:#64748b}table{width:100%;border-collapse:collapse;margin-top:20px}th,td{padding:8px 10px;text-align:left;border:1px solid #dbe3ec}th{background:#f1f5f9}@page{size:landscape}@media print{body{padding:0}tr{break-inside:avoid}}</style></head><body><h1>${escapeHtml(title)}</h1><p>${escapeHtml(subtitle)}</p><table><thead><tr>${headers.map((header) => `<th>${escapeHtml(header)}</th>`).join('')}</tr></thead><tbody>${rowsHtml}</tbody></table><script>window.onload=()=>{window.print();window.onafterprint=()=>window.close()}<\/script></body></html>`)
  popup.document.close()
}

onMounted(loadReports)
</script>

<template>
  <AdminLayout>
    <section class="reports-page rp-page">
      <header class="rp-head">
        <div>
          <h1>Reports</h1>
          <p>Registrations and attendance for your events. Select an event to see who came on each day.</p>
        </div>
        <div class="rp-export-actions" role="group" aria-label="Export the event list">
          <button type="button" class="rp-btn rp-btn--secondary rp-btn--excel" :disabled="loading || exporting || !filteredReports.length" :aria-busy="exporting" :title="hasFilters ? 'Exports only the events matching your filters' : 'Exports every event in the report'" @click="exportReport">
            <AppIcon name="file-spreadsheet" :size="17" />{{ exporting ? 'Exporting…' : 'Excel' }}
          </button>
          <button type="button" class="rp-btn rp-btn--secondary rp-btn--pdf" :disabled="loading || exportingPdf || !filteredReports.length" :aria-busy="exportingPdf" title="Download the event list as a PDF file" aria-label="Download the event list as a PDF file" @click="exportReportPdf">
            <AppIcon name="file-text" :size="17" />{{ exportingPdf ? 'Creating PDF…' : 'PDF' }}
          </button>
          <button type="button" class="rp-btn rp-btn--secondary" :disabled="loading || !filteredReports.length" title="Print the event list" @click="printReport">
            <AppIcon name="printer" :size="17" />Print
          </button>
        </div>
      </header>

      <p v-if="error" class="rp-alert" role="alert">
        <AppIcon name="alert-circle" :size="18" /><span>{{ error }}</span>
        <button type="button" class="rp-btn rp-btn--secondary rp-btn--sm" :disabled="loading" @click="loadReports">{{ loading ? 'Retrying…' : 'Try again' }}</button>
      </p>
      <p v-if="exportError" class="rp-alert" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ exportError }}</span></p>

      <div v-if="loading" class="rp-kpis" aria-busy="true"><div v-for="n in 4" :key="n" class="rp-kpi rp-skeleton" /></div>
      <dl v-else-if="!error" class="rp-kpis">
        <div class="rp-kpi">
          <dt><span class="rp-kpi__icon"><AppIcon name="calendar" :size="18" /></span>Events</dt>
          <dd>{{ totals.events.toLocaleString() }}</dd>
          <p>{{ totals.upcoming }} upcoming · {{ totals.ongoing }} now · {{ totals.ended }} ended</p>
        </div>
        <div class="rp-kpi">
          <dt><span class="rp-kpi__icon"><AppIcon name="users" :size="18" /></span>Registrations</dt>
          <dd>{{ totals.registrations.toLocaleString() }}</dd>
          <p>{{ totals.capacity ? `${Math.round(totals.registrations / totals.capacity * 100)}% of ${totals.capacity.toLocaleString()} spots filled` : 'No capacity limits set' }}</p>
        </div>
        <div class="rp-kpi rp-kpi--in">
          <dt><span class="rp-kpi__icon"><AppIcon name="user-check" :size="18" /></span>Checked in</dt>
          <dd>{{ totals.checked_in.toLocaleString() }}</dd>
          <p>{{ totals.ended ? `${totals.no_show.toLocaleString()} ${totals.no_show === 1 ? 'no-show' : 'no-shows'} at ended events` : 'No events have ended yet' }}</p>
        </div>
        <div class="rp-kpi" :class="overallRate !== null ? `rp-kpi--${rateTone(overallRate)}` : ''">
          <dt><span class="rp-kpi__icon"><AppIcon name="chart-pie" :size="18" /></span>Attendance rate</dt>
          <dd>{{ overallRate === null ? '—' : `${overallRate}%` }}</dd>
          <p :title="'Checked in ÷ registered, counting only events that have started'">{{ overallRate === null ? 'No events have started yet' : `Checked in ÷ registered · ${totals.started} started ${totals.started === 1 ? 'event' : 'events'}` }}</p>
        </div>
      </dl>

      <section class="rp-card rp-events" aria-labelledby="rp-events-title">
        <header class="rp-toolbar">
          <div>
            <h2 id="rp-events-title">Per-event breakdown</h2>
            <p v-if="!loading && !error" aria-live="polite">{{ filteredReports.length }} of {{ reports.length }} {{ reports.length === 1 ? 'event' : 'events' }} · select an event to see its attendees</p>
          </div>
          <div class="rp-filters">
            <label class="rp-search">
              <AppIcon name="search" :size="17" />
              <span class="sr-only">Search events</span>
              <input v-model="searchQuery" type="search" placeholder="Search name, venue, status or date" :disabled="loading" />
            </label>
            <label class="rp-select" :class="{ 'is-active': statusFilter !== 'all' }">
              <span class="sr-only">Filter by status</span>
              <select v-model="statusFilter" :disabled="loading">
                <option value="all">All statuses</option>
                <option v-for="option in statusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </select>
            </label>
            <label class="rp-select" :class="{ 'is-active': timingFilter !== 'all' }">
              <span class="sr-only">Filter by timing</span>
              <select v-model="timingFilter" :disabled="loading">
                <option v-for="option in timingOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </select>
            </label>
            <button v-if="hasFilters" type="button" class="rp-btn rp-btn--text" @click="clearFilters"><AppIcon name="filter-x" :size="16" />Clear</button>
          </div>
        </header>

        <div v-if="loading" class="rp-loading" aria-busy="true"><span class="sr-only" role="status">Loading reports…</span><div v-for="n in 4" :key="n" class="rp-skeleton rp-skeleton--row" /></div>
        <div v-else-if="error" class="rp-state">
          <AppIcon name="alert-circle" :size="26" />
          <strong>Reports unavailable</strong>
          <p>Try again to load the latest report data.</p>
        </div>
        <div v-else-if="!filteredReports.length" class="rp-state">
          <AppIcon :name="hasFilters ? 'search' : 'chart-column'" :size="26" />
          <strong>{{ hasFilters ? 'No events match these filters' : 'No events to report on yet' }}</strong>
          <p>{{ hasFilters ? 'Try a different search, status or time range.' : 'Create an event and collect registrations to see reports here.' }}</p>
          <button v-if="hasFilters" type="button" class="rp-btn rp-btn--secondary" @click="clearFilters"><AppIcon name="filter-x" :size="16" />Clear filters</button>
          <RouterLink v-else to="/admin/events/new" class="rp-btn rp-btn--primary"><AppIcon name="plus" :size="16" />Create event</RouterLink>
        </div>
        <div v-else class="rp-table-wrap" tabindex="0" role="region" aria-label="Event list; scroll to view all events">
          <table class="rp-table">
            <thead>
              <tr>
                <th scope="col">Event</th>
                <th scope="col">Status</th>
                <th scope="col" class="rp-num">Registered</th>
                <th scope="col" class="rp-num">Checked in</th>
                <th scope="col" class="rp-num"><span title="Registered but not checked in, counted once the event has ended">No-show</span></th>
                <th scope="col"><span class="sr-only">Actions</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in filteredReports" :key="row.id" :class="{ 'is-selected': selectedEvent?.id === row.id }" @click="onRowClick($event, row)">
                <td class="rp-cell-event">
                  <strong>{{ row.name }}</strong>
                  <span class="rp-sub"><AppIcon name="pin" :size="13" />{{ row.location || 'Location to be announced' }}</span>
                </td>
                <td data-label="Status">
                  <span class="rp-badge" :class="`rp-badge--${row.status}`">{{ statusLabel(row.status) }}</span>
                  <span class="rp-sub rp-phase" :class="`rp-phase--${phaseOf(row)}`">{{ phaseLabels[phaseOf(row)] }}</span>
                </td>
                <td data-label="Registered" class="rp-num">
                  <strong>{{ Number(row.registrations || 0).toLocaleString() }}</strong>
                  <span v-if="row.capacity" class="rp-sub" :title="`${capacityPercent(row)}% of capacity`">of {{ Number(row.capacity).toLocaleString() }} · {{ capacityPercent(row) }}%</span>
                </td>
                <td data-label="Checked in" class="rp-num">
                  <strong>{{ Number(row.checked_in || 0).toLocaleString() }}</strong>
                  <span v-if="hasStarted(row)" class="rp-sub rp-rate" :class="`is-${rateTone(row.attendance_rate)}`">{{ Number(row.attendance_rate || 0) }}% attended</span>
                </td>
                <td data-label="No-show" class="rp-num">
                  <strong v-if="row.no_show !== null && row.no_show !== undefined">{{ Number(row.no_show).toLocaleString() }}</strong>
                  <span v-else class="rp-sub" title="No-shows are counted once the event has ended">Not ended</span>
                </td>
                <td class="rp-cell-action">
                  <button type="button" class="rp-btn rp-btn--secondary rp-btn--sm" :data-report-action="row.id" title="View attendees" :aria-expanded="selectedEvent?.id === row.id" aria-controls="rp-attendees" @click="selectEvent(row)">
                    <AppIcon name="users" :size="16" /><span class="rp-btn__label">View attendees</span>
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <article v-if="selectedEvent" id="rp-attendees" ref="attendeePanel" tabindex="-1" class="reports-panel attendee-report-panel" aria-labelledby="rp-attendees-title">
        <header class="att-head">
          <div class="att-head__title">
            <h2 id="rp-attendees-title">{{ selectedEvent.name }}</h2>
            <p v-if="detail && !detailLoading" class="att-head__meta"><template v-if="selectedReportDay && multiDayReport">{{ dayLabel(selectedReportDay) }} · </template>{{ summary.checked_in }} {{ combined ? 'attended' : 'present' }} · {{ summary.total }} registered</p>
          </div>
          <div class="att-actions" role="group" aria-label="Export attendance">
            <button type="button" class="rp-btn rp-btn--secondary rp-btn--sm rp-btn--excel" :disabled="detailLoading || !attendeeRows.length" :title="hasAttendeeFilters ? 'Export the filtered attendees, every day, with a summary sheet' : 'Export all attendees, every day, with a summary sheet'" :aria-label="`Export ${hasAttendeeFilters ? 'filtered ' : ''}attendance to Excel`" @click="exportAttendeesCsv"><AppIcon name="file-spreadsheet" :size="17" />Excel</button>
            <button type="button" class="rp-btn rp-btn--secondary rp-btn--sm rp-btn--pdf" :disabled="detailLoading || !attendeeRows.length || Boolean(downloadingPdf)" :aria-busy="Boolean(downloadingPdf)" title="Download the list as shown as a PDF file" aria-label="Download attendance as a PDF file" @click="downloadAttendeesPdf"><AppIcon name="file-text" :size="16" />{{ downloadingPdf || 'PDF' }}</button>
            <button type="button" class="rp-btn rp-btn--secondary rp-btn--sm" :disabled="detailLoading || !attendeeRows.length" title="Print the list as shown" @click="printAttendees"><AppIcon name="printer" :size="16" />Print</button>
            <button type="button" class="att-close" aria-label="Close attendee report" title="Close" @click="closeAttendees"><AppIcon name="x" :size="18" /></button>
          </div>
        </header>

        <!-- Whole-event attendance: unique people and total check-ins are counted separately. -->
        <dl v-if="stats && !detailLoading" class="att-summary" aria-label="Attendance summary">
          <div class="att-stat">
            <dt><span class="att-stat__icon"><AppIcon name="users" :size="16" /></span>Registered</dt>
            <dd>{{ registeredAllDays.toLocaleString() }}</dd>
            <p :title="`${stats.male_registered} male · ${stats.female_registered} female${stats.unknown_registered + stats.other_registered ? ` · ${stats.unknown_registered + stats.other_registered} other or not stated` : ''}`">{{ registeredPeopleNote }}</p>
          </div>
          <div class="att-stat">
            <!-- Counted once per person per day, so it can be higher than the number registered: the breakdown says so. -->
            <dt><span class="att-stat__icon"><AppIcon name="calendar-check" :size="16" /></span>Check-ins (all days)</dt>
            <dd>{{ stats.check_ins.toLocaleString() }}</dd>
            <p v-if="reportDays.length > 1 && reportDays.length <= 3">{{ reportDays.map((day) => `${dayColumnLabel(day)}: ${day.present}`).join(' · ') }} · {{ stats.attended }} {{ stats.attended === 1 ? 'person' : 'people' }}</p>
            <p v-else>{{ stats.attended }} {{ stats.attended === 1 ? 'person' : 'people' }}<template v-if="stats.days > 1"> over {{ stats.days }} days</template></p>
          </div>
          <!-- Male and female check-ins over all days (each day added up), out of those registered × days. -->
          <div class="att-stat att-stat--male" :title="`${stats.male_attended} different ${stats.male_attended === 1 ? 'man' : 'men'} came · ${stats.male_registered} male registered`">
            <dt><span class="att-stat__icon"><AppIcon name="user" :size="16" /></span>{{ multiDayReport ? 'Male (all days)' : 'Male attended' }}</dt>
            <dd>{{ allDays.male.toLocaleString() }}<small>{{ percent(allDays.male, allDays.maleRegistered) }}%</small></dd>
            <p>of {{ allDays.maleRegistered }}<template v-if="multiDayReport"> ({{ stats.male_registered }} × {{ reportDays.length }} days)</template></p>
            <span class="att-meter" role="presentation"><span :style="{ width: `${percent(allDays.male, allDays.maleRegistered)}%` }" /></span>
          </div>
          <div class="att-stat att-stat--female" :title="`${stats.female_attended} different ${stats.female_attended === 1 ? 'woman' : 'women'} came · ${stats.female_registered} female registered`">
            <dt><span class="att-stat__icon"><AppIcon name="user" :size="16" /></span>{{ multiDayReport ? 'Female (all days)' : 'Female attended' }}</dt>
            <dd>{{ allDays.female.toLocaleString() }}<small>{{ percent(allDays.female, allDays.femaleRegistered) }}%</small></dd>
            <p>of {{ allDays.femaleRegistered }}<template v-if="multiDayReport"> ({{ stats.female_registered }} × {{ reportDays.length }} days)</template></p>
            <span class="att-meter" role="presentation"><span :style="{ width: `${percent(allDays.female, allDays.femaleRegistered)}%` }" /></span>
          </div>
        </dl>

        <!-- One column per event day; select a day to show only that day's check-ins below. -->
        <section v-if="reportDays.length && !detailLoading" class="att-daily" aria-labelledby="att-daily-title">
          <h3 id="att-daily-title" class="att-section-title">Daily attendance</h3>
          <div class="att-daily__wrap">
            <table class="att-daily__table">
              <thead>
                <tr>
                  <th scope="col"><span class="sr-only">Attendance</span></th>
                  <th v-for="day in reportDays" :key="day.date" scope="col">
                    <button type="button" class="att-day-btn" :class="{ active: attendeeDay === day.date }" :aria-pressed="attendeeDay === day.date" :title="attendeeDay === day.date ? 'Show all days' : `Show only ${dayLabel(day)}`" @click="attendeeDay = attendeeDay === day.date ? 'all' : day.date">
                      <strong>{{ dayColumnLabel(day) }}<small v-if="day.is_today" class="att-today">Today</small></strong>
                      <span>{{ formatDay(day.date) }}</span>
                    </button>
                  </th>
                  <th v-if="multiDayReport" scope="col" class="att-all-col"><strong>All days</strong><span>total</span></th>
                </tr>
              </thead>
              <tbody>
                <tr><th scope="row">Registered</th><td v-for="day in reportDays" :key="day.date">{{ day.registered }}</td><td v-if="multiDayReport" class="att-all-col">{{ allDays.registered }}</td></tr>
                <tr class="is-male"><th scope="row"><i aria-hidden="true" />Male present</th><td v-for="day in reportDays" :key="day.date">{{ day.male_present ?? '—' }}</td><td v-if="multiDayReport" class="att-all-col">{{ allDays.male }}</td></tr>
                <tr class="is-female"><th scope="row"><i aria-hidden="true" />Female present</th><td v-for="day in reportDays" :key="day.date">{{ day.female_present ?? '—' }}</td><td v-if="multiDayReport" class="att-all-col">{{ allDays.female }}</td></tr>
                <tr class="is-total">
                  <th scope="row">Total present</th>
                  <td v-for="day in reportDays" :key="day.date">
                    <span class="att-total"><b>{{ day.present }}</b><span class="att-rate" role="presentation"><span :style="{ width: `${Math.min(100, day.rate)}%` }" /></span><small>{{ day.rate }}%</small></span>
                  </td>
                  <td v-if="multiDayReport" class="att-all-col">
                    <span class="att-total"><b>{{ allDays.present }}</b><span class="att-rate" role="presentation"><span :style="{ width: `${Math.min(100, allDays.rate)}%` }" /></span><small>{{ allDays.rate }}%</small></span>
                  </td>
                </tr>
                <tr>
                  <th scope="row">Absent</th>
                  <td v-for="day in reportDays" :key="day.date"><span v-if="day.is_past" class="att-tag is-absent">{{ day.absent }} absent</span><span v-else class="att-tag is-pending">{{ day.not_yet }} not yet</span></td>
                  <td v-if="multiDayReport" class="att-all-col"><span v-if="allDays.absent" class="att-tag is-absent">{{ allDays.absent }} absent</span> <span v-if="allDays.notYet" class="att-tag is-pending">{{ allDays.notYet }} not yet</span></td>
                </tr>
              </tbody>
            </table>
          </div>
          <!-- Phones: one card per day instead of a table that scrolls sideways. -->
          <div class="att-daycards" role="group" aria-label="Daily attendance by day">
            <button v-if="multiDayReport" type="button" class="att-daycard att-daycard--all" :class="{ active: attendeeDay === 'all' && !showingRegistered }" :aria-pressed="attendeeDay === 'all' && !showingRegistered" @click="showCheckedIn('all')">
              <span class="att-daycard__head"><strong>All days</strong><span>total</span></span>
              <span class="att-daycard__total"><b>{{ allDays.present }}</b> of {{ allDays.registered }} present · {{ allDays.rate }}%</span>
              <span class="att-rate" role="presentation"><span :style="{ width: `${Math.min(100, allDays.rate)}%` }" /></span>
              <span class="att-daycard__split">
                <span class="is-male"><i aria-hidden="true" />{{ allDays.male }} male</span>
                <span class="is-female"><i aria-hidden="true" />{{ allDays.female }} female</span>
                <span v-if="allDays.absent" class="att-tag is-absent">{{ allDays.absent }} absent</span>
              </span>
            </button>
            <button v-for="day in reportDays" :key="day.date" type="button" class="att-daycard" :class="{ active: attendeeDay === day.date }" :aria-pressed="attendeeDay === day.date" @click="attendeeDay = attendeeDay === day.date ? 'all' : day.date">
              <span class="att-daycard__head"><strong>{{ dayColumnLabel(day) }}</strong><small v-if="day.is_today" class="att-today">Today</small><span>{{ formatDay(day.date) }}</span></span>
              <span class="att-daycard__total"><b>{{ day.present }}</b> of {{ day.registered }} present · {{ day.rate }}%</span>
              <span class="att-rate" role="presentation"><span :style="{ width: `${Math.min(100, day.rate)}%` }" /></span>
              <span class="att-daycard__split">
                <span class="is-male"><i aria-hidden="true" />{{ day.male_present ?? '—' }} male</span>
                <span class="is-female"><i aria-hidden="true" />{{ day.female_present ?? '—' }} female</span>
                <span v-if="day.is_past" class="att-tag is-absent">{{ day.absent }} absent</span>
                <span v-else class="att-tag is-pending">{{ day.not_yet }} not yet</span>
              </span>
            </button>
          </div>
        </section>

        <!-- Quick views of the list, each with its count: everyone registered, then who checked in (all days, then each day). -->
        <div v-if="stats && !detailLoading" class="att-daytabs" role="group" aria-label="Show registered or checked-in attendees">
          <button type="button" class="att-daytab att-daytab--registered" :class="{ active: showingRegistered }" :aria-pressed="showingRegistered" :title="`${registeredAllDays} registered in total · ${registeredPeopleNote}`" @click="showRegistered">
            <span>Registered</span><b>{{ registeredAllDays }}</b>
          </button>
          <template v-if="multiDayReport">
            <!-- All days: the total of the day counts (a person who came twice counts twice); the hover says how many people. -->
            <button type="button" class="att-daytab" :class="{ active: !showingRegistered && attendeeDay === 'all' }" :aria-pressed="!showingRegistered && attendeeDay === 'all'" :title="`${stats.check_ins} check-ins in total · ${stats.attended} ${stats.attended === 1 ? 'person' : 'people'}`" @click="showCheckedIn('all')">
              <span>All days</span><b>{{ stats.check_ins }}</b>
            </button>
            <button v-for="day in reportDays" :key="day.date" type="button" class="att-daytab" :class="{ active: !showingRegistered && attendeeDay === day.date }" :aria-pressed="!showingRegistered && attendeeDay === day.date" :title="`${day.present} checked in on ${dayLabel(day, { year: true })}`" @click="showCheckedIn(day.date)">
              <span>{{ dayColumnLabel(day) }}<small>{{ formatDay(day.date) }}</small></span><b>{{ day.present }}</b>
            </button>
          </template>
          <button v-else type="button" class="att-daytab" :class="{ active: !showingRegistered }" :aria-pressed="!showingRegistered" @click="showCheckedIn('all')">
            <span>Checked in</span><b>{{ stats.attended }}</b>
          </button>
        </div>

        <div v-if="detail && !detailLoading" class="att-filters" role="group" aria-label="Search and filter attendees">
          <label class="att-search" :class="{ 'is-active': attendeeSearch.trim() }">
            <AppIcon name="search" :size="16" />
            <input v-model="attendeeSearch" type="search" placeholder="Search name, phone, email or code" aria-label="Search attendees in this event" />
          </label>
          <label class="att-filter" :class="{ 'is-active': attendeeShow !== defaultShow }">
            <span class="sr-only">Show</span>
            <select v-model="attendeeShow" aria-label="Filter by attendance">
              <option v-for="option in showOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
            </select>
          </label>
          <div class="att-gender" role="group" aria-label="Filter by gender">
            <button v-for="option in [{ value: 'all', label: 'All genders' }, { value: 'male', label: 'Male' }, { value: 'female', label: 'Female' }]" :key="option.value" type="button" :class="[`is-${option.value}`, { active: attendeeGender === option.value }]" :aria-pressed="attendeeGender === option.value" @click="attendeeGender = option.value">{{ option.label }}</button>
          </div>
          <!-- Age, ethnicity and disability, from the form's own choices; shown only when the event collected them. -->
          <template v-for="(label, field) in demographicLabels" :key="field">
            <label v-if="demographicOptions[field].length" class="att-filter att-filter--demographic" :class="{ 'is-active': demographicFilters[field] }">
              <span class="sr-only">Filter by {{ label.toLowerCase() }}</span>
              <select v-model="demographicFilters[field]" :aria-label="`Filter by ${label.toLowerCase()}`">
                <option value="">Any {{ label.toLowerCase() }}</option>
                <option v-for="value in demographicOptions[field]" :key="value" :value="value">{{ value }}</option>
              </select>
            </label>
          </template>
          <span class="att-count" aria-live="polite">
            <template v-if="perCheckIn"><b>{{ attendeeRows.length }}</b> {{ attendeeRows.length === 1 ? 'check-in' : 'check-ins' }} · {{ listedPeople }} {{ listedPeople === 1 ? 'person' : 'people' }}</template>
            <template v-else><b>{{ attendeeRows.length }}</b> of {{ summary.total }} shown</template>
            <button v-if="hasAttendeeFilters" type="button" class="rp-btn rp-btn--text" @click="clearAttendeeFilters"><AppIcon name="filter-x" :size="15" />Clear</button>
          </span>
        </div>

        <p v-if="detailError" class="inline-error attendee-inline-error" role="alert">{{ detailError }} <button type="button" @click="loadAttendees">Retry</button></p>

        <div v-if="detailLoading" class="dynamic-loading" role="status">Loading attendees…</div>

        <div v-else-if="attendeeRows.length" class="reports-table-wrap">
          <table class="att-table">
            <thead>
              <tr>
                <th scope="col">Attendee</th>
                <th scope="col">Gender</th>
                <th scope="col">Contact</th>
                <th scope="col">Code</th>
                <template v-if="dayGrid">
                  <th v-for="day in reportDays" :key="day.date" scope="col">{{ dayColumnLabel(day) }}<small>{{ formatDay(day.date) }}</small></th>
                  <th scope="col">Attended</th>
                </template>
                <template v-else>
                  <th scope="col">{{ perCheckIn ? 'Day' : 'Status' }}</th>
                  <th scope="col">Checked in at</th>
                  <th scope="col">By</th>
                </template>
                <th scope="col"><span class="sr-only">Details</span></th>
              </tr>
            </thead>
            <tbody>
              <template v-for="row in attendeePageRows" :key="rowKey(row)">
                <tr class="attendee-row" :class="{ 'is-expanded': expandedId === rowKey(row) }" @click="toggleProfile(row)">
                  <td>
                    <div class="attendee-name-cell">
                      <span class="table-avatar" :style="{ '--avatar-hue': avatarHue(row.name) }">{{ initials(row.name) }}</span>
                      <strong>{{ row.name || 'Unnamed attendee' }}</strong>
                    </div>
                  </td>
                  <td class="att-gender-cell" data-label="Gender"><span class="gender-tag" :class="`is-${row.gender || 'unknown'}`">{{ genderLabel(row.gender) }}</span></td>
                  <td class="att-contact" data-label="Contact">{{ row.phone || '—' }}<small v-if="row.email">{{ row.email }}</small></td>
                  <td class="att-code" data-label="Code">{{ row.registration_code || row.id }}</td>
                  <template v-if="dayGrid">
                    <td v-for="day in reportDays" :key="day.date" class="att-day-cell" :data-label="`${dayColumnLabel(day)} · ${formatDay(day.date)}`">
                      <!-- The check-in time is in the tooltip, keeping each row to one line (exports include it). -->
                      <span class="checkin-pill" :class="statusClass[dayOf(row, day.date).status]" :title="dayOf(row, day.date).checked_in_at ? `Checked in at ${checkInParts(dayOf(row, day.date).checked_in_at).time}` : ''">{{ statusWords[dayOf(row, day.date).status] }}</span>
                    </td>
                    <td class="att-days-cell" data-label="Attended">
                      <span class="att-days"><b>{{ daysPresent(row) }}</b>/{{ eventDayList.length || reportDays.length }}</span>
                      <span class="att-rate att-rate--sm" role="presentation"><span :style="{ width: `${percent(daysPresent(row), eventDayList.length || reportDays.length)}%` }" /></span>
                    </td>
                  </template>
                  <template v-else>
                    <td v-if="perCheckIn" class="att-day-cell" data-label="Day"><span class="checkin-pill checked">{{ checkInDayLabel(row) }}</span></td>
                    <td v-else class="att-day-cell" data-label="Status"><span class="checkin-pill" :class="statusClass[dayOf(row).status]">{{ statusWords[dayOf(row).status] }}</span></td>
                    <td data-label="Checked in at">{{ dayOf(row).checked_in_at ? formatDate(dayOf(row).checked_in_at) : '—' }}</td>
                    <td data-label="By">{{ dayOf(row).checked_in_at ? (dayOf(row).checked_in_by || 'Self check-in') : '—' }}</td>
                  </template>
                  <td class="attendee-expand-cell"><button type="button" class="attendee-expand-btn" :aria-expanded="expandedId === rowKey(row)" :aria-label="`${expandedId === rowKey(row) ? 'Hide' : 'Show'} details for ${row.name || 'attendee'}`" @click.stop="toggleProfile(row)"><AppIcon :name="expandedId === rowKey(row) ? 'chevron-down' : 'chevron-right'" :size="16" /></button></td>
                </tr>
                <tr v-if="expandedId === rowKey(row)" class="attendee-profile-row">
                  <td :colspan="dayGrid ? 6 + reportDays.length : 8">
                    <div class="attendee-profile">
                      <aside class="profile-id-card">
                        <span class="profile-avatar-lg" :style="{ '--avatar-hue': avatarHue(row.name) }">{{ initials(row.name) }}</span>
                        <div>
                          <strong>{{ row.name || 'Unnamed attendee' }}</strong>
                          <small>{{ row.registration_code || `#${row.id}` }}</small>
                          <span v-for="day in (multiDayReport ? reportDays : reportDays.slice(0, 1))" :key="day.date" class="checkin-pill" :class="statusClass[dayOf(row, day.date).status]">{{ multiDayReport ? `${dayColumnLabel(day)}: ` : '' }}{{ statusWords[dayOf(row, day.date).status] }}</span>
                        </div>
                      </aside>
                      <div class="profile-details">
                        <section>
                          <h4>Contact</h4>
                          <dl>
                            <div><dt>Email</dt><dd>{{ row.email || '—' }}</dd></div>
                            <div><dt>Phone</dt><dd>{{ row.phone || '—' }}</dd></div>
                            <div><dt>Gender</dt><dd>{{ genderLabel(row.gender) }}</dd></div>
                            <div v-if="row.checked_in_at"><dt>Checked in by</dt><dd>{{ row.checked_in_by || 'Self check-in' }}</dd></div>
                          </dl>
                        </section>
                        <section v-if="profileEntries(row).length">
                          <h4>Profile</h4>
                          <dl>
                            <div v-for="[label, value] in profileEntries(row)" :key="label"><dt>{{ label.replace(/_/g, ' ') }}</dt><dd>{{ value }}</dd></div>
                          </dl>
                        </section>
                        <section v-if="formEntries(row).length">
                          <h4>Form answers</h4>
                          <dl>
                            <div v-for="[label, value] in formEntries(row)" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
                          </dl>
                        </section>
                        <p v-if="!hasProfileData(row)" class="profile-empty">No additional profile details were collected for this attendee.</p>
                      </div>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>

        <nav v-if="!detailLoading && attendeeRows.length > attendeePageSize" class="attendee-pagination" aria-label="Attendee pages">
          <button type="button" aria-label="Previous page" :disabled="attendeePage <= 1" @click="attendeePage--"><AppIcon name="chevron-left" :size="16" /></button>
          <span aria-current="page" :aria-label="`Page ${attendeePage} of ${attendeePageCount}`">{{ attendeePage }} / {{ attendeePageCount }}</span>
          <button type="button" aria-label="Next page" :disabled="attendeePage >= attendeePageCount" @click="attendeePage++"><AppIcon name="chevron-right" :size="16" /></button>
          <small>{{ (attendeePage - 1) * attendeePageSize + 1 }}–{{ Math.min(attendeePage * attendeePageSize, attendeeRows.length) }} of {{ attendeeRows.length }}</small>
        </nav>

        <div v-if="!detailLoading && !attendeeRows.length && !detailError" class="event-empty-state">
          <div class="empty-icon"><AppIcon name="users" :size="22" /></div>
          <h3>{{ hasAttendeeFilters ? 'No attendees match these filters' : !summary.total ? 'No attendees yet' : 'No one has checked in yet' }}</h3>
          <p>{{ hasAttendeeFilters ? 'Try a different name, email or code, or clear the filters.' : !summary.total ? 'Attendee registrations for this event will appear here.' : 'People appear here as they check in.' }}</p>
          <button v-if="!hasAttendeeFilters && summary.total && attendeeShow !== 'all'" type="button" class="rp-btn rp-btn--secondary" @click="attendeeShow = 'all'"><AppIcon name="users" :size="16" />Show everyone registered</button>
          <button v-if="hasAttendeeFilters" type="button" class="rp-btn rp-btn--secondary" @click="clearAttendeeFilters"><AppIcon name="filter-x" :size="16" />Clear filters</button>
        </div>
      </article>

      <p class="rp-toast" :class="{ 'is-visible': notice }" role="status" aria-live="polite"><AppIcon v-if="notice" name="check-circle" :size="18" />{{ notice }}</p>
    </section>
  </AdminLayout>
</template>

<style scoped>
/* One set of colours for the whole page: blue = male, pink = female, green = present, red = absent,
   amber = not yet checked in. Dark shades for text (readable on white), lighter ones for bars and dots. */
.reports-page {
  --ink: #0f1c2e; --text: #33475c; --muted: #5f7286; --faint: #8295aa; --line: #e3eaf0; --soft: #f7f9fb;
  --male: #2563eb; --male-text: #1d4ed8; --male-bg: #eff6ff;
  --female: #db2777; --female-text: #be185d; --female-bg: #fdf2f8;
  --present: #10a36f; --present-text: #047857; --present-bg: #e6f7ef;
  --absent: #dc2626; --absent-text: #b42318; --absent-bg: #fdeceb;
  --pending-text: #8a5a06; --pending-bg: #fff4dc;
  display: grid; gap: 18px; max-width: 1280px;
}
.rp-export-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
/* Export buttons: spreadsheet-green Excel, document-red PDF. */
.rp-btn--excel svg { color: #107c41; }
.rp-btn--excel:not(:disabled):hover { border-color: #107c41; background: #eef7f1; color: #0f1c2e; }
.rp-btn--pdf svg { color: #c4314b; }
.rp-btn--pdf:not(:disabled):hover { border-color: #c4314b; background: #fdf1f3; color: #0f1c2e; }
.rp-rate { justify-content: flex-end; font-weight: 600; }
.rp-rate.is-good { color: var(--present-text); }
.rp-rate.is-mid { color: var(--pending-text); }
.rp-rate.is-low { color: var(--absent-text); }

/* ---------- Attendee report panel ---------- */
.reports-panel { min-width: 0; border: 1px solid var(--line); border-radius: 16px; background: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 10px 24px -16px rgba(15, 23, 42, .16); }
.attendee-report-panel { overflow: hidden; scroll-margin-top: 16px; }
.attendee-report-panel:focus { outline: none; }
.att-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 20px; padding: 16px 20px 14px; border-bottom: 1px solid #eef2f6; background: linear-gradient(180deg, #fbfdfc 0%, #fff 100%); }
.att-head__title { min-width: 0; flex: 1 1 320px; }
.att-head h2 { margin: 0; color: var(--ink); font-size: clamp(1.2rem, 2vw, 1.5rem); font-weight: 800; letter-spacing: -.02em; line-height: 1.25; overflow-wrap: anywhere; }
.att-head__meta { margin: 3px 0 0; color: var(--muted); font-size: .9rem; }
.att-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.att-close { display: grid; place-items: center; width: 36px; height: 36px; margin: 0; padding: 0; border: 1px solid var(--line); border-radius: 9px; background: #fff; color: var(--muted); cursor: pointer; }
.att-close:hover { border-color: #f3c1c7; background: #fff6f5; color: var(--absent-text); }
.att-close:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }

/* Summary cards */
.att-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 0; padding: 14px 20px 2px; }
.att-stat { display: flex; flex-direction: column; gap: 2px; min-width: 0; margin: 0; padding: 10px 14px; border: 1px solid var(--line); border-radius: 14px; background: #fff; }
.att-stat dt { display: flex; align-items: center; gap: 8px; color: var(--muted); font-size: .84rem; font-weight: 700; }
.att-stat__icon { display: grid; place-items: center; flex: none; width: 24px; height: 24px; border-radius: 8px; background: #eef2f6; color: var(--text); }
.att-stat dd { display: flex; align-items: baseline; gap: 8px; margin: 2px 0 0; color: var(--ink); font-size: 1.5rem; font-weight: 800; letter-spacing: -.02em; line-height: 1.1; font-variant-numeric: tabular-nums; }
.att-stat dd small { color: var(--muted); font-size: .9rem; font-weight: 700; letter-spacing: 0; }
.att-stat p { margin: 0; color: var(--faint); font-size: .8rem; line-height: 1.4; }
.att-stat--male { border-color: #d6e4fb; background: #f8fbff; }
.att-stat--male .att-stat__icon { background: var(--male-bg); color: var(--male-text); }
.att-stat--male dd { color: var(--male-text); }
.att-stat--female { border-color: #f7d4e5; background: #fffafc; }
.att-stat--female .att-stat__icon { background: var(--female-bg); color: var(--female-text); }
.att-stat--female dd { color: var(--female-text); }
.att-meter { display: block; height: 5px; margin-top: 6px; overflow: hidden; border-radius: 999px; background: #e9eef3; }
.att-meter span { display: block; height: 100%; border-radius: inherit; transition: width .3s ease; }
.att-stat--male .att-meter span { background: var(--male); }
.att-stat--female .att-meter span { background: var(--female); }

/* Section headings */
.att-section-title { margin: 0 0 8px; color: var(--ink); font-size: .95rem; font-weight: 800; }

/* Daily attendance */
.att-daily { padding: 14px 20px 2px; }
.att-daily__wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 14px; }
.att-daily__table { width: 100%; min-width: 0; border-collapse: collapse; font-size: .9rem; }
.att-daily__table th, .att-daily__table td { padding: 7px 12px; border-bottom: 1px solid #eef2f6; text-align: center; white-space: nowrap; font-variant-numeric: tabular-nums; }
.att-daily__table tr:last-child th, .att-daily__table tr:last-child td { border-bottom: 0; }
.att-daily__table thead th { padding: 5px 8px; background: var(--soft); vertical-align: bottom; }
.att-daily__table thead th:first-child { position: sticky; left: 0; z-index: 1; color: var(--faint); font-size: .74rem; font-weight: 800; letter-spacing: .06em; text-align: left; text-transform: uppercase; }
.att-daily__table tbody th { position: sticky; left: 0; background: #fff; color: var(--text); font-size: .86rem; font-weight: 700; text-align: left; }
.att-daily__table tbody th i { display: inline-block; width: 9px; height: 9px; margin-right: 8px; border-radius: 50%; vertical-align: 1px; }
.att-daily__table td { color: var(--text); font-size: .95rem; font-weight: 600; }
.att-daily__table .is-male th i { background: var(--male); }
.att-daily__table .is-male td { color: var(--male-text); font-weight: 700; }
.att-daily__table .is-female th i { background: var(--female); }
.att-daily__table .is-female td { color: var(--female-text); font-weight: 700; }
.att-daily__table .is-total th, .att-daily__table .is-total td { background: #f6fcf9; color: var(--present-text); }
.att-daily__table .att-all-col { border-left: 2px solid var(--line); background: #fafbfc; font-weight: 800; }
.att-daily__table thead .att-all-col { display: table-cell; padding: 5px 12px; background: #eef2f6; line-height: 1.2; }
.att-daily__table thead .att-all-col strong { display: block; color: var(--ink); font-size: .86rem; }
.att-daily__table thead .att-all-col span { color: var(--faint); font-size: .72rem; font-weight: 600; }
.att-daily__table .is-total .att-all-col { background: #ecf8f2; }
.att-daily__table .att-all-col .att-tag + .att-tag { margin-left: 4px; }
.att-total { display: inline-flex; align-items: center; gap: 8px; }
.att-total b { font-size: 1rem; font-weight: 800; }
.att-total small { min-width: 42px; color: var(--muted); font-size: .8rem; font-weight: 700; text-align: left; }
.att-rate { display: inline-block; width: 64px; height: 6px; overflow: hidden; border-radius: 999px; background: #e1ebe6; vertical-align: middle; }
.att-rate span { display: block; height: 100%; border-radius: inherit; background: var(--present); transition: width .3s ease; }
.att-rate--sm { width: 44px; height: 5px; }
.att-tag { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: .78rem; font-weight: 700; white-space: nowrap; }
.att-tag.is-absent { background: var(--absent-bg); color: var(--absent-text); }
.att-tag.is-pending { background: var(--pending-bg); color: var(--pending-text); }
.att-day-btn { display: grid; justify-items: center; gap: 1px; width: 100%; min-width: 100px; margin: 0; padding: 5px 8px; border: 1px solid transparent; border-radius: 10px; background: none; color: var(--muted); font-size: .76rem; font-weight: 600; cursor: pointer; }
.att-day-btn strong { display: flex; align-items: center; gap: 6px; color: var(--ink); font-size: .9rem; }
.att-day-btn:hover { border-color: #a6dccb; background: #f3fbf8; }
.att-day-btn.active { border-color: #0b7f62; background: #ecf8f4; box-shadow: inset 0 0 0 1px #0b7f62; }
.att-today { padding: 1px 7px; border-radius: 999px; background: var(--present-bg); color: var(--present-text); font-size: .68rem; font-weight: 800; }
.att-day-btn:focus-visible, .att-gender button:focus-visible, .att-daycard:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }
.att-daycards { display: none; }

/* Day tabs above the list: how many checked in, per day */
.att-daytabs { display: flex; align-items: stretch; gap: 8px; margin: 14px 20px 0; overflow-x: auto; scrollbar-width: thin; }
.att-daytab { display: flex; flex: 0 0 auto; align-items: center; gap: 10px; margin: 0; padding: 8px 12px; border: 1px solid var(--line); border-radius: 12px; background: #fff; color: var(--text); font-size: .86rem; font-weight: 700; text-align: left; cursor: pointer; }
.att-daytab span { display: grid; line-height: 1.2; }
.att-daytab small { color: var(--faint); font-size: .74rem; font-weight: 600; }
.att-daytab b { min-width: 30px; padding: 3px 8px; border-radius: 999px; background: var(--present-bg); color: var(--present-text); font-size: .9rem; text-align: center; font-variant-numeric: tabular-nums; }
.att-daytab:hover { border-color: #a6dccb; background: #f6fcf9; }
.att-daytab.active { border-color: #0b7f62; background: #0b7f62; color: #fff; }
.att-daytab.active small { color: rgba(255, 255, 255, .8); }
.att-daytab.active b { background: #fff; color: #0b7f62; }
.att-daytab:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }
.att-daytab--registered { margin-right: 6px; }
.att-daytab--registered b { background: #eef2f6; color: var(--ink); }

/* Search and filters */
.att-filters { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 14px 20px 10px; padding: 10px; border: 1px solid var(--line); border-radius: 14px; background: var(--soft); }
.att-search { display: flex; flex: 1 1 260px; align-items: center; gap: 8px; min-width: 0; height: 40px; padding: 0 12px; border: 1px solid #d2dfeb; border-radius: 10px; background: #fff; color: var(--faint); }
.att-search:focus-within, .att-search.is-active { border-color: #0b7f62; box-shadow: 0 0 0 3px rgba(11, 127, 98, .12); color: #0b7f62; }
.att-search input { flex: 1; min-width: 0; height: 100%; margin: 0; padding: 0; border: 0; outline: 0; background: transparent; box-shadow: none; color: var(--ink); font: inherit; font-size: .9rem; }
.att-search input::placeholder { color: var(--faint); }
.att-filter { display: flex; align-items: center; min-width: 0; }
.att-filter select { max-width: 260px; height: 40px; margin: 0; padding: 0 30px 0 12px; border: 1px solid #d2dfeb; border-radius: 10px; background-color: #fff; color: var(--ink); font-size: .88rem; font-weight: 600; text-overflow: ellipsis; }
.att-filter.is-active select { border-color: #0b7f62; background-color: #f1faf6; box-shadow: 0 0 0 2px rgba(11, 127, 98, .12); }
.att-gender { display: inline-flex; padding: 3px; border: 1px solid #d2dfeb; border-radius: 999px; background: #fff; }
.att-gender button { margin: 0; min-height: 32px; padding: 0 14px; border: 0; border-radius: 999px; background: none; color: var(--muted); font-size: .84rem; font-weight: 700; cursor: pointer; }
.att-gender button:not(.active):hover { color: var(--ink); }
.att-gender button.active { background: #ecf8f4; color: #0b7f62; }
.att-gender button.is-male.active { background: var(--male-bg); color: var(--male-text); }
.att-gender button.is-female.active { background: var(--female-bg); color: var(--female-text); }
.att-count { display: inline-flex; align-items: center; gap: 4px; margin-left: auto; color: var(--muted); font-size: .86rem; white-space: nowrap; }
.att-count b { color: var(--ink); }
.att-count .rp-btn--text { min-height: 32px; padding: 0 6px; font-size: .84rem; }

/* Participant table */
.reports-table-wrap { overflow-x: auto; padding: 0 12px; }
.att-table { width: 100%; min-width: 720px; border-collapse: collapse; }
.att-table th { padding: 10px 9px; border-bottom: 1px solid #edf2f6; background: #fafcfd; color: var(--faint); font-size: .72rem; font-weight: 800; letter-spacing: .06em; text-align: left; text-transform: uppercase; white-space: nowrap; }
.att-table th small { display: block; margin-top: 2px; color: #9aabba; font-size: .7rem; font-weight: 500; letter-spacing: 0; text-transform: none; }
.att-table td { padding: 8px 9px; border-bottom: 1px solid #f0f4f7; color: var(--text); font-size: .88rem; vertical-align: middle; }
.att-table tbody tr:last-child td { border-bottom: 0; }
.att-table td strong { display: block; color: var(--ink); font-size: .92rem; }
.att-table td small { display: block; margin-top: 2px; color: var(--faint); font-size: .8rem; }
.att-contact { min-width: 150px; overflow-wrap: anywhere; }
/* Codes are built from the event name and can be long: they wrap only at their hyphens. */
.att-table td.att-code { min-width: 130px; max-width: 170px; color: var(--muted); font-size: .8rem; letter-spacing: .01em; white-space: normal; overflow-wrap: normal; word-break: normal; }
.att-table .attendee-name-cell strong { min-width: 110px; }
.att-days { display: block; color: var(--muted); font-size: .84rem; font-variant-numeric: tabular-nums; }
.att-days b { color: var(--ink); font-size: .95rem; }
.att-days-cell { white-space: nowrap; }
.att-days-cell .att-days { display: inline-block; min-width: 30px; }
.att-days-cell .att-rate { margin-left: 6px; }
/* Status tags: green present, red absent, amber not yet. The global pill capitalises every word. */
.checkin-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: .76rem; font-weight: 700; text-transform: none; white-space: nowrap; }
.checkin-pill.checked { background: var(--present-bg); color: var(--present-text); }
.checkin-pill.absent { background: var(--absent-bg); color: var(--absent-text); }
.checkin-pill.pending { background: var(--pending-bg); color: var(--pending-text); }
.gender-tag { display: inline-block; padding: 3px 10px; border-radius: 999px; background: #eef2f6; color: var(--muted); font-size: .78rem; font-weight: 700; white-space: nowrap; }
.gender-tag.is-male { background: var(--male-bg); color: var(--male-text); }
.gender-tag.is-female { background: var(--female-bg); color: var(--female-text); }
/* The attendee's name stays in view while the day columns scroll sideways. */
.att-table th:first-child, .att-table td:first-child { position: sticky; left: 0; z-index: 1; background: #fff; }
.att-table thead th:first-child { background: #fafcfd; }
.attendee-row { cursor: pointer; transition: background-color .12s ease; }
.attendee-row:hover td, .attendee-row:hover td:first-child { background: #f8fbfd; }
.attendee-row.is-expanded td, .attendee-row.is-expanded td:first-child { background: #f3f8fc; border-bottom-color: transparent; }
.attendee-name-cell { display: flex; align-items: center; gap: 10px; }
.attendee-name-cell .table-avatar { width: 32px; height: 32px; font-size: .64rem; }
.attendee-row:hover .table-avatar { transform: scale(1.06); }
.attendee-expand-cell { width: 40px; text-align: right; }
.attendee-expand-btn { display: grid; place-items: center; width: 32px; height: 32px; margin: 0 0 0 auto; padding: 0; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--muted); cursor: pointer; }
.attendee-expand-btn:hover { border-color: #a6dccb; color: #087a5e; }
.attendee-inline-error { margin: 0 24px 14px; }

/* Expanded attendee details */
.attendee-profile-row td { padding: 0 12px 14px; background: #f3f8fc; border-bottom: 1px solid #f0f4f7; }
.attendee-profile { display: grid; grid-template-columns: 230px minmax(0, 1fr); gap: 18px; padding: 18px; border: 1px solid #dbe7f3; border-radius: 12px; background: #fff; }
.profile-id-card { display: flex; align-items: flex-start; gap: 12px; padding-right: 18px; border-right: 1px solid #edf2f6; }
.profile-avatar-lg { display: grid; place-items: center; flex: 0 0 auto; width: 52px; height: 52px; border-radius: 50%; background: linear-gradient(135deg, hsl(var(--avatar-hue, 217), 78%, 62%), hsl(calc(var(--avatar-hue, 217) + 40), 72%, 48%)); color: #fff; font-size: .95rem; font-weight: 700; letter-spacing: .02em; box-shadow: 0 8px 18px -8px hsl(var(--avatar-hue, 217) 78% 48% / .6); }
.profile-id-card div { display: grid; gap: 5px; justify-items: start; }
.profile-id-card strong { color: var(--ink); font-size: .95rem; }
.profile-id-card small { color: var(--faint); font-size: .78rem; }
.profile-details { display: grid; gap: 14px; }
.profile-details h4 { margin: 0 0 6px; color: #0b7f62; font-size: .7rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
.profile-details dl { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 6px; margin: 0; }
.profile-details dl > div { display: grid; gap: 2px; padding: 8px 11px; border: 1px solid #e9eff6; border-radius: 9px; background: #fbfdff; }
.profile-details dt { color: var(--faint); font-size: .74rem; text-transform: capitalize; }
.profile-details dd { margin: 0; color: var(--ink); font-size: .86rem; font-weight: 600; overflow-wrap: anywhere; }
.profile-empty { margin: 0; color: var(--faint); font-size: .84rem; }

/* Ten attendees per page on screen (Excel, PDF and Print include everyone). */
.attendee-pagination { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 6px 8px; margin: 10px 18px 14px; }
.attendee-pagination button, .attendee-pagination span { display: grid; place-items: center; min-width: 36px; height: 36px; padding: 0 10px; border: 1px solid #e2e9ef; border-radius: 9px; background: #fff; color: #60758a; font-variant-numeric: tabular-nums; }
.attendee-pagination button { cursor: pointer; }
.attendee-pagination button:disabled { color: #b5c1ca; cursor: default; }
.attendee-pagination button:not(:disabled):hover { border-color: #a6dccb; color: #087a5e; }
.attendee-pagination span { border-color: #0b7f62; background: #0b7f62; color: #fff; font-weight: 700; }
.attendee-pagination small { flex-basis: 100%; color: var(--faint); font-size: .8rem; text-align: center; }

/* ---------- Responsive ---------- */
@media (max-width: 1180px) { .att-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 900px) {
  .attendee-profile { grid-template-columns: 1fr; }
  .profile-id-card { padding: 0 0 14px; border-right: 0; border-bottom: 1px solid #edf2f6; }
}
@media (max-width: 720px) {
  .att-head, .att-summary, .att-daily { padding-inline: 14px; }
  .att-head { padding-top: 18px; }
  .att-actions { flex: 1 1 100%; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) 40px; }
  .att-actions .rp-btn { min-width: 0; padding: 0 8px; }
  .att-close { width: 40px; height: 36px; }
  .att-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
  /* Five cards in two columns: the last one takes the full row instead of sitting alone. */
  .att-stat:last-child:nth-child(odd) { grid-column: 1 / -1; }
  .att-stat { padding: 12px; }
  .att-stat dd { font-size: 1.45rem; }
  .att-filters, .att-daytabs { margin-inline: 14px; }
  .att-search, .att-filter, .att-filter select { flex: 1 1 100%; max-width: none; width: 100%; }
  .att-gender { flex: 1 1 100%; }
  .att-gender button { flex: 1; }
  .att-count { margin-left: 0; }

  /* Daily attendance as one card per day. */
  .att-daily__wrap { display: none; }
  .att-daycards { display: grid; gap: 10px; }
  .att-daycard { display: grid; gap: 8px; width: 100%; margin: 0; padding: 12px 14px; border: 1px solid var(--line); border-radius: 14px; background: #fff; color: var(--text); font: inherit; text-align: left; cursor: pointer; }
  .att-daycard.active { border-color: #0b7f62; background: #f3fbf8; box-shadow: inset 0 0 0 1px #0b7f62; }
  .att-daycard--all { background: #fafbfc; }
  .att-daycard__head { display: flex; align-items: center; gap: 8px; color: var(--muted); font-size: .82rem; }
  .att-daycard__head strong { color: var(--ink); font-size: .95rem; }
  .att-daycard__head > span { margin-left: auto; }
  .att-daycard__total { color: var(--muted); font-size: .86rem; }
  .att-daycard__total b { color: var(--present-text); font-size: 1.15rem; }
  .att-daycard .att-rate { width: 100%; }
  .att-daycard__split { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; font-size: .84rem; font-weight: 700; }
  .att-daycard__split i { display: inline-block; width: 8px; height: 8px; margin-right: 6px; border-radius: 50%; }
  .att-daycard__split .is-male { color: var(--male-text); }
  .att-daycard__split .is-male i { background: var(--male); }
  .att-daycard__split .is-female { color: var(--female-text); }
  .att-daycard__split .is-female i { background: var(--female); }
  .att-daycard__split .att-tag { margin-left: auto; }

  /* Participants as cards: name and gender on top, then contact, code and each day's status. */
  .reports-table-wrap { overflow: visible; padding: 0 14px; }
  .att-table { min-width: 0; }
  .att-table, .att-table tbody { display: block; }
  .att-table thead { display: none; }
  .att-table tr.attendee-row { position: relative; display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 10px; margin-bottom: 10px; padding: 12px 54px 12px 12px; border: 1px solid var(--line); border-radius: 14px; background: #fff; }
  .att-table tr.attendee-row.is-expanded { margin-bottom: 0; border-bottom-left-radius: 0; border-bottom-right-radius: 0; }
  .att-table tr.attendee-row td { display: block; padding: 0; border: 0; background: transparent; }
  .att-table th:first-child, .att-table td:first-child { position: static; }
  .attendee-row:hover td, .attendee-row:hover td:first-child, .attendee-row.is-expanded td, .attendee-row.is-expanded td:first-child { background: transparent; }
  .att-table .att-gender-cell { align-self: center; }
  .att-table td[data-label]:not(.att-gender-cell) { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; }
  .att-table td[data-label]:not(.att-gender-cell)::before { content: attr(data-label); flex: 0 0 112px; color: var(--faint); font-size: .76rem; font-weight: 700; }
  .att-table td.att-contact small { flex-basis: 100%; margin: 0 0 0 122px; }
  .att-table td.att-code { max-width: none; }
  .att-table .attendee-expand-cell { position: absolute; top: 12px; right: 12px; width: auto; }
  .att-table tr.attendee-profile-row { display: block; margin-bottom: 10px; }
  .att-table tr.attendee-profile-row td { display: block; padding: 0 0 12px; border: 1px solid var(--line); border-top: 0; border-radius: 0 0 14px 14px; }
  .attendee-profile { padding: 14px; border: 0; }
}
</style>
