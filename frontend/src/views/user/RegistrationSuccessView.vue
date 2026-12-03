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
const dayStatus = (day) => day.checked_in_at
  ? { tone: 'in', text: `Checked in ${new Date(day.checked_in_at).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` }
  : day.date < todayKey() ? { tone: 'off', text: 'Absent' } : { tone: 'wait', text: 'Not yet' }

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
  if (multiDay.value) return `${registration.value.attendance_days?.length || 2} days · starts ${fmtTime(startsAt.value)}, ends ${fmtTime(endsAt.value)}`
  return sameDay(startsAt.value, endsAt.value) ? `${fmtTime(startsAt.value)} – ${fmtTime(endsAt.value)}` : `${fmtTime(startsAt.value)} – ${fmtDay(endsAt.value)}, ${fmtTime(endsAt.value)}`
})
const daysAttended = computed(() => (registration.value?.attendance_days || []).filter((item) => item.checked_in_at).length)
const month = computed(() => startsAt.value ? new Date(startsAt.value).toLocaleDateString(undefined, { month: 'short' }) : '')
const day = computed(() => startsAt.value ? new Date(startsAt.value).getDate() : '')
const isPast = computed(() => Boolean((endsAt.value || startsAt.value) && new Date(endsAt.value || startsAt.value) < new Date()))
const status = computed(() => {
  const r = registration.value
  if (r?.checked_in_at || (!multiDay.value && r?.status === 'checked_in')) return { key: 'in', label: multiDay.value && r?.check_in_day ? `Checked in · Day ${r.check_in_day.day_number}` : 'Checked in' }
  if (r?.status === 'cancelled') return { key: 'off', label: 'Cancelled' }
  if (isPast.value) return { key: 'past', label: 'Event ended' }
  return { key: 'ok', label: 'Confirmed' }
})
const showSteps = computed(() => status.value.key === 'ok')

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
  flash('Pass downloaded')
}
const copyCode = async () => {
  try { await navigator.clipboard.writeText(String(code.value)); flash('Registration ID copied') } catch { flash('Couldn’t copy — select the ID and copy it manually') }
}

const steps = [
  { icon: 'pin', title: 'Arrive at the venue', text: 'Bring your phone and be signed in to this account.' },
  { icon: 'scan', title: 'Scan the entrance QR', text: 'Use your phone camera on the check-in poster at the door.' },
  { icon: 'check-circle', title: 'Tap “Check me in”', text: 'Confirm your details — you’re done in seconds.' },
]

watch(() => route.query.id, loadRegistration, { immediate: true })
</script>

<template>
  <UserLayout>
    <section class="rp">
      <RouterLink class="rp-back" to="/me"><AppIcon name="arrow-left" :size="16" />My registrations</RouterLink>

      <!-- Loading -->
      <div v-if="loading" class="rp-skeleton" role="status" aria-label="Loading your pass">
        <div class="rp-skel rp-skel--title" /><div class="rp-skel rp-skel--ticket" />
      </div>

      <!-- Error -->
      <div v-else-if="!registration" class="rp-card rp-empty" role="alert">
        <span class="rp-empty__icon"><AppIcon name="alert-circle" :size="26" /></span>
        <h1>Pass not available</h1>
        <p>{{ error || 'Registration details could not be found.' }}</p>
        <div class="rp-row">
          <button v-if="route.query.id && !notFound" type="button" class="rp-btn rp-btn--ghost" @click="loadRegistration"><AppIcon name="refresh" :size="16" />Try again</button>
          <RouterLink class="rp-btn rp-btn--primary" to="/me">View my registrations</RouterLink>
        </div>
      </div>

      <template v-else>
        <!-- Just registered -->
        <div v-if="justRegistered" class="rp-success" role="status">
          <span class="rp-success__icon"><AppIcon name="check" :size="22" /></span>
          <div>
            <strong>You’re registered!</strong>
            <p v-if="registration.success_message" class="rp-success__message">{{ registration.success_message }}</p>
            <p>Your place is confirmed. No confirmation email is sent — this pass is always available under <RouterLink to="/me">My registrations</RouterLink>.</p>
          </div>
        </div>

        <header class="rp-head">
          <div>
            <p class="rp-eyebrow">Registration pass</p>
            <h1>{{ registration.event_name }}</h1>
          </div>
          <span class="rp-status" :class="`is-${status.key}`"><AppIcon :name="status.key === 'in' ? 'check-circle' : status.key === 'ok' ? 'calendar-check' : 'info'" :size="15" />{{ status.label }}</span>
        </header>

        <!-- Ticket -->
        <article class="rp-ticket" aria-label="Event pass">
          <div class="rp-ticket__main">
            <div class="rp-when">
              <span v-if="startsAt" class="rp-cal" aria-hidden="true"><b>{{ month }}</b>{{ day }}</span>
              <div>
                <strong>{{ dateLabel }}</strong>
                <span v-if="timeLabel"><AppIcon name="clock" :size="15" />{{ timeLabel }}</span>
              </div>
            </div>
            <p class="rp-where"><AppIcon name="pin" :size="17" /><LocationLink :location="location" fallback="Venue to be confirmed" /></p>

            <dl class="rp-facts">
              <div><dt>Participant</dt><dd>{{ registration.full_name || 'Attendee' }}</dd></div>
              <div>
                <dt>Registration ID</dt>
                <dd class="rp-code">
                  <span>{{ code }}</span>
                  <button type="button" class="rp-icon-btn" aria-label="Copy registration ID" title="Copy" @click="copyCode"><AppIcon name="copy" :size="15" /></button>
                </dd>
              </div>
              <div v-if="registration.email"><dt>Email</dt><dd>{{ registration.email }}</dd></div>
              <div v-if="registration.phone || registration.telephone"><dt>Phone</dt><dd>{{ registration.phone || registration.telephone }}</dd></div>
            </dl>

            <section v-if="registration.is_multi_day && registration.attendance_days?.length" class="rp-days" aria-label="Attendance each day">
              <p><AppIcon name="qr-code" :size="16" />Use this same QR code to check in on each day.</p>
              <ul>
                <li v-for="day in registration.attendance_days" :key="day.date" :class="`is-${dayStatus(day).tone}`">
                  <b>Day {{ day.day_number }}</b><span>{{ formatDay(day.date) }}</span><small>{{ dayStatus(day).text }}</small>
                </li>
              </ul>
            </section>

            <div class="rp-row rp-actions">
              <RouterLink v-if="registration.event_id" class="rp-btn rp-btn--ghost" :to="`/events/${registration.event_id}#agenda`"><AppIcon name="list" :size="16" />View agenda</RouterLink>
              <RouterLink v-if="registration.can_edit && status.key === 'ok'" class="rp-btn rp-btn--ghost" :to="`/registration/${registration.id}/edit`"><AppIcon name="pen" :size="16" />Edit details</RouterLink>
            </div>
          </div>

          <div class="rp-ticket__stub">
            <p class="rp-stub__label">Personal pass</p>
            <div v-if="qrValue" class="rp-qr" :class="{ 'is-used': multiDay ? isPast || status.key === 'off' : status.key !== 'ok' }"><QRCodeDisplay :value="qrValue" /></div>
            <p class="rp-stub__code">{{ code }}</p>
            <p class="rp-stub__hint">Please download your personal QR Code pass for the event day in advance.</p>
            <div v-if="qrValue" class="rp-row rp-stub__actions">
              <button type="button" class="rp-btn rp-btn--primary" @click="downloadQr"><AppIcon name="download" :size="16" />Download</button>
            </div>
          </div>
        </article>
        <p class="rp-notice" role="status">{{ notice }}</p>

        <!-- What happens next -->
        <section v-if="showSteps" class="rp-card rp-steps" aria-labelledby="rp-steps-title">
          <h2 id="rp-steps-title">How to check in on the day</h2>
          <ol>
            <li v-for="(step, index) in steps" :key="step.title">
              <span class="rp-steps__icon"><AppIcon :name="step.icon" :size="20" /></span>
              <span><strong>{{ index + 1 }}. {{ step.title }}</strong><small>{{ step.text }}</small></span>
            </li>
          </ol>
        </section>
        <section v-else-if="status.key === 'in'" class="rp-card rp-done">
          <AppIcon name="check-circle" :size="22" />
          <p v-if="multiDay">You’ve checked in on <strong>{{ daysAttended }} of {{ registration.attendance_days.length }} days</strong>, most recently <strong>{{ fmtDay(registration.checked_in_at) }}</strong> at <strong>{{ fmtTime(registration.checked_in_at) }}</strong>.<template v-if="daysAttended < registration.attendance_days.length"> Bring the same QR code on the other days.</template><template v-else> Thanks for coming!</template></p>
          <p v-else>You checked in on <strong>{{ fmtDay(registration.checked_in_at) }}</strong> at <strong>{{ fmtTime(registration.checked_in_at) }}</strong>. Thanks for coming!</p>
        </section>
      </template>
    </section>
  </UserLayout>
</template>

<style scoped>
.rp { --rp-ink: #17365f; --rp-text: #3d5470; --rp-muted: #6b8099; --rp-line: #dfe7ef; --rp-soft: #f6f9fc; --rp-brand: #0b7f62; --rp-brand-dark: #086a51; --rp-brand-soft: #e8f5f0; width: min(100% - 32px, 1040px); margin: 0 auto; padding: 24px 0 56px; color: var(--rp-text); font-size: 15px; line-height: 1.5; }
.rp button { margin: 0; }
.rp h1, .rp h2 { color: var(--rp-ink); letter-spacing: -.01em; }
.rp-back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 16px; color: var(--rp-muted); font-weight: 600; font-size: .9rem; text-decoration: none; }
.rp-back:hover { color: var(--rp-ink); }
.rp-card { border: 1px solid var(--rp-line); border-radius: 16px; background: #fff; box-shadow: 0 6px 20px rgba(23, 54, 95, .05); }
.rp-row { display: flex; flex-wrap: wrap; gap: 10px; }

/* Success banner */
.rp-success { display: flex; align-items: flex-start; gap: 14px; margin-bottom: 20px; padding: 16px 18px; border: 1px solid #bfe5d6; border-radius: 14px; background: var(--rp-brand-soft); }
.rp-success__icon { display: grid; width: 40px; height: 40px; flex: none; place-items: center; border-radius: 50%; background: var(--rp-brand); color: #fff; }
.rp-success strong { color: var(--rp-brand-dark); font-size: 1.05rem; }
.rp-success p { margin: 2px 0 0; color: var(--rp-text); font-size: .92rem; }
.rp-success a { color: var(--rp-brand-dark); font-weight: 600; }

/* Heading */
.rp-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
.rp-eyebrow { margin: 0 0 4px; color: var(--rp-brand); font-size: .76rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
.rp-head h1 { margin: 0; font-size: clamp(1.6rem, 3vw, 2.1rem); font-weight: 700; line-height: 1.2; overflow-wrap: anywhere; }
.rp-status { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 99px; font-size: .84rem; font-weight: 700; }
.rp-status.is-ok { background: var(--rp-brand-soft); color: var(--rp-brand-dark); }
.rp-status.is-in { background: var(--rp-brand); color: #fff; }
.rp-status.is-past { background: #eef2f6; color: #4e6175; }
.rp-status.is-off { background: #fdf1f0; color: #8f2a20; }

/* Ticket */
.rp-ticket { display: grid; grid-template-columns: minmax(0, 1fr) 320px; overflow: hidden; border: 1px solid var(--rp-line); border-radius: 20px; background: #fff; box-shadow: 0 12px 32px rgba(23, 54, 95, .08); }
.rp-ticket__main { display: grid; grid-template-columns: minmax(0, 1fr); align-content: start; gap: 18px; padding: 28px; }
.rp-ticket__stub { position: relative; display: grid; justify-items: center; align-content: start; gap: 10px; padding: 28px 24px; border-left: 2px dashed var(--rp-line); background: var(--rp-soft); text-align: center; }
.rp-ticket__stub::before, .rp-ticket__stub::after { position: absolute; left: -13px; width: 24px; height: 24px; border: 1px solid var(--rp-line); border-radius: 50%; background: #f4f7fa; content: ''; }
.rp-ticket__stub::before { top: -13px; }
.rp-ticket__stub::after { bottom: -13px; }
.rp-when { display: flex; align-items: center; gap: 14px; }
.rp-when > div { display: grid; gap: 2px; min-width: 0; }
.rp-when strong { color: var(--rp-ink); font-size: 1.08rem; }
.rp-when > div > span { display: flex; align-items: flex-start; gap: 6px; color: var(--rp-muted); }
.rp-when > div > span svg { flex: none; margin-top: 3px; }
.rp-cal { display: grid; width: 58px; height: 62px; flex: none; place-items: center; align-content: center; border-radius: 14px; background: var(--rp-brand); color: #fff; font-size: 1.5rem; font-weight: 700; line-height: 1.05; }
.rp-cal b { font-size: .7rem; letter-spacing: .08em; text-transform: uppercase; opacity: .9; }
.rp-where { display: flex; align-items: flex-start; gap: 8px; min-width: 0; margin: 0; color: var(--rp-text); font-weight: 500; overflow-wrap: anywhere; }
.rp-where svg { flex: none; margin-top: 3px; color: var(--rp-brand); }
.rp-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0; margin: 0; border-top: 1px solid var(--rp-line); }
.rp-facts > div { display: grid; gap: 2px; padding: 14px 0; border-bottom: 1px solid var(--rp-line); }
.rp-facts > div:nth-child(odd) { padding-right: 16px; }
.rp-facts > div:last-child:nth-child(odd) { grid-column: 1 / -1; }
.rp-facts dt { color: var(--rp-muted); font-size: .8rem; font-weight: 600; }
.rp-facts dd { margin: 0; color: var(--rp-ink); font-weight: 600; overflow-wrap: anywhere; }
.rp-days { display: grid; gap: 10px; }
.rp-days p { display: flex; align-items: center; gap: 8px; margin: 0; color: var(--rp-ink); font-weight: 600; font-size: .92rem; }
.rp-days p svg { color: var(--rp-brand); }
.rp-days ul { display: grid; grid-template-columns: repeat(auto-fill, minmax(125px, 1fr)); gap: 8px; margin: 0; padding: 0; list-style: none; }
.rp-days li { display: grid; gap: 1px; padding: 10px 12px; border: 1px solid var(--rp-line); border-radius: 10px; background: var(--rp-soft); }
.rp-days li b { color: var(--rp-ink); }
.rp-days li span { color: var(--rp-muted); font-size: .85rem; }
.rp-days li small { font-weight: 700; font-size: .8rem; }
.rp-days li.is-in { border-color: #bfe5d6; background: var(--rp-brand-soft); }
.rp-days li.is-in small { color: var(--rp-brand-dark); }
.rp-days li.is-wait small { color: #8a5a06; }
.rp-days li.is-off small { color: #b42318; }
.rp-code { display: flex; align-items: center; gap: 6px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
.rp-icon-btn { display: inline-grid; width: 30px; height: 30px; padding: 0; place-items: center; border: 1px solid transparent; border-radius: 8px; background: none; color: var(--rp-muted); cursor: pointer; }
.rp-icon-btn:hover { border-color: var(--rp-line); background: var(--rp-soft); color: var(--rp-ink); transform: none; }
.rp-stub__label { margin: 0; color: var(--rp-muted); font-size: .76rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
.rp-qr { padding: 12px; border: 1px solid var(--rp-line); border-radius: 16px; background: #fff; }
.rp-qr :deep(.qr) { margin: 0; padding: 0; border: 0; background: none; }
.rp-qr :deep(canvas) { display: block; width: 200px !important; height: 200px !important; }
.rp-qr.is-used { opacity: .45; }
.rp-stub__code { margin: 0; color: var(--rp-ink); font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 1.05rem; font-weight: 700; letter-spacing: .04em; }
.rp-stub__hint { max-width: 240px; margin: 0; color: var(--rp-muted); font-size: .84rem; }
.rp-stub__actions { justify-content: center; margin-top: 4px; }
.rp-notice { min-height: 1.3em; margin: 8px 0 0; color: var(--rp-brand-dark); font-size: .88rem; font-weight: 600; text-align: center; }

/* Steps */
.rp-steps { margin-top: 12px; padding: 22px 24px; }
.rp-steps h2 { margin: 0 0 16px; font-size: 1.08rem; font-weight: 700; }
.rp-steps ol { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin: 0; padding: 0; list-style: none; }
.rp-steps li { display: flex; gap: 12px; }
.rp-steps li > span:last-child { display: grid; gap: 2px; }
.rp-steps strong { color: var(--rp-ink); font-size: .94rem; }
.rp-steps small { color: var(--rp-muted); font-size: .85rem; }
.rp-steps__icon { display: grid; width: 42px; height: 42px; flex: none; place-items: center; border-radius: 12px; background: var(--rp-brand-soft); color: var(--rp-brand); }
.rp-done { display: flex; align-items: center; gap: 12px; margin-top: 12px; padding: 16px 20px; color: var(--rp-brand-dark); }
.rp-done p { margin: 0; color: var(--rp-text); }

/* Empty / loading */
.rp-empty { display: grid; justify-items: center; gap: 8px; padding: 48px 24px; text-align: center; }
.rp-empty h1 { margin: 6px 0 0; font-size: 1.4rem; }
.rp-empty p { max-width: 420px; margin: 0 0 8px; color: var(--rp-muted); }
.rp-empty__icon { display: grid; width: 56px; height: 56px; place-items: center; border-radius: 50%; background: #fff4dc; color: #8a5300; }
.rp-skeleton { display: grid; gap: 16px; }
.rp-skel { border-radius: 16px; background: linear-gradient(90deg, #eef2f6 0%, #f7f9fb 50%, #eef2f6 100%); background-size: 200% 100%; animation: rp-shimmer 1.2s ease-in-out infinite; }
.rp-skel--title { width: 50%; height: 44px; }
.rp-skel--ticket { height: 360px; }
@keyframes rp-shimmer { to { background-position: -200% 0; } }

/* Buttons */
.rp-btn { display: inline-flex; min-height: 42px; align-items: center; justify-content: center; gap: 8px; padding: 0 16px; border: 1px solid transparent; border-radius: 10px; font: inherit; font-size: .92rem; font-weight: 600; text-decoration: none; white-space: nowrap; cursor: pointer; }
.rp-btn svg { flex: none; }
.rp-btn--primary { background: var(--rp-brand); color: #fff; box-shadow: 0 6px 16px rgba(11, 127, 98, .22); }
.rp-btn--primary:hover { background: var(--rp-brand-dark); transform: none; }
.rp-btn--ghost { border-color: #cfdbe7; background: #fff; color: var(--rp-ink); }
.rp-btn--ghost:hover { border-color: #aebfd1; background: var(--rp-soft); transform: none; }
.rp-btn:focus-visible, .rp-icon-btn:focus-visible, .rp-back:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }

@media (max-width: 860px) {
  .rp-ticket { grid-template-columns: 1fr; }
  .rp-ticket__stub { order: -1; border-bottom: 2px dashed var(--rp-line); border-left: 0; }
  .rp-ticket__stub::before, .rp-ticket__stub::after { top: auto; bottom: -13px; }
  .rp-ticket__stub::before { left: -13px; }
  .rp-ticket__stub::after { right: -13px; left: auto; }
  .rp-steps ol { grid-template-columns: 1fr; }
}
@media (max-width: 560px) {
  .rp { width: min(100% - 24px, 1040px); padding-top: 16px; }
  .rp-ticket__main { padding: 20px; }
  .rp-facts { grid-template-columns: 1fr; }
  .rp-facts > div:nth-child(odd) { padding-right: 0; }
  .rp-actions .rp-btn, .rp-stub__actions .rp-btn { flex: 1; }
}
@media (prefers-reduced-motion: reduce) { .rp-skel { animation: none; } }
@media print {
  :global(.un-bar), :global(footer), .rp-back, .rp-actions, .rp-stub__actions, .rp-notice, .rp-success { display: none !important; }
  .rp-ticket { box-shadow: none; }
}
</style>
