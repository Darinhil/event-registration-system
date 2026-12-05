<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AdminLayout from '../../layouts/AdminLayout.vue'
import AppIcon from '../../components/AppIcon.vue'
import { applyAttendeeImport, getAdminEvents, previewAttendeeImport } from '../../services/adminService'
import { dayLabel, formatDay, todayKey } from '../../utils/eventDays'
import { requestErrorMessage } from '../../utils/apiError'

// Matches AttendeeImportService::MAX_ROWS on the server.
const MAX_ROWS = 2000

const route = useRoute()
const router = useRouter()

// ----- 1. Event -----
const events = ref([])
const eventsLoading = ref(true)
const eventsError = ref('')
const selectedEventId = ref('')
const selectedEvent = computed(() => events.value.find((event) => String(event.id) === String(selectedEventId.value)) || null)

const loadEvents = async () => {
  eventsLoading.value = true
  eventsError.value = ''
  try {
    const { data } = await getAdminEvents()
    events.value = (Array.isArray(data) ? data : data?.data || []).filter((event) => event.status !== 'draft')
    const requested = events.value.find((event) => String(event.id) === String(route.query.event))
    if (!selectedEventId.value && events.value.length) selectedEventId.value = (requested || events.value[0]).id
  } catch (error) {
    eventsError.value = requestErrorMessage(error, 'your events')
  } finally {
    eventsLoading.value = false
  }
}

// ----- 2. File and columns -----
// Which spreadsheet column holds each detail. Headers are guessed, and staff can correct them.
const columns = [
  { key: 'full_name', label: 'Full name', match: /name|ឈ្មោះ/i, avoid: /org|event|company|institution|emergency|contact|user\s*name|first|last|sur/i },
  { key: 'phone', label: 'Phone number', match: /phone|tel|mobile|ទូរស័ព្ទ/i, avoid: /emergency/i },
  { key: 'email', label: 'Email', match: /e-?mail|អ៊ីមែល/i, avoid: /emergency/i },
  { key: 'registration_code', label: 'Registration code', match: /code|reg(istration)?\s*(id|no|number)|លេខកូដ/i, avoid: /qr|postal|zip|country/i },
]
const fileInput = ref(null)
const fileName = ref('')
const fileError = ref('')
const reading = ref(false)
const headers = ref([])
const dataRows = ref([]) // { line, cells }: line is the row number in the spreadsheet
const mapping = ref({ full_name: '', phone: '', email: '', registration_code: '' })

const guessColumn = (column) => {
  const index = headers.value.findIndex((header) => column.match.test(header) && !column.avoid.test(header))
  return index === -1 ? '' : String(index)
}

const readFile = async (file) => {
  if (!file) return
  reading.value = true
  fileError.value = ''
  fileName.value = file.name
  headers.value = []
  dataRows.value = []
  try {
    const XLSX = await import('xlsx')
    // CSV is read as text so Khmer survives and "012345678" keeps its leading 0.
    const workbook = /\.csv$/i.test(file.name)
      ? XLSX.read(await file.text(), { type: 'string', raw: true })
      : XLSX.read(await file.arrayBuffer(), { type: 'array' })
    const sheet = workbook.Sheets[workbook.SheetNames[0]]
    const table = sheet ? XLSX.utils.sheet_to_json(sheet, { header: 1, raw: false, defval: '', blankrows: true }) : []
    const count = (cells) => cells.filter((cell) => String(cell).trim() !== '').length
    const filled = (cells) => count(cells) > 0
    // The header is the first row about as wide as the table, so a title line above it is skipped.
    const width = Math.max(0, ...table.slice(0, 20).map(count))
    const headerAt = table.findIndex((cells) => count(cells) >= Math.max(1, Math.ceil(width / 2)))
    if (headerAt === -1) throw new Error('The file is empty.')
    // Row numbers as Excel shows them, even when the sheet doesn't start at row 1.
    const firstLine = XLSX.utils.decode_range(sheet['!ref'] || 'A1').s.r + 1
    headers.value = table[headerAt].map((cell, index) => String(cell).trim() || `Column ${index + 1}`)
    dataRows.value = table.slice(headerAt + 1).map((cells, index) => ({ line: firstLine + headerAt + index + 1, cells })).filter((row) => filled(row.cells))
    if (!dataRows.value.length) throw new Error('The file has a header row but no people under it.')
    if (dataRows.value.length > MAX_ROWS) throw new Error(`The file has ${dataRows.value.length} people; at most ${MAX_ROWS} can be checked at once. Split it into smaller files.`)
    mapping.value = Object.fromEntries(columns.map((column) => [column.key, guessColumn(column)]))
  } catch (error) {
    fileError.value = error?.message && !/^Unsupported|^Corrupted/i.test(error.message) ? error.message : 'We couldn’t read that file. Use an Excel (.xlsx, .xls) or CSV file with a header row.'
    headers.value = []
    dataRows.value = []
  } finally {
    reading.value = false
  }
}
const onFile = (event) => readFile(event.target.files?.[0])
const onDrop = (event) => readFile(event.dataTransfer?.files?.[0])
const clearFile = () => {
  fileName.value = ''
  headers.value = []
  dataRows.value = []
  fileError.value = ''
  if (fileInput.value) fileInput.value.value = ''
}

const downloadTemplate = async () => {
  const XLSX = await import('xlsx')
  const sheet = XLSX.utils.aoa_to_sheet([['Full name', 'Phone number', 'Email', 'Registration code'], ['Sok Dara', '012 345 678', 'dara@example.com', '']])
  sheet['!cols'] = [{ wch: 26 }, { wch: 18 }, { wch: 28 }, { wch: 22 }]
  const workbook = XLSX.utils.book_new()
  XLSX.utils.book_append_sheet(workbook, sheet, 'People')
  XLSX.writeFile(workbook, 'attendee-import-template.xlsx')
}

const cell = (row, key) => mapping.value[key] === '' ? '' : String(row.cells[Number(mapping.value[key])] ?? '').trim()
const payloadRows = computed(() => dataRows.value
  .map((row) => ({ row: row.line, ...Object.fromEntries(columns.map((column) => [column.key, cell(row, column.key) || null])) }))
  .filter((row) => columns.some((column) => row[column.key])))
const mappedCount = computed(() => columns.filter((column) => mapping.value[column.key] !== '').length)
const sampleRows = computed(() => dataRows.value.slice(0, 3))
const canCheck = computed(() => selectedEventId.value && payloadRows.value.length && mappedCount.value && !reading.value)

// ----- 3. Report -----
const statusInfo = {
  matched: { label: 'Matched', tone: 'ok', hint: 'Registered, and can be checked in.' },
  issue: { label: 'Registration issue', tone: 'warn', hint: 'Registered, but something stops or complicates check-in.' },
  duplicate: { label: 'Duplicate', tone: 'warn', hint: 'Registered more than once, or listed twice in the file.' },
  review: { label: 'Needs review', tone: 'info', hint: 'A possible match that needs a person to confirm it.' },
  not_found: { label: 'Not found', tone: 'error', hint: 'No registration for this event.' },
  invalid: { label: 'Invalid row', tone: 'error', hint: 'Nothing usable to match on.' },
}
const statuses = Object.keys(statusInfo)
const report = ref(null)
const checking = ref(false)
const checkError = ref('')
const filter = ref('all')
const visibleCount = ref(100)

const runCheck = async ({ keepFilter = false } = {}) => {
  if (!canCheck.value) return
  checking.value = true
  checkError.value = ''
  try {
    const { data } = await previewAttendeeImport(selectedEventId.value, { rows: payloadRows.value })
    report.value = data.data
    if (!keepFilter) filter.value = 'all'
    visibleCount.value = 100
    if (!checkInDate.value && dayOptions.value.some((day) => day.date === report.value.check_in_day)) checkInDate.value = report.value.check_in_day
  } catch (error) {
    checkError.value = error?.response?.status === 422
      ? Object.values(error.response.data?.errors || {}).flat()[0] || error.response.data?.message
      : requestErrorMessage(error, 'the match results')
  } finally {
    checking.value = false
  }
}

const filteredRows = computed(() => (report.value?.rows || []).filter((row) => filter.value === 'all' || row.status === filter.value))
const shownRows = computed(() => filteredRows.value.slice(0, visibleCount.value))
watch(filter, () => { visibleCount.value = 100 })

const dayName = (date) => {
  const day = report.value?.days?.find((item) => item.date === date)
  return day ? dayLabel(day, { multiDay: report.value.days.length > 1 }) : formatDay(date)
}
const attendance = (registration) => registration?.checked_in_days?.length ? registration.checked_in_days.map(dayName).join(', ') : 'Not checked in'
const fromFile = (row) => [row.input.phone, row.input.email, row.input.registration_code].filter(Boolean).join(' · ')
const matchedOn = (candidate) => (candidate.matched_on || []).map((key) => key.replace('_', ' ')).join(', ')

const exportReport = async () => {
  if (!report.value) return
  const XLSX = await import('xlsx')
  const header = ['Row', 'Result', 'Name (file)', 'Phone (file)', 'Email (file)', 'Registration code (file)', 'Registration code', 'Registered name', 'Registered phone', 'Registered email', 'Registered from account', 'Checked in', 'Why', 'Notes', 'Possible matches']
  const rows = report.value.rows.map((row) => [
    row.row, statusInfo[row.status]?.label || row.status, row.input.full_name, row.input.phone, row.input.email, row.input.registration_code,
    row.registration?.registration_code, row.registration?.full_name, row.registration?.phone, row.registration?.email, row.registration?.account,
    row.registration ? attendance(row.registration) : '', row.reasons.join(' '), row.warnings.join(' '),
    row.candidates.map((candidate) => `${candidate.full_name || '—'} (${candidate.registration_code || `#${candidate.id}`}; ${matchedOn(candidate)})`).join('; '),
  ])
  const sheet = XLSX.utils.aoa_to_sheet([header, ...rows])
  sheet['!cols'] = header.map((_, index) => ({ wch: index >= 12 ? 60 : index === 0 ? 6 : 20 }))
  sheet['!autofilter'] = { ref: `A1:${XLSX.utils.encode_col(header.length - 1)}${rows.length + 1}` }
  const summary = XLSX.utils.aoa_to_sheet([
    ['Event', selectedEvent.value?.name || ''], ['File', fileName.value], ['Checked', new Date().toLocaleString()], [],
    ['Result', 'People'], ...statuses.map((status) => [statusInfo[status].label, report.value.summary[status] || 0]), ['Total', report.value.summary.total],
  ])
  summary['!cols'] = [{ wch: 22 }, { wch: 40 }]
  const workbook = XLSX.utils.book_new()
  XLSX.utils.book_append_sheet(workbook, summary, 'Summary')
  XLSX.utils.book_append_sheet(workbook, sheet, 'People')
  const base = String(selectedEvent.value?.name || 'event').replace(/[\\/:*?"<>|]+/g, '').trim() || 'event'
  XLSX.writeFile(workbook, `${base}-import-report-${todayKey()}.xlsx`)
}

// ----- 4. Apply -----
// Only rows the server matched to exactly one registration with confidence are changed.
const applicableCount = computed(() => (report.value?.rows || []).filter((row) => row.can_apply).length)
const dayOptions = computed(() => (report.value?.days || []).filter((day) => day.date <= todayKey()))
const checkInDate = ref('')
const fillMissing = ref(false)
const confirming = ref(false)
const applying = ref(false)
const applyError = ref('')
const applyResult = ref(null)

const applyChanges = async () => {
  if (!applicableCount.value || applying.value) return
  applying.value = true
  applyError.value = ''
  try {
    const { data } = await applyAttendeeImport(selectedEventId.value, { rows: payloadRows.value, check_in_date: checkInDate.value || null, fill_missing_contact: fillMissing.value })
    applyResult.value = { ...data.data.summary, day: checkInDate.value }
    confirming.value = false
    await runCheck({ keepFilter: true })
  } catch (error) {
    applyError.value = error?.response?.status === 422
      ? Object.values(error.response.data?.errors || {}).flat()[0] || error.response.data?.message
      : error?.response?.status === 403 ? 'Only the event’s organizer can apply changes.' : requestErrorMessage(error, 'the changes')
  } finally {
    applying.value = false
  }
}

// A different event, file or column choice makes the report out of date.
watch([selectedEventId, payloadRows], () => {
  report.value = null
  applyResult.value = null
  confirming.value = false
  checkError.value = ''
  applyError.value = ''
})
watch(selectedEventId, (id) => {
  checkInDate.value = ''
  if (id && String(route.query.event) !== String(id)) router.replace({ query: { ...route.query, event: id } }).catch(() => {})
})

onMounted(loadEvents)
</script>

<template>
  <AdminLayout>
    <section class="ck-page im-import">
      <header class="ck-header">
        <div>
          <h1>Import &amp; match attendees</h1>
          <p>Check a list of people from Excel or CSV against an event’s registrations, and find who can’t check in and why.</p>
        </div>
        <RouterLink :to="{ path: '/admin/check-ins', query: selectedEventId ? { event: selectedEventId } : {} }" class="ck-btn ck-btn--ghost ck-btn--sm"><AppIcon name="arrow-left" :size="16" />Check-in desk</RouterLink>
      </header>

      <p v-if="eventsError" class="ck-alert ck-alert--error" role="alert">
        <AppIcon name="alert-circle" :size="18" /><span>{{ eventsError }}</span>
        <button type="button" class="ck-btn ck-btn--ghost ck-btn--sm" :disabled="eventsLoading" @click="loadEvents">Try again</button>
      </p>

      <!-- 1 + 2: event and file -->
      <section class="ck-card im-import__setup" aria-label="Event and file">
        <div class="im-import__field">
          <label for="im-event" class="ck-label"><span class="ck-step">1</span>Event</label>
          <div class="ck-select">
            <select id="im-event" v-model="selectedEventId" :disabled="eventsLoading || !events.length">
              <option v-if="eventsLoading" value="">Loading events…</option>
              <option v-else-if="!events.length" value="">No published events</option>
              <option v-for="event in events" :key="event.id" :value="event.id">{{ event.name }}</option>
            </select>
            <AppIcon name="chevron-down" :size="18" />
          </div>
        </div>

        <div class="im-import__field">
          <span class="ck-label"><span class="ck-step">2</span>List of people</span>
          <label v-if="!fileName || fileError" class="im-drop" @dragover.prevent @drop.prevent="onDrop">
            <input ref="fileInput" type="file" accept=".xlsx,.xls,.csv" class="im-visually-hidden" @change="onFile" />
            <AppIcon name="upload" :size="24" />
            <strong>{{ reading ? 'Reading file…' : 'Choose an Excel or CSV file' }}</strong>
            <span class="ck-hint">or drop it here · one person per row, with a header row · up to {{ MAX_ROWS }} people</span>
          </label>
          <div v-else class="im-file">
            <AppIcon name="file-spreadsheet" :size="20" />
            <span><strong>{{ fileName }}</strong><small>{{ dataRows.length }} {{ dataRows.length === 1 ? 'person' : 'people' }}</small></span>
            <button type="button" class="ck-btn ck-btn--ghost ck-btn--sm" @click="clearFile">Choose another file</button>
          </div>
          <p v-if="fileError" class="ck-alert ck-alert--error" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ fileError }}</span></p>
          <button type="button" class="ck-link" @click="downloadTemplate"><AppIcon name="download" :size="15" />Download a template</button>
        </div>
      </section>

      <!-- Columns -->
      <section v-if="headers.length" class="ck-card im-import__columns" aria-labelledby="im-columns-title">
        <header>
          <h2 id="im-columns-title">Which columns are which?</h2>
          <p class="ck-hint">People are matched by phone number first; name and email confirm it. A registration code is the surest match.</p>
        </header>
        <div class="im-import__mapping">
          <div v-for="column in columns" :key="column.key" class="im-import__field">
            <label :for="`im-col-${column.key}`" class="ck-label">{{ column.label }}</label>
            <div class="ck-select">
              <select :id="`im-col-${column.key}`" v-model="mapping[column.key]">
                <option value="">— Not in this file —</option>
                <option v-for="(header, index) in headers" :key="index" :value="String(index)">{{ header }}</option>
              </select>
              <AppIcon name="chevron-down" :size="18" />
            </div>
          </div>
        </div>
        <p v-if="!mapping.phone && mappedCount" class="ck-alert ck-alert--warn"><AppIcon name="info" :size="18" /><span>Without a phone column, matches rely on name and email, so more people will need review.</span></p>
        <div class="im-table-wrap">
          <table class="im-table im-table--sample">
            <caption class="ck-hint">First rows as they will be read</caption>
            <thead><tr><th>Row</th><th v-for="column in columns" :key="column.key">{{ column.label }}</th></tr></thead>
            <tbody>
              <tr v-for="row in sampleRows" :key="row.line"><td>{{ row.line }}</td><td v-for="column in columns" :key="column.key">{{ cell(row, column.key) || '—' }}</td></tr>
            </tbody>
          </table>
        </div>
        <div class="ck-actions">
          <button type="button" class="ck-btn ck-btn--primary ck-btn--lg" :disabled="!canCheck || checking" :aria-busy="checking" @click="runCheck()">
            <span v-if="checking" class="ck-spinner ck-spinner--light" aria-hidden="true" /><AppIcon v-else name="search" :size="18" />{{ checking ? 'Matching…' : `Match ${payloadRows.length} ${payloadRows.length === 1 ? 'person' : 'people'} against registrations` }}
          </button>
        </div>
        <p class="ck-hint">Matching only reads registrations. Nothing changes until you apply it below.</p>
        <p v-if="checkError" class="ck-alert ck-alert--error" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ checkError }}</span></p>
      </section>

      <!-- 3: report -->
      <section v-if="report" class="ck-card im-import__report" aria-labelledby="im-report-title">
        <header class="im-import__report-head">
          <h2 id="im-report-title">Match report</h2>
          <button type="button" class="ck-btn ck-btn--ghost ck-btn--sm" @click="exportReport"><AppIcon name="download" :size="16" />Export report (.xlsx)</button>
        </header>

        <div class="im-summary" role="group" aria-label="Filter by result">
          <button type="button" class="im-summary__item" :class="{ 'is-active': filter === 'all' }" :aria-pressed="filter === 'all'" @click="filter = 'all'">
            <span>All</span><strong>{{ report.summary.total }}</strong>
          </button>
          <button v-for="status in statuses" :key="status" type="button" class="im-summary__item" :class="[`is-${statusInfo[status].tone}`, { 'is-active': filter === status }]" :aria-pressed="filter === status" :title="statusInfo[status].hint" :disabled="!report.summary[status]" @click="filter = status">
            <span>{{ statusInfo[status].label }}</span><strong>{{ report.summary[status] || 0 }}</strong>
          </button>
        </div>
        <p v-if="filter !== 'all'" class="ck-hint">{{ statusInfo[filter].hint }}</p>

        <div class="im-table-wrap">
          <table class="im-table">
            <thead><tr><th>Row</th><th>From the file</th><th>Result</th><th>Registration</th><th>Why</th></tr></thead>
            <tbody>
              <tr v-for="row in shownRows" :key="row.row">
                <td class="im-table__num">{{ row.row }}</td>
                <td><strong>{{ row.input.full_name || '—' }}</strong><small>{{ fromFile(row) }}</small></td>
                <td><span class="im-status" :class="`is-${statusInfo[row.status].tone}`">{{ statusInfo[row.status].label }}</span></td>
                <td>
                  <template v-if="row.registration">
                    <strong>{{ row.registration.full_name || '—' }}</strong>
                    <small>{{ [row.registration.registration_code || 'No code', row.registration.phone, row.registration.email].filter(Boolean).join(' · ') }}</small>
                    <small :class="{ 'is-in': row.registration.checked_in_today }">{{ attendance(row.registration) }}</small>
                  </template>
                  <ul v-else-if="row.candidates.length" class="im-candidates">
                    <li v-for="candidate in row.candidates" :key="candidate.id">
                      <strong>{{ candidate.full_name || '—' }}</strong>
                      <small>{{ [candidate.registration_code || `#${candidate.id}`, candidate.phone, matchedOn(candidate) && `matches ${matchedOn(candidate)}`].filter(Boolean).join(' · ') }}</small>
                    </li>
                  </ul>
                  <span v-else class="ck-muted">—</span>
                </td>
                <td>
                  <ul class="im-reasons">
                    <li v-for="reason in row.reasons" :key="reason">{{ reason }}</li>
                    <li v-for="warning in row.warnings" :key="warning" class="is-note">{{ warning }}</li>
                    <li v-if="row.registration && !row.duplicate_of_row" class="is-note">Matched on {{ matchedOn(row.registration) }}.</li>
                  </ul>
                </td>
              </tr>
              <tr v-if="!shownRows.length"><td colspan="5" class="ck-muted">No rows with this result.</td></tr>
            </tbody>
          </table>
        </div>
        <button v-if="filteredRows.length > shownRows.length" type="button" class="ck-link" @click="visibleCount += 100">Show {{ Math.min(100, filteredRows.length - shownRows.length) }} more of {{ filteredRows.length - shownRows.length }}</button>
      </section>

      <!-- 4: apply -->
      <section v-if="report" class="ck-card im-import__apply" aria-labelledby="im-apply-title">
        <h2 id="im-apply-title">Apply to confident matches</h2>
        <p>
          Only the <b>{{ applicableCount }}</b> {{ applicableCount === 1 ? 'person' : 'people' }} matched to exactly one registration are changed.
          Duplicates, rows needing review, people not found and invalid rows are never changed. Check them at the desk.
        </p>
        <div class="im-import__options">
          <div class="im-import__field">
            <label for="im-day" class="ck-label">Check them in for</label>
            <div class="ck-select">
              <select id="im-day" v-model="checkInDate" :disabled="!dayOptions.length">
                <option value="">Don’t check anyone in</option>
                <option v-for="day in dayOptions" :key="day.date" :value="day.date">{{ dayLabel(day, { year: true, multiDay: report.days.length > 1 }) }}</option>
              </select>
              <AppIcon name="chevron-down" :size="18" />
            </div>
            <span class="ck-hint">One check-in per person per day. Anyone already checked in that day is skipped, and other days aren’t touched.</span>
          </div>
          <label class="im-check">
            <input v-model="fillMissing" type="checkbox" />
            <span><strong>Fill in a missing phone number or email</strong><small>Only where the registration has none. Existing details are never overwritten.</small></span>
          </label>
        </div>

        <div v-if="!confirming" class="ck-actions">
          <button type="button" class="ck-btn ck-btn--primary ck-btn--lg" :disabled="!applicableCount || (!checkInDate && !fillMissing)" @click="confirming = true">
            <AppIcon name="user-check" :size="18" />Apply to {{ applicableCount }} {{ applicableCount === 1 ? 'person' : 'people' }}
          </button>
        </div>
        <div v-else class="ck-alert ck-alert--warn ck-alert--block" role="alertdialog" aria-labelledby="im-confirm-title">
          <AppIcon name="alert-circle" :size="18" />
          <div>
            <strong id="im-confirm-title">Apply to {{ applicableCount }} {{ applicableCount === 1 ? 'person' : 'people' }}?</strong>
            <p>
              <template v-if="checkInDate">They will be checked in for {{ dayName(checkInDate) }}. </template>
              <template v-if="fillMissing">Missing phone numbers and emails will be filled in. </template>
              Registrations without a code or QR token will get one.
            </p>
            <div class="ck-actions">
              <button type="button" class="ck-btn ck-btn--primary ck-btn--sm" :disabled="applying" @click="applyChanges">{{ applying ? 'Applying…' : 'Yes, apply' }}</button>
              <button type="button" class="ck-btn ck-btn--ghost ck-btn--sm" :disabled="applying" @click="confirming = false">Cancel</button>
            </div>
          </div>
        </div>
        <p v-if="applyError" class="ck-alert ck-alert--error" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ applyError }}</span></p>
        <p v-if="applyResult" class="ck-alert ck-alert--ok" role="status">
          <AppIcon name="check-circle" :size="18" />
          <span>
            Done.
            <template v-if="applyResult.day">{{ applyResult.checked_in }} checked in for {{ dayName(applyResult.day) }}<template v-if="applyResult.already_checked_in">; {{ applyResult.already_checked_in }} were already checked in</template>. </template>
            <template v-if="applyResult.updated">{{ applyResult.updated }} {{ applyResult.updated === 1 ? 'registration was' : 'registrations were' }} completed. </template>
            {{ applyResult.skipped }} {{ applyResult.skipped === 1 ? 'row was' : 'rows were' }} left unchanged. The report above is up to date.
          </span>
        </p>
      </section>
    </section>
  </AdminLayout>
</template>
