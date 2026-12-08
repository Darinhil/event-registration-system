<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import UserLayout from '../../layouts/UserLayout.vue'
import QRCodeDisplay from '../../components/QRCodeDisplay.vue'
import AppIcon from '../../components/AppIcon.vue'
import LocationLink from '../../components/LocationLink.vue'
import { useRegistrationStore } from '../../stores/registration'
import { getRegistration } from '../../services/registrationService'
import { buildPassImage } from '../../utils/passImage'
import { formatDay, todayKey } from '../../utils/eventDays'

// One registration and QR code for the whole event; it is checked in once on each day.
// Text is Khmer first, then English, like the rest of the participant pages.
const dayStatus = (day) => day.checked_in_at
  ? { tone: 'in', text: `បានចុះវត្តមាន / Checked in ${new Date(day.checked_in_at).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` }
  : day.date < todayKey() ? { tone: 'off', text: 'អវត្តមាន / Absent' } : { tone: 'wait', text: 'មិនទាន់ / Not yet' }

const route = useRoute()
const store = useRegistrationStore()
const registration = ref(null)
const loading = ref(false)
const error = ref('')
const notice = ref('')
const notFound = ref(false)
let requestVersion = 0
const justRegistered = computed(() => route.query.new === '1')
const qrValue = computed(() => registration.value?.qr_token || registration.value?.registration_code || '')
const code = computed(() => registration.value?.registration_code || registration.value?.id || '')

/* ---------- Display helpers ---------- */
const startsAt = computed(() => registration.value?.event_starts_at || registration.value?.event_date || null)
const endsAt = computed(() => registration.value?.event_ends_at || null)
const location = computed(() => registration.value?.event_current_location || registration.value?.event_location || '')
const sameDay = (a, b) => new Date(a).toDateString() === new Date(b).toDateString()
const fmtDay = (iso) => new Date(iso).toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
const fmtTime = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })
// A multi-day event reads as a short range ("Wed, Dec 2 – Thu, Dec 3, 2026"), not two long dates.
const multiDay = computed(() => Boolean(registration.value?.is_multi_day))
const fmtShortDay = (iso) => new Date(iso).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
const dateLabel = computed(() => {
  if (!startsAt.value) return 'Date to be confirmed'
  if (multiDay.value && endsAt.value) return `${fmtShortDay(startsAt.value)} – ${fmtShortDay(endsAt.value)}, ${new Date(endsAt.value).getFullYear()}`
  return fmtDay(startsAt.value)
})
const timeLabel = computed(() => {
  if (!startsAt.value) return ''
  if (!endsAt.value) return fmtTime(startsAt.value)
  if (multiDay.value) return `${registration.value.attendance_days?.length || 2} days · ${fmtTime(startsAt.value)} – ${fmtTime(endsAt.value)}`
  return sameDay(startsAt.value, endsAt.value) ? `${fmtTime(startsAt.value)} – ${fmtTime(endsAt.value)}` : `${fmtTime(startsAt.value)} – ${fmtDay(endsAt.value)}, ${fmtTime(endsAt.value)}`
})
const daysAttended = computed(() => (registration.value?.attendance_days || []).filter((item) => item.checked_in_at).length)
const isPast = computed(() => Boolean((endsAt.value || startsAt.value) && new Date(endsAt.value || startsAt.value) < new Date()))
const status = computed(() => {
  const r = registration.value
  if (r?.checked_in_at || (!multiDay.value && r?.status === 'checked_in')) return { key: 'in', label: multiDay.value && r?.check_in_day ? `បានចុះវត្តមាន ថ្ងៃទី ${r.check_in_day.day_number} / Checked in · Day ${r.check_in_day.day_number}` : 'បានចុះវត្តមាន / Checked in' }
  if (r?.status === 'cancelled') return { key: 'off', label: 'បានលុបចោល / Cancelled' }
  if (isPast.value) return { key: 'past', label: 'ព្រឹត្តិការណ៍បានបញ្ចប់ / Event ended' }
  return { key: 'ok', label: 'បានបញ្ជាក់ / Confirmed' }
})
const showSteps = computed(() => status.value.key === 'ok')
const qrUsed = computed(() => multiDay.value ? isPast.value || status.value.key === 'off' : status.value.key !== 'ok')

const loadRegistration = async () => {
  const currentRequest = ++requestVersion
  loading.value = false
  error.value = ''
  notFound.value = false
  registration.value = null
  const id = typeof route.query.id === 'string' ? route.query.id : ''

  if (!id) {
    registration.value = store.current
    if (!registration.value) error.value = 'Open this pass from My information to load its registration details.'
    return
  }

  if (String(store.current?.id) === id && store.current?.event_starts_at !== undefined) {
    registration.value = store.current
    return
  }

  loading.value = true
  try {
    const { data } = await getRegistration(encodeURIComponent(id))
    if (currentRequest !== requestVersion) return
    if (!data.data) throw new Error('The registration response did not include registration details.')
    registration.value = data.data
    store.current = data.data
  } catch (requestError) {
    if (currentRequest !== requestVersion) return
    const status = requestError.response?.status
    notFound.value = status === 404 || status === 403
    error.value = status === 404 || status === 403 ? 'We couldn’t find this registration on your account.' : 'We couldn’t load your pass. Please check your connection and try again.'
  } finally {
    if (currentRequest === requestVersion) loading.value = false
  }
}

/* ---------- Actions ---------- */
const flash = (message) => { notice.value = message; setTimeout(() => { if (notice.value === message) notice.value = '' }, 2500) }
const fileSafe = (value) => String(value || 'registration').replace(/[^\w-]+/g, '-')
const downloadQr = () => {
  const canvas = document.querySelector('.rp-qr canvas')
  if (!canvas || !registration.value) return
  const anchor = document.createElement('a')
  anchor.download = `${fileSafe(code.value)}-pass.png`
  anchor.href = buildPassImage(canvas, registration.value.event_name, code.value).toDataURL('image/png')
  anchor.click()
  flash('បានទាញយកប័ណ្ណ / Pass downloaded')
}
const copyCode = async () => {
  try { await navigator.clipboard.writeText(String(code.value)); flash('បានចម្លងលេខកូដ / Registration ID copied') } catch { flash('ចម្លងមិនបាន សូមចម្លងលេខកូដដោយខ្លួនឯង / Couldn’t copy — select the ID and copy it manually') }
}

// The same steps as the check-in page: scanning checks people in straight away, nothing to tap.
const steps = [
  { icon: 'pin', title: 'មកដល់ទីកន្លែងកម្មវិធី / Arrive at the venue', km: 'យកទូរស័ព្ទដែលអ្នកបានចុះឈ្មោះមកជាមួយ។', text: 'Bring the phone you registered on.' },
  { icon: 'scan', title: 'ស្កេនកូដ QR នៅច្រកចូល / Scan the QR at the entrance', km: 'ប្រើកាមេរ៉ាទូរស័ព្ទរបស់អ្នក ស្កេនកូដ QR នៅលើផ្ទាំងប៉ាណូ ឬអេក្រង់។', text: 'Point your phone’s camera at the QR code on the poster or screen.' },
  { icon: 'check-circle', title: 'រួចរាល់ — បានចុះវត្តមាន / Done — you’re checked in', km: 'ការចុះវត្តមានកើតឡើងភ្លាមៗ មិនចាំបាច់ចុចអ្វីទៀតទេ។', text: 'It happens straight away — nothing else to tap.' },
]

watch(() => route.query.id, loadRegistration, { immediate: true })
</script>

<template>
  <UserLayout>
    <section class="rp">
      <RouterLink class="rp-back" to="/me"><AppIcon name="arrow-left" :size="16" />ការចុះឈ្មោះរបស់ខ្ញុំ / My registrations</RouterLink>

      <!-- Loading -->
      <div v-if="loading" class="rp-loading" role="status" aria-label="Loading your pass">
        <div class="rp-skel rp-skel--title" /><div class="rp-skel rp-skel--ticket" />
      </div>

      <!-- Error -->
      <div v-else-if="!registration" class="rp-card rp-empty" role="alert">
        <span class="rp-empty__icon"><AppIcon name="alert-circle" :size="26" /></span>
        <h1>មិនអាចបង្ហាញប័ណ្ណបាន / Pass not available</h1>
        <p>{{ error || 'Registration details could not be found.' }}</p>
        <div class="rp-row">
          <button v-if="route.query.id && !notFound" type="button" class="rp-btn rp-btn--ghost" @click="loadRegistration"><AppIcon name="refresh" :size="16" />ព្យាយាមម្ដងទៀត / Try again</button>
          <RouterLink class="rp-btn rp-btn--primary" to="/me">ការចុះឈ្មោះរបស់ខ្ញុំ / My registrations</RouterLink>
        </div>
      </div>

      <template v-else>
        <!-- Just registered: one short line, so the pass is on the first screen. -->
        <div v-if="justRegistered" class="rp-success" role="status">
          <span class="rp-success__icon"><AppIcon name="check" :size="18" /></span>
          <div>
            <strong>អ្នកបានចុះឈ្មោះរួចរាល់! / You’re registered!</strong>
            <p lang="km">សូមបង្ហាញកូដ QR នេះពេលអ្នកមកដល់។ អ្នកអាចរកវាបានជានិច្ចនៅក្នុង <RouterLink to="/me">ការចុះឈ្មោះរបស់ខ្ញុំ</RouterLink>។</p>
            <p class="rp-en">Show this QR code when you arrive. It’s always under <RouterLink to="/me">My registrations</RouterLink>.</p>
            <p v-if="registration.success_message" class="rp-success__message">{{ registration.success_message }}</p>
          </div>
        </div>

        <!-- The pass: event on top, QR code in the middle, details below the tear line. -->
        <article class="rp-pass" aria-label="Event pass">
          <header class="rp-pass__top">
            <span class="rp-status" :class="`is-${status.key}`"><AppIcon :name="status.key === 'in' ? 'check-circle' : status.key === 'ok' ? 'calendar-check' : 'info'" :size="14" />{{ status.label }}</span>
            <h1>{{ registration.event_name }}</h1>
            <ul class="rp-meta">
              <li><AppIcon name="calendar" :size="15" />{{ dateLabel }}</li>
              <li v-if="timeLabel"><AppIcon name="clock" :size="15" />{{ timeLabel }}</li>
              <li class="rp-meta__where"><AppIcon name="pin" :size="15" /><LocationLink :location="location" fallback="Venue to be confirmed" /></li>
            </ul>
          </header>

          <div class="rp-pass__qr">
            <div v-if="qrValue" class="rp-qr" :class="{ 'is-used': qrUsed }"><QRCodeDisplay :value="qrValue" /></div>
            <div class="rp-code">
              <span>{{ code }}</span>
              <button type="button" class="rp-icon-btn" aria-label="Copy registration ID" title="Copy" @click="copyCode"><AppIcon name="copy" :size="15" /></button>
            </div>
            <p class="rp-hint"><span lang="km">{{ multiDay ? 'សូមបង្ហាញកូដនេះនៅច្រកចូល — កូដដដែលប្រើបានគ្រប់ថ្ងៃ។' : 'សូមបង្ហាញកូដនេះនៅច្រកចូល។' }}</span><span class="rp-en">{{ multiDay ? 'Show this at the entrance — the same code works every day.' : 'Show this at the entrance.' }}</span></p>
            <button v-if="qrValue" type="button" class="rp-btn rp-btn--primary rp-download" @click="downloadQr"><AppIcon name="download" :size="17" />ទាញយកប័ណ្ណ / Download pass</button>
            <p class="rp-notice" role="status">{{ notice }}</p>
          </div>

          <div class="rp-pass__tear" aria-hidden="true" />

          <div class="rp-pass__body">
            <dl class="rp-facts">
              <div><dt>អ្នកចូលរួម / Participant</dt><dd>{{ registration.full_name || 'Attendee' }}</dd></div>
              <div v-if="registration.phone || registration.telephone"><dt>ទូរស័ព្ទ / Phone</dt><dd>{{ registration.phone || registration.telephone }}</dd></div>
              <div v-if="registration.email" class="rp-facts__wide"><dt>អ៊ីមែល / Email</dt><dd>{{ registration.email }}</dd></div>
            </dl>

            <section v-if="multiDay && registration.attendance_days?.length" class="rp-days" aria-label="Attendance each day">
              <h2>ថ្ងៃរបស់អ្នក / Your days</h2>
              <ul>
                <li v-for="day in registration.attendance_days" :key="day.date" :class="`is-${dayStatus(day).tone}`">
                  <span><b>ថ្ងៃទី {{ day.day_number }} · Day {{ day.day_number }}</b>{{ formatDay(day.date) }}</span>
                  <small><i aria-hidden="true" />{{ dayStatus(day).text }}</small>
                </li>
              </ul>
            </section>

            <div class="rp-actions">
              <RouterLink v-if="registration.event_id" class="rp-btn rp-btn--ghost" :to="`/events/${registration.event_id}#agenda`"><AppIcon name="list" :size="16" />កម្មវិធី / Agenda</RouterLink>
              <RouterLink v-if="registration.can_edit && status.key === 'ok'" class="rp-btn rp-btn--ghost" :to="`/registration/${registration.id}/edit`"><AppIcon name="pen" :size="16" />កែព័ត៌មាន / Edit details</RouterLink>
            </div>
          </div>
        </article>

        <!-- What happens next -->
        <section v-if="showSteps" class="rp-card rp-steps" aria-labelledby="rp-steps-title">
          <h2 id="rp-steps-title">របៀបចុះវត្តមាន / How to check in</h2>
          <ol>
            <li v-for="(step, index) in steps" :key="step.title">
              <span class="rp-steps__num">{{ index + 1 }}</span>
              <span><strong>{{ step.title }}</strong><small lang="km">{{ step.km }}</small><small class="rp-en">{{ step.text }}</small></span>
              <AppIcon :name="step.icon" :size="18" class="rp-steps__icon" />
            </li>
          </ol>
        </section>
        <section v-else-if="status.key === 'in'" class="rp-card rp-done">
          <AppIcon name="check-circle" :size="22" />
          <div>
          <p v-if="multiDay" lang="km">អ្នកបានចុះវត្តមាន <strong>{{ daysAttended }} ក្នុងចំណោម {{ registration.attendance_days.length }} ថ្ងៃ</strong>។{{ daysAttended < registration.attendance_days.length ? ' សូមយកកូដ QR ដដែលមកនៅថ្ងៃផ្សេងទៀត។' : ' សូមអរគុណដែលបានចូលរួម!' }}</p>
          <p v-else lang="km">អ្នកបានចុះវត្តមានរួចរាល់។ សូមអរគុណដែលបានចូលរួម!</p>
          <p v-if="multiDay" class="rp-en">You’ve checked in on <strong>{{ daysAttended }} of {{ registration.attendance_days.length }} days</strong>, most recently <strong>{{ fmtDay(registration.checked_in_at) }}</strong> at <strong>{{ fmtTime(registration.checked_in_at) }}</strong>.<template v-if="daysAttended < registration.attendance_days.length"> Bring the same QR code on the other days.</template><template v-else> Thanks for coming!</template></p>
          <p v-else class="rp-en">You checked in on <strong>{{ fmtDay(registration.checked_in_at) }}</strong> at <strong>{{ fmtTime(registration.checked_in_at) }}</strong>. Thanks for coming!</p>
          </div>
        </section>
      </template>
    </section>
  </UserLayout>
</template>

<style scoped>
.rp { --rp-ink: #17365f; --rp-text: #3d5470; --rp-muted: #6b8099; --rp-line: #dfe7ef; --rp-soft: #f6f9fc; --rp-page: #f4f7fa; --rp-brand: #0b7f62; --rp-brand-dark: #086a51; --rp-brand-soft: #e8f5f0; width: min(100% - 32px, 560px); margin: 0 auto; padding: 24px 0 56px; color: var(--rp-text); font-size: 15px; line-height: 1.5; }
.rp button { margin: 0; }
.rp h1, .rp h2 { color: var(--rp-ink); letter-spacing: -.01em; }
.rp-back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; color: var(--rp-muted); font-weight: 600; font-size: .9rem; text-decoration: none; }
.rp-back:hover { color: var(--rp-ink); }
.rp-card { border: 1px solid var(--rp-line); border-radius: 18px; background: #fff; box-shadow: 0 6px 20px rgba(23, 54, 95, .05); }
.rp-row { display: flex; flex-wrap: wrap; gap: 10px; }

/* Success line */
.rp-success { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 14px; padding: 12px 14px; border: 1px solid #bfe5d6; border-radius: 14px; background: var(--rp-brand-soft); }
.rp-success__icon { display: grid; width: 32px; height: 32px; flex: none; place-items: center; border-radius: 50%; background: var(--rp-brand); color: #fff; }
.rp-success strong { color: var(--rp-brand-dark); font-size: 1rem; }
.rp-success p { margin: 1px 0 0; color: var(--rp-text); font-size: .88rem; line-height: 1.45; }
.rp-success a { color: var(--rp-brand-dark); font-weight: 700; }
.rp-success__message { font-weight: 600; }
.rp [lang="km"] { line-height: 1.65; }
.rp-en { color: var(--rp-muted); font-size: .92em; }
.rp-success .rp-en { margin-top: 0; font-size: .82rem; }

/* The pass */
.rp-pass { overflow: hidden; border: 1px solid var(--rp-line); border-radius: 22px; background: #fff; box-shadow: 0 18px 40px -18px rgba(23, 54, 95, .28), 0 2px 6px rgba(23, 54, 95, .05); }
.rp-pass__top { position: relative; display: grid; gap: 10px; padding: 20px 22px 22px; background: radial-gradient(120% 140% at 100% 0%, #13a07c 0%, transparent 55%), linear-gradient(135deg, #0b7f62 0%, #075c47 100%); color: #fff; }
.rp-pass__top h1 { margin: 0; color: #fff; font-size: clamp(1.35rem, 5vw, 1.7rem); font-weight: 800; line-height: 1.2; overflow-wrap: anywhere; }
.rp-status { display: inline-flex; align-items: center; justify-self: start; gap: 6px; padding: 4px 10px; border-radius: 99px; font-size: .78rem; font-weight: 700; }
.rp-status.is-ok, .rp-status.is-in { background: rgba(255, 255, 255, .18); color: #fff; box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .28); }
.rp-status.is-in { background: #fff; color: var(--rp-brand-dark); }
.rp-status.is-past { background: rgba(255, 255, 255, .85); color: #4e6175; }
.rp-status.is-off { background: #fdf1f0; color: #8f2a20; }
.rp-meta { display: grid; gap: 4px; margin: 0; padding: 0; list-style: none; color: rgba(255, 255, 255, .92); font-size: .9rem; font-weight: 500; }
.rp-meta li { display: flex; align-items: flex-start; gap: 8px; min-width: 0; overflow-wrap: anywhere; }
.rp-meta li > svg { flex: none; margin-top: 3px; opacity: .85; }
.rp-meta__where :deep(a), .rp-meta__where :deep(button) { color: #fff; }
.rp-meta__where :deep(a) { text-decoration-color: rgba(255, 255, 255, .5); }

.rp-pass__qr { display: grid; justify-items: center; gap: 10px; padding: 22px 22px 6px; text-align: center; }
.rp-qr { padding: 12px; border: 1px solid var(--rp-line); border-radius: 18px; background: #fff; box-shadow: 0 6px 18px rgba(23, 54, 95, .08); }
.rp-qr :deep(.qr) { margin: 0; padding: 0; border: 0; background: none; }
.rp-qr :deep(canvas) { display: block; width: 210px !important; height: 210px !important; }
.rp-qr.is-used { opacity: .45; }
.rp-code { display: inline-flex; align-items: center; gap: 4px; padding: 4px 4px 4px 12px; border-radius: 10px; background: var(--rp-soft); color: var(--rp-ink); font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 1.05rem; font-weight: 700; letter-spacing: .06em; }
.rp-hint { display: grid; gap: 1px; max-width: 320px; margin: 0; color: var(--rp-text); font-size: .86rem; }
.rp-hint .rp-en { font-size: .8rem; }
.rp-download { width: 100%; max-width: 320px; min-height: 48px; margin-top: 4px; font-size: .98rem; }
.rp-notice { min-height: 1.3em; margin: 0; color: var(--rp-brand-dark); font-size: .86rem; font-weight: 600; }

/* Tear line with a notch on each side, like a paper ticket. */
.rp-pass__tear { position: relative; height: 22px; margin: 4px 0; }
.rp-pass__tear::before { position: absolute; top: 50%; right: 22px; left: 22px; border-top: 2px dashed var(--rp-line); content: ''; }
.rp-pass__tear::after { position: absolute; top: 0; right: -12px; left: -12px; height: 22px; background: radial-gradient(circle at 11px 11px, var(--rp-page) 10px, transparent 11px) left / 22px 22px no-repeat, radial-gradient(circle at 11px 11px, var(--rp-page) 10px, transparent 11px) right / 22px 22px no-repeat; content: ''; }

.rp-pass__body { display: grid; gap: 16px; padding: 6px 22px 22px; }
.rp-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 16px; margin: 0; }
.rp-facts > div { display: grid; gap: 1px; min-width: 0; }
.rp-facts__wide { grid-column: 1 / -1; }
.rp-facts dt { color: var(--rp-muted); font-size: .78rem; font-weight: 700; }
.rp-facts dd { margin: 0; color: var(--rp-ink); font-weight: 600; overflow-wrap: anywhere; }
.rp-days { display: grid; gap: 8px; }
.rp-days h2 { margin: 0; color: var(--rp-muted); font-size: .78rem; font-weight: 700; }
.rp-days ul { display: grid; gap: 6px; margin: 0; padding: 0; list-style: none; }
.rp-days li { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 9px 12px; border: 1px solid var(--rp-line); border-radius: 12px; background: var(--rp-soft); }
.rp-days li span { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 8px; min-width: 0; color: var(--rp-muted); font-size: .88rem; }
.rp-days li b { color: var(--rp-ink); font-size: .92rem; }
.rp-days li small { display: inline-flex; flex: none; align-items: center; gap: 6px; padding: 3px 9px; border-radius: 99px; background: #fff; font-size: .78rem; font-weight: 700; }
.rp-days li small i { width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.rp-days li.is-in { border-color: #bfe5d6; background: var(--rp-brand-soft); }
.rp-days li.is-in small { color: var(--rp-brand-dark); }
.rp-days li.is-wait small { color: #8a5a06; }
.rp-days li.is-off small { color: #b42318; }
.rp-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(0, 1fr)); gap: 10px; }
/* Khmer and English labels can be long: let them wrap instead of running out of the button. */
.rp-actions .rp-btn { padding: 8px 10px; line-height: 1.3; text-align: center; white-space: normal; }
.rp-icon-btn { display: inline-grid; width: 32px; height: 32px; padding: 0; place-items: center; border: 1px solid transparent; border-radius: 8px; background: none; color: var(--rp-muted); cursor: pointer; }
.rp-icon-btn:hover { border-color: var(--rp-line); background: #fff; color: var(--rp-ink); transform: none; }

/* Steps */
.rp-steps { margin-top: 16px; padding: 18px 20px; }
.rp-steps h2 { margin: 0 0 12px; font-size: 1rem; font-weight: 700; }
.rp-steps ol { display: grid; gap: 4px; margin: 0; padding: 0; list-style: none; }
.rp-steps li { display: flex; align-items: center; gap: 12px; padding: 8px 0; }
.rp-steps li + li { border-top: 1px solid #eef2f6; }
.rp-steps li > span:nth-child(2) { display: grid; flex: 1; gap: 1px; min-width: 0; }
.rp-steps strong { color: var(--rp-ink); font-size: .93rem; }
.rp-steps small { color: var(--rp-text); font-size: .84rem; }
.rp-steps small.rp-en { color: var(--rp-muted); font-size: .8rem; }
.rp-steps__num { display: grid; width: 30px; height: 30px; flex: none; place-items: center; border-radius: 50%; background: var(--rp-brand-soft); color: var(--rp-brand-dark); font-size: .88rem; font-weight: 800; }
.rp-steps__icon { flex: none; color: #9fb1c3; }
.rp-done { display: flex; align-items: center; gap: 12px; margin-top: 16px; padding: 16px 20px; color: var(--rp-brand-dark); }
.rp-done > svg { flex: none; }
.rp-done p { margin: 0; color: var(--rp-text); }
.rp-done p.rp-en { margin-top: 2px; font-size: .86rem; }

/* Empty / loading */
.rp-empty { display: grid; justify-items: center; gap: 8px; padding: 48px 24px; text-align: center; }
.rp-empty h1 { margin: 6px 0 0; font-size: 1.4rem; }
.rp-empty p { max-width: 420px; margin: 0 0 8px; color: var(--rp-muted); }
.rp-empty__icon { display: grid; width: 56px; height: 56px; place-items: center; border-radius: 50%; background: #fff4dc; color: #8a5300; }
.rp-loading { display: grid; gap: 16px; }
.rp-skel { border-radius: 18px; background: linear-gradient(90deg, #eef2f6 0%, #f7f9fb 50%, #eef2f6 100%); background-size: 200% 100%; animation: rp-shimmer 1.2s ease-in-out infinite; }
.rp-skel--title { width: 60%; height: 44px; }
.rp-skel--ticket { height: 520px; }
@keyframes rp-shimmer { to { background-position: -200% 0; } }

/* Buttons */
.rp-btn { display: inline-flex; min-height: 44px; align-items: center; justify-content: center; gap: 8px; padding: 0 16px; border: 1px solid transparent; border-radius: 12px; font: inherit; font-size: .92rem; font-weight: 700; text-decoration: none; white-space: nowrap; cursor: pointer; }
.rp-btn svg { flex: none; }
.rp-btn--primary { background: var(--rp-brand); color: #fff; box-shadow: 0 8px 18px -6px rgba(11, 127, 98, .45); }
.rp-btn--primary:hover { background: var(--rp-brand-dark); transform: none; }
.rp-btn--ghost { border-color: #cfdbe7; background: #fff; color: var(--rp-ink); }
.rp-btn--ghost:hover { border-color: #aebfd1; background: var(--rp-soft); transform: none; }
.rp-btn:focus-visible, .rp-icon-btn:focus-visible, .rp-back:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }

@media (max-width: 420px) {
  .rp { width: min(100% - 24px, 560px); padding-top: 14px; }
  .rp-pass__top { padding: 18px 18px 20px; }
  .rp-pass__qr { padding-inline: 18px; }
  .rp-pass__body { padding-inline: 18px; }
  .rp-qr :deep(canvas) { width: 196px !important; height: 196px !important; }
}
@media (prefers-reduced-motion: reduce) { .rp-skel { animation: none; } }
@media print {
  :global(.un-bar), :global(footer), .rp-back, .rp-actions, .rp-download, .rp-notice, .rp-success, .rp-icon-btn { display: none !important; }
  .rp-pass { box-shadow: none; }
  .rp-pass__top { color: #000; background: none; }
  .rp-pass__top h1, .rp-meta, .rp-meta__where :deep(a) { color: #000; }
}
</style>
