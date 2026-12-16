<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import UserLayout from '../../layouts/UserLayout.vue'
import QRCodeDisplay from '../../components/QRCodeDisplay.vue'
import AppIcon from '../../components/AppIcon.vue'
import LocationLink from '../../components/LocationLink.vue'
import { useRegistrationStore } from '../../stores/registration'
import { answerAfterCheckIn, getRegistration } from '../../services/registrationService'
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

// Checking in is just this: scan the entrance QR and you are checked in.
const steps = [
  { icon: 'scan', title: 'ស្កេនកូដ QR នៅច្រកចូល / Scan the QR at the entrance', km: 'ប្រើកាមេរ៉ាទូរស័ព្ទរបស់អ្នក។', text: 'Use your phone’s camera.' },
  { icon: 'check-circle', title: 'រួចរាល់ — បានចុះវត្តមាន / You’re checked in', km: 'ភ្លាមៗ មិនចាំបាច់ចុចអ្វីទៀតទេ។', text: 'Straight away — nothing else to tap.' },
]

/* ---------- Live check-in ----------
   While the pass is open on an event day it isn't checked in for yet, re-read it quietly so a
   scan at the entrance shows up here straight away, without a reload. */
const POLL_MS = 8000
const checkedInNow = ref('')
const localKey = (iso) => { const d = new Date(iso); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
const awaitingScan = computed(() => {
  const r = registration.value
  if (!r?.id || r.status === 'cancelled' || isPast.value) return false
  const today = todayKey()
  if (r.attendance_days?.length) return r.attendance_days.some((day) => day.date === today && !day.checked_in_at)
  return !r.checked_in_at && !!startsAt.value && localKey(startsAt.value) <= today && today <= localKey(endsAt.value || startsAt.value)
})
let pollTimer
let polling = false
const refreshQuietly = async () => {
  const r = registration.value
  if (polling || !r?.id || document.hidden) return
  polling = true
  const version = requestVersion
  try {
    const { data } = await getRegistration(encodeURIComponent(r.id))
    if (version !== requestVersion || !data.data || registration.value?.id !== data.data.id) return
    if (data.data.checked_in_at && data.data.checked_in_at !== r.checked_in_at) checkedInNow.value = fmtTime(data.data.checked_in_at)
    registration.value = data.data
    store.current = data.data
  } catch { /* try again on the next tick */ } finally {
    polling = false
  }
}
watch(awaitingScan, (waiting) => {
  clearInterval(pollTimer)
  if (waiting) pollTimer = setInterval(refreshQuietly, POLL_MS)
}, { immediate: true })
const onVisible = () => { if (!document.hidden && awaitingScan.value) refreshQuietly() }
onMounted(() => document.addEventListener('visibilitychange', onVisible))
onBeforeUnmount(() => { clearInterval(pollTimer); document.removeEventListener('visibilitychange', onVisible) })

/* ---------- Questions after check-in: the event's own, or the photo and gift pair ---------- */
const giftDesk = computed(() => Boolean(registration.value?.gift?.enabled))
const hasCheckedIn = computed(() => Boolean(registration.value?.checked_in_at || registration.value?.attendance_days?.some((day) => day.checked_in_at)))
const questions = computed(() => registration.value?.after_check_in?.questions || [])
const askAfter = computed(() => questions.value.length > 0 && hasCheckedIn.value && registration.value?.status !== 'cancelled')
const answeredAfter = computed(() => Boolean(registration.value?.after_check_in_answered_at))
const editingAnswers = ref(false)
const answers = reactive({})
const answerError = ref('')
const answerSaving = ref(false)
const ICONS = { photo_consent: 'camera', gift_received: 'gift', yes_no: 'check-circle', choice: 'list', rating: 'chart-column', text: 'pen' }
const questionIcon = (question) => ICONS[question.maps_to] || ICONS[question.type] || 'check-circle'
const isAnswered = (question) => answers[question.id] !== null && answers[question.id] !== undefined && answers[question.id] !== ''
const answeredCount = computed(() => questions.value.filter(isAnswered).length)
const allAnswered = computed(() => questions.value.every((question) => !question.required || isAnswered(question)))
const titleKm = computed(() => ({ 1: 'សំណួរខ្លីមួយ', 2: 'សំណួរខ្លីៗពីរ' }[questions.value.length] || 'សំណួរខ្លីៗ'))
const titleEn = computed(() => ({ 1: 'One quick question', 2: 'Two quick questions' }[questions.value.length] || `${questions.value.length} quick questions`))
const yesNo = (value) => (value ? 'បាទ/ចាស / Yes' : 'ទេ / No')
const savedAnswer = (question) => {
  const value = registration.value?.after_check_in?.answers?.[question.id]
  if (value === null || value === undefined || value === '') return '—'
  if (question.type === 'yes_no') return yesNo(value)
  return question.type === 'rating' ? `${value} / 5` : String(value)
}
const resetAnswers = (from = {}) => {
  Object.keys(answers).forEach((key) => delete answers[key])
  questions.value.forEach((question) => { answers[question.id] = from[question.id] ?? (question.type === 'text' ? '' : null) })
}
watch(questions, () => { if (!editingAnswers.value) resetAnswers() }, { immediate: true })
const changeAnswers = () => {
  resetAnswers(registration.value?.after_check_in?.answers || {})
  answerError.value = ''
  editingAnswers.value = true
}
const saveAnswers = async () => {
  if (answerSaving.value) return
  if (!allAnswered.value) { answerError.value = 'សូមឆ្លើយសំណួរដែលត្រូវការ / Please answer the required questions.'; return }
  answerSaving.value = true
  answerError.value = ''
  try {
    const given = Object.fromEntries(questions.value.map((question) => [question.id, isAnswered(question) ? answers[question.id] : null]))
    const { data } = await answerAfterCheckIn(registration.value.id, { answers: given })
    registration.value = data.data
    store.current = data.data
    editingAnswers.value = false
    flash('បានរក្សាទុកចម្លើយ / Answers saved — thank you!')
  } catch (requestError) {
    answerError.value = requestError.response
      ? Object.values(requestError.response.data?.errors || {}).flat()[0] || requestError.response.data?.message || 'Your answers couldn’t be saved. Please try again.'
      : 'We couldn’t reach the server. Check your connection and try again.'
  } finally {
    answerSaving.value = false
  }
}

watch(() => route.query.id, () => { checkedInNow.value = ''; editingAnswers.value = false; loadRegistration() }, { immediate: true })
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

        <!-- Shown the moment staff scan this pass while it is open. -->
        <div v-if="checkedInNow" class="rp-checked" role="status">
          <span class="rp-checked__icon"><AppIcon name="check" :size="22" /></span>
          <div>
            <strong>បានចុះវត្តមានរួចរាល់! / You’re checked in!</strong>
            <p>{{ checkedInNow }}<template v-if="multiDay && registration.check_in_day"> · ថ្ងៃទី {{ registration.check_in_day.day_number }} / Day {{ registration.check_in_day.day_number }}</template> — សូមស្វាគមន៍ / Welcome!</p>
          </div>
        </div>

        <!-- After check-in: the event's questions (Yes/No, choose one, rating, short answer). -->
        <section v-if="askAfter && (!answeredAfter || editingAnswers)" class="rp-ask" aria-labelledby="rp-ask-title">
          <header class="rp-ask__head">
            <span class="rp-ask__badge" aria-hidden="true"><AppIcon name="check-circle" :size="22" /></span>
            <div class="rp-ask__title">
              <h2 id="rp-ask-title">{{ titleKm }}<span>{{ titleEn }}</span></h2>
              <p>{{ editingAnswers ? 'ប្ដូរចម្លើយរបស់អ្នក / Update your answers' : 'អ្នកបានចុះវត្តមានហើយ — ឆ្លើយដើម្បីបញ្ចប់ / You’re checked in — answer to finish' }}</p>
            </div>
            <span class="rp-ask__count" role="status" :aria-label="`${answeredCount} of ${questions.length} answered`">{{ answeredCount }}/{{ questions.length }}</span>
          </header>
          <div class="rp-ask__progress" aria-hidden="true"><span :style="{ width: `${(answeredCount / questions.length) * 100}%` }" /></div>

          <form class="rp-ask__form" novalidate @submit.prevent="saveAnswers">
            <fieldset v-for="(question, index) in questions" :key="question.id" class="rp-ask__q" :class="{ 'is-answered': isAnswered(question) }">
              <legend>
                <span class="rp-ask__icon" aria-hidden="true"><AppIcon :name="isAnswered(question) ? 'check' : questionIcon(question)" :size="18" /></span>
                <span class="rp-ask__text">
                  <span v-if="questions.length > 1" class="rp-ask__step">សំណួរ {{ index + 1 }} · Question {{ index + 1 }}<template v-if="!question.required"> · ស្រេចចិត្ត / Optional</template></span>
                  <span v-if="question.label_km" lang="km" class="rp-ask__km">{{ question.label_km }}</span>
                  <span :class="question.label_km ? 'rp-ask__en' : 'rp-ask__km'">{{ question.label }}</span>
                </span>
              </legend>
              <div v-if="question.type === 'yes_no'" class="rp-ask__choices">
                <label v-for="choice in [true, false]" :key="String(choice)" class="rp-ask__choice" :class="[choice ? 'is-yes' : 'is-no', { 'is-on': answers[question.id] === choice }]">
                  <input v-model="answers[question.id]" type="radio" :name="question.id" :value="choice" />
                  <span class="rp-ask__dot" aria-hidden="true"><AppIcon :name="choice ? 'check' : 'x'" :size="14" /></span>
                  <span class="rp-ask__word"><span lang="km">{{ choice ? 'បាទ/ចាស' : 'ទេ' }}</span><small>{{ choice ? 'Yes' : 'No' }}</small></span>
                </label>
              </div>
              <div v-else-if="question.type === 'choice'" class="rp-ask__options">
                <label v-for="option in question.options" :key="option" class="rp-ask__choice is-yes" :class="{ 'is-on': answers[question.id] === option }">
                  <input v-model="answers[question.id]" type="radio" :name="question.id" :value="option" />
                  <span class="rp-ask__dot" aria-hidden="true"><AppIcon name="check" :size="14" /></span>
                  <span class="rp-ask__word">{{ option }}</span>
                </label>
              </div>
              <div v-else-if="question.type === 'rating'" class="rp-ask__rating">
                <div class="rp-ask__stars" role="radiogroup" :aria-label="question.label">
                  <label v-for="score in 5" :key="score" class="rp-ask__choice is-yes" :class="{ 'is-on': answers[question.id] === score }">
                    <input v-model="answers[question.id]" type="radio" :name="question.id" :value="score" />
                    <span class="rp-ask__score">{{ score }}</span>
                  </label>
                </div>
                <p class="rp-ask__scale"><span>1 · ខ្សោយ / Poor</span><span>5 · ល្អណាស់ / Excellent</span></p>
              </div>
              <textarea v-else v-model="answers[question.id]" class="rp-ask__input" rows="3" maxlength="1000" :aria-label="question.label" placeholder="សរសេរចម្លើយរបស់អ្នក / Type your answer"></textarea>
              <p v-if="question.maps_to === 'photo_consent'" class="rp-ask__note">អ្នកអាចប្ដូរចម្លើយនេះពេលក្រោយ / You can change this later.</p>
            </fieldset>

            <p v-if="answerError" class="rp-ask__error" role="alert"><AppIcon name="alert-circle" :size="16" />{{ answerError }}</p>
            <div class="rp-ask__actions">
              <button v-if="editingAnswers" type="button" class="rp-btn rp-btn--ghost" :disabled="answerSaving" @click="editingAnswers = false">បោះបង់ / Cancel</button>
              <button type="submit" class="rp-btn rp-btn--primary rp-ask__save" :disabled="answerSaving || !allAnswered" :aria-busy="answerSaving" aria-describedby="rp-ask-hint">
                <AppIcon name="check" :size="17" />{{ answerSaving ? 'កំពុងរក្សាទុក… / Saving…' : 'រក្សាទុកចម្លើយ / Save answers' }}
              </button>
            </div>
            <p v-if="!allAnswered" id="rp-ask-hint" class="rp-ask__hint">ឆ្លើយសំណួរដែលត្រូវការ ដើម្បីរក្សាទុក / Answer the required questions to save</p>
          </form>
        </section>

        <section v-else-if="askAfter" class="rp-ask rp-ask--done" aria-labelledby="rp-ask-done-title">
          <header class="rp-ask__head">
            <span class="rp-ask__badge" aria-hidden="true"><AppIcon name="check" :size="20" /></span>
            <div class="rp-ask__title">
              <h2 id="rp-ask-done-title">អរគុណ!<span>Thank you — your answers are saved</span></h2>
            </div>
            <button type="button" class="rp-btn rp-btn--ghost rp-ask__change" @click="changeAnswers"><AppIcon name="pen" :size="14" />ប្ដូរ / Change</button>
          </header>
          <ul class="rp-ask__summary">
            <li v-for="question in questions" :key="question.id">
              <span class="rp-ask__icon" aria-hidden="true"><AppIcon :name="questionIcon(question)" :size="16" /></span>
              <span class="rp-ask__text"><span v-if="question.label_km" lang="km" class="rp-ask__km">{{ question.label_km }}</span><span class="rp-ask__en">{{ question.label }}</span></span>
              <strong :class="question.type === 'yes_no' && registration.after_check_in?.answers?.[question.id] === false ? 'is-no' : 'is-yes'">{{ savedAnswer(question) }}</strong>
            </li>
          </ul>
        </section>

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
            <p v-if="awaitingScan" class="rp-live"><i aria-hidden="true" />ទំព័រនេះនឹងបង្ហាញភ្លាមៗពេលអ្នកត្រូវបានស្កេន / This page updates as soon as you’re scanned</p>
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
          <p v-if="giftDesk" class="rp-gift" :class="{ 'is-given': registration.gift.given_at }">
            <AppIcon name="gift" :size="16" />
            <span v-if="registration.gift.given_at">បានទទួលអំណោយ / {{ registration.gift.name }} received at {{ fmtTime(registration.gift.given_at) }}</span>
            <span v-else>យកអំណោយរបស់អ្នកនៅតុអំណោយ / Collect your {{ registration.gift.name.toLowerCase() }} at the gift desk</span>
          </p>
          </div>
        </section>
      </template>
    </section>
  </UserLayout>
</template>

<style scoped>
.rp-gift { display: inline-flex; align-items: center; gap: 8px; margin: 10px 0 0; padding: 6px 12px; border-radius: 999px; background: #fff4dc; color: #8a5a06; font-size: .84rem; font-weight: 650; }
.rp-gift.is-given { background: #f3e8ff; color: #6b21a8; }
.rp-gift svg { flex: none; }

/* The legend floats above, so every kind of answer starts on its own line under it (like .rp-ask__choices). */
.rp-ask__options, .rp-ask__rating, .rp-ask__input { clear: both; }
.rp-ask__options { display: grid; gap: 8px; }
.rp-ask__options .rp-ask__choice { justify-content: flex-start; }
.rp-ask__stars { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; }
.rp-ask__stars .rp-ask__choice { justify-content: center; min-height: 48px; padding: 0; }
.rp-ask__score { font-size: 1.05rem; font-weight: 800; }
.rp-ask__scale { display: flex; justify-content: space-between; gap: 8px; margin: 6px 0 0; color: var(--rp-muted); font-size: .76rem; }
.rp-ask__input { width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1.5px solid #d5e0ea; border-radius: 12px; background: #fff; color: var(--rp-ink); font: inherit; font-size: .9rem; resize: vertical; }
.rp-ask__input:focus { border-color: var(--rp-brand); outline: none; box-shadow: 0 0 0 3px rgba(11, 127, 98, .16); }
.rp-ask__summary .rp-ask__text { flex: 1; }
.rp-ask__summary strong { max-width: 50%; overflow-wrap: anywhere; text-align: right; }

/* Questions after check-in */
.rp-ask { overflow: hidden; margin: 0 0 16px; border: 1px solid #cdeadf; border-radius: 20px; background: #fff; box-shadow: 0 18px 40px -28px rgba(11, 127, 98, .6); }
.rp-ask__head { display: flex; align-items: center; gap: 14px; padding: 18px 20px 16px; background: linear-gradient(135deg, #eaf8f2 0%, #fff 75%); }
.rp-ask__badge { display: grid; flex: none; width: 44px; height: 44px; place-items: center; border-radius: 14px; background: var(--rp-brand); color: #fff; box-shadow: 0 8px 18px -8px rgba(11, 127, 98, .7); }
.rp-ask__title { flex: 1; min-width: 0; }
.rp-ask__title h2 { margin: 0; font-size: 1.12rem; font-weight: 750; line-height: 1.35; }
.rp-ask__title h2 span { display: block; color: var(--rp-text); font-size: .86rem; font-weight: 600; letter-spacing: 0; }
.rp-ask__title p { margin: 4px 0 0; color: var(--rp-muted); font-size: .82rem; line-height: 1.45; }
.rp-ask__count { flex: none; align-self: flex-start; padding: 4px 10px; border: 1px solid #cdeadf; border-radius: 999px; background: #fff; color: var(--rp-brand-dark); font-size: .8rem; font-weight: 800; font-variant-numeric: tabular-nums; }
.rp-ask__progress { height: 4px; background: #e3f1eb; }
.rp-ask__progress span { display: block; height: 100%; border-radius: 0 4px 4px 0; background: var(--rp-brand); transition: width .3s ease; }

.rp-ask__form { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; padding: 16px 20px 20px; }
/* Khmer sentences have no spaces to break at; let them wrap instead of widening the card. */
.rp-ask__km, .rp-ask__en, .rp-ask__title, .rp-ask__note { overflow-wrap: anywhere; }
.rp-ask__q { min-width: 0; margin: 0; padding: 14px; border: 1px solid var(--rp-line); border-radius: 16px; background: #fbfcfd; transition: border-color .2s ease, background-color .2s ease; }
.rp-ask__q.is-answered { border-color: #cdeadf; background: #f6fbf9; }
.rp-ask__q legend { float: left; display: flex; width: 100%; gap: 12px; margin: 0 0 12px; padding: 0; }
.rp-ask__icon { display: grid; flex: none; width: 36px; height: 36px; place-items: center; border-radius: 11px; background: var(--rp-brand-soft); color: var(--rp-brand); transition: background-color .2s ease, color .2s ease; }
.rp-ask__q.is-answered .rp-ask__icon { background: var(--rp-brand); color: #fff; }
.rp-ask__text { display: grid; min-width: 0; gap: 2px; }
.rp-ask__step { color: var(--rp-brand); font-size: .72rem; font-weight: 750; letter-spacing: .02em; }
.rp-ask__km { color: var(--rp-ink); font-weight: 700; line-height: 1.55; }
.rp-ask__en { color: var(--rp-text); font-size: .88rem; line-height: 1.45; }

.rp-ask__choices { clear: both; display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.rp-ask__choice { position: relative; display: flex; min-height: 54px; align-items: center; gap: 10px; margin: 0; padding: 8px 14px; border: 1.5px solid #d5e0ea; border-radius: 14px; background: #fff; color: var(--rp-ink); font-weight: 700; cursor: pointer; transition: border-color .15s ease, background-color .15s ease, color .15s ease, box-shadow .15s ease; }
.rp-ask__choice input { position: absolute; opacity: 0; pointer-events: none; }
.rp-ask__choice:hover { border-color: #9fd8c4; box-shadow: 0 4px 12px -8px rgba(23, 54, 95, .35); }
.rp-ask__choice:has(input:focus-visible) { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }
.rp-ask__dot { display: grid; flex: none; width: 26px; height: 26px; place-items: center; border: 1.5px solid #c9d6e2; border-radius: 50%; color: #94a3b8; transition: inherit; }
.rp-ask__word { display: grid; line-height: 1.2; }
.rp-ask__word small { font-size: .76rem; font-weight: 600; opacity: .8; }
.rp-ask__choice.is-yes.is-on { border-color: var(--rp-brand); background: var(--rp-brand); color: #fff; box-shadow: 0 8px 18px -8px rgba(11, 127, 98, .6); }
.rp-ask__choice.is-no.is-on { border-color: #334155; background: #334155; color: #fff; box-shadow: 0 8px 18px -8px rgba(51, 65, 85, .55); }
.rp-ask__choice.is-on .rp-ask__dot { border-color: #fff; background: #fff; }
.rp-ask__choice.is-yes.is-on .rp-ask__dot { color: var(--rp-brand); }
.rp-ask__choice.is-no.is-on .rp-ask__dot { color: #334155; }
.rp-ask__note { clear: both; margin: 10px 0 0; color: var(--rp-muted); font-size: .76rem; }

.rp-ask__error { display: flex; align-items: center; gap: 8px; margin: 0; padding: 10px 12px; border-radius: 10px; background: #fef4f3; color: #b42318; font-size: .86rem; font-weight: 600; }
.rp-ask__actions { display: flex; gap: 10px; margin-top: 4px; }
.rp-ask__save { flex: 1; min-height: 50px; font-size: .95rem; }
.rp-ask__save:disabled { background: #a9cfc2; box-shadow: none; cursor: not-allowed; }
.rp-ask__hint { margin: -4px 0 0; color: var(--rp-muted); font-size: .78rem; text-align: center; }

.rp-ask--done .rp-ask__head { padding-bottom: 12px; }
.rp-ask__change { flex: none; min-height: 36px; padding: 0 12px; font-size: .82rem; }
.rp-ask__summary { display: grid; gap: 8px; margin: 0; padding: 4px 20px 18px; list-style: none; }
.rp-ask__summary li { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 1px solid var(--rp-line); border-radius: 14px; background: #fbfcfd; }
.rp-ask__summary .rp-ask__km { font-size: .9rem; line-height: 1.4; }
.rp-ask__summary .rp-ask__en { font-size: .8rem; }
.rp-ask__summary strong { display: inline-flex; flex: none; align-items: center; gap: 5px; margin-left: auto; padding: 4px 10px; border-radius: 999px; font-size: .78rem; }
.rp-ask__summary strong.is-yes { background: var(--rp-brand-soft); color: #075e48; }
.rp-ask__summary strong.is-no { background: #eef2f6; color: #475569; }

@media (max-width: 480px) {
  .rp-ask__head { padding: 16px 16px 14px; gap: 12px; }
  .rp-ask__badge { width: 40px; height: 40px; }
  .rp-ask__form { padding: 14px 14px 16px; }
  .rp-ask__q { padding: 12px; }
  .rp-ask__choice { padding: 8px 10px; }
  .rp-ask__summary { padding: 4px 14px 16px; }
  .rp-ask__actions { flex-direction: column-reverse; }
  .rp-ask__save { white-space: normal; }
}
@media (prefers-reduced-motion: reduce) { .rp-ask__progress span, .rp-ask__q, .rp-ask__icon, .rp-ask__choice { transition: none; } }
.rp-checked { display: flex; align-items: center; gap: 14px; margin: 0 0 16px; padding: 16px 18px; border: 1px solid #9fd8c4; border-radius: 16px; background: linear-gradient(135deg, #e8f7f1, #f4fbf8); color: #075e48; animation: rp-pop .45s cubic-bezier(.2, .9, .3, 1.3); }
.rp-checked__icon { display: grid; flex: none; width: 44px; height: 44px; place-items: center; border-radius: 50%; background: #0b7f62; color: #fff; box-shadow: 0 0 0 6px rgba(11, 127, 98, .14); }
.rp-checked strong { display: block; color: #064e3b; font-size: 1.02rem; }
.rp-checked p { margin: 2px 0 0; font-size: .88rem; }
.rp-live { display: inline-flex; align-items: center; gap: 8px; margin: 4px 0 0; color: var(--rp-muted); font-size: .78rem; text-align: center; }
.rp-live i { flex: none; width: 8px; height: 8px; border-radius: 50%; background: #10b981; animation: rp-pulse 1.6s ease-in-out infinite; }
@keyframes rp-pop { from { opacity: 0; transform: scale(.94) translateY(-6px); } to { opacity: 1; transform: none; } }
@keyframes rp-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, .45); } 50% { box-shadow: 0 0 0 5px rgba(16, 185, 129, 0); } }
@media (prefers-reduced-motion: reduce) { .rp-checked, .rp-live i { animation: none; } }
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
/* Phones: the day on one line, its status underneath, instead of squeezing both side by side. */
@media (max-width: 480px) {
  .rp-days li { flex-direction: column; align-items: flex-start; gap: 6px; }
  .rp-days li span { flex-wrap: nowrap; }
  .rp-days li b { white-space: nowrap; }
}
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
