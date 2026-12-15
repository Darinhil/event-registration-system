<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AdminLayout from '../../layouts/AdminLayout.vue'
import AppIcon from '../../components/AppIcon.vue'
import api from '../../services/api'
import { saveBlob } from '../../utils/staffRequestForm'
import { ACTION_GROUPS, actionLabel, actionTone, detailLines } from '../../utils/activityLabels'
import { roleLabel } from '../../utils/staffRoles'

// Who changed what, for Master Admins. Filters live in the address, so "History" links from Admin Accounts open filtered.
const route = useRoute()
const router = useRouter()
const KEYS = ['q', 'person', 'action', 'from', 'to']
const filters = reactive(Object.fromEntries(KEYS.map((key) => [key, typeof route.query[key] === 'string' ? route.query[key] : ''])))
const activeFilters = () => Object.fromEntries(KEYS.filter((key) => filters[key]).map((key) => [key, filters[key]]))
const hasFilters = computed(() => KEYS.some((key) => filters[key]))
const clearFilters = () => KEYS.forEach((key) => { filters[key] = '' })

const rows = ref([])
const meta = ref(null)
const loading = ref(true)
const loadingMore = ref(false)
const error = ref('')
let ticket = 0
const load = async ({ more = false } = {}) => {
  const current = ++ticket
  if (more) loadingMore.value = true
  else { loading.value = true; error.value = '' }
  try {
    const page = more ? (meta.value?.current_page || 0) + 1 : 1
    const { data } = await api.get('/admin/activity', { params: { ...activeFilters(), page } })
    if (current !== ticket) return
    rows.value = more ? [...rows.value, ...data.data] : data.data
    meta.value = data.meta
  } catch (e) {
    if (current !== ticket) return
    error.value = e.response?.status === 422 ? 'Check the dates: “To” can’t be before “From”.' : 'We couldn’t load the activity log. Check your connection and try again.'
  } finally {
    if (current === ticket) { loading.value = false; loadingMore.value = false }
  }
}

// Typing in search waits a moment; every other filter applies at once.
let searchTimer
watch(() => ({ ...filters }), (now, before) => {
  router.replace({ query: activeFilters() }).catch(() => {})
  clearTimeout(searchTimer)
  if (now.q !== before.q) searchTimer = setTimeout(load, 350)
  else load()
})
onBeforeUnmount(() => clearTimeout(searchTimer))

const people = ref([])
const personName = computed(() => people.value.find((person) => String(person.id) === String(filters.person))?.name || '')

const exporting = ref(false)
const exportError = ref('')
const exportCsv = async () => {
  if (exporting.value) return
  exporting.value = true
  exportError.value = ''
  try {
    const { data } = await api.get('/admin/activity/export', { params: activeFilters(), responseType: 'blob', timeout: 120000 })
    saveBlob(data, `activity-log-${new Date().toISOString().slice(0, 10)}.csv`)
  } catch {
    exportError.value = 'The export couldn’t be created. Please try again.'
  } finally {
    exporting.value = false
  }
}

// Rows under a heading per day, newest first.
const dayFmt = new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
const timeFmt = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' })
const days = computed(() => {
  const groups = []
  for (const row of rows.value) {
    const label = dayFmt.format(new Date(row.at))
    if (groups.at(-1)?.label !== label) groups.push({ label, rows: [] })
    groups.at(-1).rows.push(row)
  }
  return groups
})
const initials = (name = '') => name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]?.toUpperCase() || '').join('') || '·'

onMounted(async () => {
  load()
  try { people.value = (await api.get('/admin/admin-accounts')).data.data || [] } catch { /* the person filter just stays empty */ }
})
</script>

<template>
  <AdminLayout>
    <section class="al-page">
      <header class="al-head">
        <div>
          <p class="al-eyebrow">Administration</p>
          <h1>Activity</h1>
          <p class="al-sub">Every change to accounts, registrants, check-ins, gifts, finance, contracts and settings: who did it and when. Kept for two years.</p>
        </div>
        <button type="button" class="al-btn al-btn--ghost" :disabled="exporting || !rows.length" @click="exportCsv"><AppIcon name="download" :size="16" />{{ exporting ? 'Exporting…' : 'Export CSV' }}</button>
      </header>
      <p v-if="exportError" class="al-alert" role="alert"><AppIcon name="alert-circle" :size="16" />{{ exportError }}</p>

      <div class="al-card">
        <div class="al-filters" role="search">
          <label class="al-search">
            <span class="sr-only">Search by person or what it was about</span>
            <AppIcon name="search" :size="16" />
            <input v-model.trim="filters.q" type="search" placeholder="Search names or records" />
          </label>
          <label class="al-field">
            <span>Person</span>
            <select v-model="filters.person">
              <option value="">Everyone</option>
              <option v-for="person in people" :key="person.id" :value="String(person.id)">{{ person.name }} · {{ roleLabel(person.role) }}</option>
            </select>
          </label>
          <label class="al-field">
            <span>Type</span>
            <select v-model="filters.action">
              <option value="">All activity</option>
              <option v-for="group in ACTION_GROUPS" :key="group.value" :value="group.value">{{ group.label }}</option>
            </select>
          </label>
          <label class="al-field al-field--date"><span>From</span><input v-model="filters.from" type="date" :max="filters.to || undefined" /></label>
          <label class="al-field al-field--date"><span>To</span><input v-model="filters.to" type="date" :min="filters.from || undefined" /></label>
        </div>
        <div v-if="hasFilters || meta" class="al-summary">
          <span v-if="meta && !loading">{{ meta.total }} {{ meta.total === 1 ? 'entry' : 'entries' }}<template v-if="personName"> by or about <strong>{{ personName }}</strong></template></span>
          <button v-if="hasFilters" type="button" class="al-link" @click="clearFilters">Clear filters</button>
        </div>

        <div v-if="loading" class="al-state" aria-busy="true"><span class="al-spinner" aria-hidden="true" />Loading activity…</div>
        <div v-else-if="error" class="al-state" role="alert">
          <AppIcon name="alert-circle" :size="22" /><p>{{ error }}</p>
          <button type="button" class="al-btn al-btn--ghost" @click="load()"><AppIcon name="refresh" :size="16" />Try again</button>
        </div>
        <div v-else-if="!rows.length" class="al-state">
          <AppIcon name="activity" :size="22" />
          <p>{{ hasFilters ? 'Nothing matches these filters.' : 'Nothing has been recorded yet. Changes appear here as people make them.' }}</p>
        </div>

        <table v-else class="al-table">
          <caption class="sr-only">Activity log</caption>
          <thead><tr><th>When</th><th>Person</th><th>What happened</th><th>Details</th></tr></thead>
          <tbody v-for="day in days" :key="day.label">
            <tr class="al-day"><th colspan="4" scope="colgroup">{{ day.label }}</th></tr>
            <tr v-for="row in day.rows" :key="row.id">
              <td class="al-when"><time :datetime="row.at">{{ timeFmt.format(new Date(row.at)) }}</time></td>
              <td>
                <span class="al-person">
                  <span class="al-avatar" aria-hidden="true">{{ initials(row.actor.name || 'System') }}</span>
                  <span>{{ row.actor.name || 'System' }}<small v-if="!row.actor.id && row.actor.name">Account deleted</small></span>
                </span>
              </td>
              <td>
                <span class="al-action" :class="`is-${actionTone(row.action)}`">{{ actionLabel(row.action) }}</span>
                <span v-if="row.subject.label" class="al-about">{{ row.subject.label }}</span>
              </td>
              <td>
                <ul v-if="detailLines(row.details).length" class="al-details">
                  <li v-for="line in detailLines(row.details)" :key="line.key">
                    <span class="al-details__label">{{ line.label }}</span>
                    <template v-if="line.to !== undefined"><s>{{ line.from }}</s><AppIcon name="arrow-right" :size="12" /><b>{{ line.to }}</b></template>
                    <template v-else>{{ line.value }}</template>
                  </li>
                </ul>
                <small v-if="row.ip" class="al-ip">IP {{ row.ip }}</small>
              </td>
            </tr>
          </tbody>
        </table>

        <div v-if="meta && meta.current_page < meta.last_page && !loading" class="al-more">
          <button type="button" class="al-btn al-btn--ghost" :disabled="loadingMore" @click="load({ more: true })">{{ loadingMore ? 'Loading…' : `Show more (${meta.total - rows.length} left)` }}</button>
        </div>
      </div>
    </section>
  </AdminLayout>
</template>

<style scoped>
.al-page { --al-ink: #0f1c2e; --al-text: #33475b; --al-muted: #5f7286; --al-line: #e3e9f0; --al-soft: #f6f9fb; --al-green: #0b7f62; max-width: 1240px; margin: 0 auto; padding: 28px 0 40px; color: var(--al-text); }
.al-page button { margin: 0; }
.al-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 20px; }
.al-eyebrow { margin: 0 0 6px; color: var(--al-green); font-size: .7rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
.al-head h1 { margin: 0; color: var(--al-ink); font-size: clamp(1.5rem, 2.4vw, 1.85rem); font-weight: 700; letter-spacing: -.02em; }
.al-sub { max-width: 640px; margin: 6px 0 0; color: var(--al-muted); font-size: .9rem; line-height: 1.5; }
.al-btn { display: inline-flex; flex: none; align-items: center; justify-content: center; gap: 7px; min-height: 40px; padding: 0 14px; border: 1px solid transparent; border-radius: 9px; font: inherit; font-size: .88rem; font-weight: 650; cursor: pointer; }
.al-btn--ghost { border-color: #cfd9e3; background: #fff; color: var(--al-ink); }
.al-btn--ghost:not(:disabled):hover { border-color: #aebfd1; background: var(--al-soft); transform: none; }
.al-btn:disabled { cursor: not-allowed; opacity: .55; }
.al-btn:focus-visible, .al-link:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }
.al-alert { display: flex; align-items: center; gap: 8px; margin: 0 0 14px; padding: 10px 12px; border: 1px solid #f5c2bd; border-radius: 10px; background: #fef4f3; color: #b42318; font-size: .86rem; font-weight: 600; }

.al-card { overflow: hidden; border: 1px solid var(--al-line); border-radius: 14px; background: #fff; box-shadow: 0 1px 2px rgba(15, 28, 46, .04), 0 6px 20px rgba(15, 28, 46, .04); }
.al-filters { display: grid; grid-template-columns: minmax(200px, 1.6fr) minmax(160px, 1fr) minmax(150px, 1fr) 150px 150px; gap: 10px; align-items: end; padding: 16px 18px; border-bottom: 1px solid #eef2f6; }
.al-search { position: relative; display: flex; align-items: center; }
.al-search svg { position: absolute; left: 12px; color: var(--al-muted); pointer-events: none; }
.al-search input, .al-field select, .al-field input { width: 100%; height: 40px; box-sizing: border-box; margin: 0; padding: 0 12px; border: 1px solid #cfd9e3; border-radius: 9px; background: #fff; color: var(--al-ink); font: inherit; font-size: .88rem; }
.al-search input { padding-left: 36px; }
.al-search input:focus, .al-field select:focus, .al-field input:focus { border-color: var(--al-green); outline: none; box-shadow: 0 0 0 3px rgba(11, 127, 98, .16); }
.al-field { display: grid; gap: 4px; margin: 0; }
.al-field > span { color: var(--al-muted); font-size: .74rem; font-weight: 650; }
.al-summary { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 10px 18px; border-bottom: 1px solid #eef2f6; background: #fbfcfd; color: var(--al-muted); font-size: .84rem; }
.al-summary strong { color: var(--al-ink); }
.al-link { padding: 2px 4px; border: 0; border-radius: 6px; background: none; color: var(--al-green); font: inherit; font-weight: 650; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }

.al-state { display: grid; justify-items: center; gap: 10px; padding: 48px 20px; color: var(--al-muted); font-size: .9rem; text-align: center; }
.al-state p { max-width: 420px; margin: 0; }
.al-spinner { width: 22px; height: 22px; border: 2.5px solid #d6e2ea; border-top-color: var(--al-green); border-radius: 50%; animation: al-spin .8s linear infinite; }
@keyframes al-spin { to { transform: rotate(360deg); } }

.al-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
.al-table thead th { padding: 10px 16px; border-bottom: 1px solid var(--al-line); background: #fafbfc; color: var(--al-muted); font-size: .74rem; font-weight: 650; text-align: left; }
.al-table td { padding: 12px 16px; border-bottom: 1px solid #eef2f6; vertical-align: top; }
.al-day th { padding: 14px 16px 6px; border-bottom: 1px solid #eef2f6; color: var(--al-ink); font-size: .8rem; font-weight: 750; text-align: left; }
.al-when { width: 92px; color: var(--al-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
.al-person { display: inline-flex; align-items: center; gap: 10px; color: var(--al-ink); font-weight: 600; }
.al-person small { display: block; color: var(--al-muted); font-size: .74rem; font-weight: 500; }
.al-avatar { display: grid; flex: none; width: 30px; height: 30px; place-items: center; border-radius: 50%; background: #e9eff4; color: #3c5066; font-size: .7rem; font-weight: 700; }
.al-action { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: .78rem; font-weight: 700; white-space: nowrap; }
.al-action.is-accounts { background: #e8f0fe; color: #1d4ed8; }
.al-action.is-events { background: #e8f5f0; color: #075e48; }
.al-action.is-finance { background: #fff4dc; color: #8a5a06; }
.al-action.is-people { background: #f3e8ff; color: #6b21a8; }
.al-action.is-system { background: #eef2f6; color: #475569; }
.al-about { display: block; margin-top: 4px; color: var(--al-ink); font-weight: 600; overflow-wrap: anywhere; }
.al-details { display: grid; gap: 3px; margin: 0; padding: 0; list-style: none; font-size: .82rem; }
.al-details li { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; overflow-wrap: anywhere; }
.al-details__label { color: var(--al-muted); }
.al-details__label::after { content: ':'; }
.al-details s { color: var(--al-muted); }
.al-details b { color: var(--al-ink); font-weight: 650; }
.al-ip { display: block; margin-top: 4px; color: #8a9aab; font-size: .74rem; }
.al-more { display: flex; justify-content: center; padding: 16px; }
.sr-only { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }

@media (max-width: 1000px) { .al-filters { grid-template-columns: 1fr 1fr; } .al-search { grid-column: 1 / -1; } }
@media (max-width: 720px) {
  .al-head { flex-direction: column; align-items: stretch; }
  .al-filters { grid-template-columns: 1fr 1fr; padding: 14px; }
  .al-table thead { display: none; }
  .al-table, .al-table tbody, .al-table tr, .al-table td, .al-day th { display: block; width: auto; }
  .al-table tr:not(.al-day) { display: grid; grid-template-columns: auto 1fr; gap: 6px 12px; padding: 12px 14px; border-bottom: 1px solid #eef2f6; }
  .al-table td { padding: 0; border: 0; }
  .al-when { grid-row: span 3; }
  .al-day th { padding: 14px 14px 6px; }
}
@media (prefers-reduced-motion: reduce) { .al-spinner { animation-duration: 2s; } }
</style>
