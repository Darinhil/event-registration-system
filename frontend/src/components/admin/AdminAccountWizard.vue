<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import AppIcon from '../AppIcon.vue'
import api from '../../services/api'
import { MASTER_ADMIN_WARNING, ROLE_GROUPS, STAFF_ROLES, generatePassword, roleOf } from '../../utils/staffRoles'

// "Add an account" in four steps, like adding a user in Microsoft 365: Basics → Sign-in → Role → Review.
const props = defineProps({
  // Accounts already in the list, to catch a repeated email before the server does.
  accounts: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'created'])

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const PHONE_RE = /^[+]?[0-9][0-9\s().-]{7,24}$/
const STEPS = [
  { key: 'basics', label: 'Basics', title: 'Set up the basics', guide: 'Enter their name and the work email they’ll sign in with. The display name fills in by itself — change it if they go by another name.' },
  { key: 'signin', label: 'Sign-in', title: 'Choose how they sign in', guide: 'Let the system make a strong password, or type one yourself. Asking them to change it the first time keeps their account private.' },
  { key: 'role', label: 'Role', title: 'Give the right access', guide: 'Pick the role that matches their job. Give people only the access they need — you can change it later.' },
  { key: 'review', label: 'Review', title: 'Review and finish', guide: 'Check the details. Use Edit to fix anything, then select Create account.' },
]

const form = reactive({ firstName: '', lastName: '', displayName: '', email: '', phone: '', autoPassword: true, password: '', mustChange: true, role: 'event_admin' })
const displayEdited = ref(false)
const touched = reactive({})
const serverErrors = reactive({})
const step = ref(0)
const visited = reactive([true, false, false, false])
const showPassword = ref(false)
const saving = ref(false)
const formError = ref('')
const headingEl = ref(null)

watch(() => [form.firstName, form.lastName], () => {
  if (!displayEdited.value) form.displayName = `${form.firstName.trim()} ${form.lastName.trim()}`.trim()
})
const onDisplayInput = () => { displayEdited.value = form.displayName.trim() !== '' }

// A server message about a field stays until that field changes.
for (const key of ['displayName', 'email', 'phone', 'password', 'role']) watch(() => form[key], () => { delete serverErrors[key] })

const takenEmails = computed(() => new Set(props.accounts.map((account) => (account.email || '').toLowerCase())))
const fieldErrors = computed(() => {
  const email = form.email.trim().toLowerCase()
  return {
    firstName: form.firstName.trim().length > 50 ? 'Use 50 characters or fewer.' : '',
    lastName: form.lastName.trim().length > 50 ? 'Use 50 characters or fewer.' : '',
    displayName: serverErrors.displayName || (!form.displayName.trim() ? 'Enter the name people will see.' : form.displayName.trim().length > 100 ? 'Use 100 characters or fewer.' : ''),
    email: serverErrors.email || (!email ? 'Enter their work email.' : !EMAIL_RE.test(email) ? 'Enter a valid email, like name@company.com.' : takenEmails.value.has(email) ? 'This email already has an admin account.' : ''),
    phone: serverErrors.phone || (form.phone.trim() && !PHONE_RE.test(form.phone.trim()) ? 'Enter a phone number, like 012 345 678.' : ''),
    password: serverErrors.password || (form.autoPassword ? '' : !form.password ? 'Type a password, or let the system create one.' : form.password.length < 8 ? 'Use at least 8 characters.' : ''),
    role: serverErrors.role || (roleOf(form.role) ? '' : 'Choose a role.'),
  }
})
const STEP_FIELDS = [['firstName', 'lastName', 'displayName', 'email', 'phone'], ['password'], ['role'], []]
const stepValid = (index) => STEP_FIELDS[index].every((key) => !fieldErrors.value[key])
const allValid = computed(() => [0, 1, 2].every(stepValid))
const showError = (key) => (touched[key] || serverErrors[key] ? fieldErrors.value[key] : '')
const touch = (key) => { touched[key] = true }

// Step list: the open step, a finished one (✓) and one with something to fix (✕).
const stepState = (index) => {
  if (index === step.value) return 'current'
  if (index < 3 && visited[index] && !stepValid(index)) return 'problem'
  if (index === 3 && visited[3] && !allValid.value) return 'problem'
  return visited[index] ? 'done' : 'todo'
}
// Once the basics are right, any step can be opened from the list.
const canOpen = (index) => index === step.value || index === 0 || stepValid(0)

const go = async (index) => {
  if (!canOpen(index)) return
  STEP_FIELDS[step.value].forEach(touch)
  visited[index] = true
  step.value = index
  formError.value = ''
  await nextTick()
  headingEl.value?.focus()
}
const next = () => {
  if (step.value === 3) return create()
  if (!stepValid(step.value)) { STEP_FIELDS[step.value].forEach(touch); return }
  go(step.value + 1)
}
const back = () => { if (step.value > 0) go(step.value - 1) }

const missing = computed(() => {
  if (step.value === 0) return fieldErrors.value.displayName || fieldErrors.value.email ? 'Add a display name and a valid work email to continue.' : (fieldErrors.value.phone || fieldErrors.value.firstName || fieldErrors.value.lastName ? 'Fix the highlighted field to continue.' : '')
  if (step.value === 1) return fieldErrors.value.password ? 'Type a password of at least 8 characters, or let the system create one.' : ''
  if (step.value === 2) return fieldErrors.value.role ? 'Choose a role to continue.' : ''
  return ''
})

const selectedRole = computed(() => roleOf(form.role))
const isMaster = computed(() => form.role === 'admin')
const reviewProblems = computed(() => [
  !stepValid(0) && { step: 0, text: fieldErrors.value.email && !fieldErrors.value.displayName ? fieldErrors.value.email : 'Add a display name and a valid work email.' },
  !stepValid(1) && { step: 1, text: 'Choose a password, or let the system create one.' },
  !stepValid(2) && { step: 2, text: 'Choose a role.' },
].filter(Boolean))

// The guide beside the form: where you are, what to do, and anything to watch out for.
const guideMessages = computed(() => {
  const messages = []
  if (formError.value) messages.push({ type: 'error', text: formError.value })
  if (step.value === 3) reviewProblems.value.forEach((problem) => messages.push({ type: 'error', text: problem.text }))
  else if (missing.value && STEP_FIELDS[step.value].some((key) => touched[key] || serverErrors[key])) messages.push({ type: 'error', text: missing.value })
  if (isMaster.value && step.value >= 2) messages.push({ type: 'warn', text: MASTER_ADMIN_WARNING })
  if (!form.mustChange && step.value >= 1) messages.push({ type: 'warn', text: 'You will know their password. Asking them to change it when they first sign in keeps their account private.' })
  return messages
})

const dirty = computed(() => Boolean(form.firstName || form.lastName || form.displayName || form.email || form.phone || form.password) || form.role !== 'event_admin' || !form.autoPassword || !form.mustChange)
defineExpose({ dirty })

const create = async () => {
  if (saving.value) return
  if (!allValid.value) { [0, 1, 2].forEach((index) => { visited[index] = true; STEP_FIELDS[index].forEach(touch) }); return }
  saving.value = true
  formError.value = ''
  const password = form.autoPassword ? generatePassword() : form.password
  try {
    const { data } = await api.post('/admin/admin-accounts', {
      name: form.displayName.trim(),
      email: form.email.trim(),
      phone: form.phone.trim() || null,
      password,
      role: form.role,
      must_change_password: form.mustChange,
    })
    emit('created', { account: data.data, password, autoPassword: form.autoPassword })
  } catch (error) {
    const errors = error.response?.data?.errors
    if (error.response?.status === 422 && errors) {
      const map = { name: 'displayName', email: 'email', phone: 'phone', password: 'password', role: 'role' }
      for (const [field, key] of Object.entries(map)) if (errors[field]?.[0]) { serverErrors[key] = errors[field][0]; touched[key] = true }
      const firstStep = STEP_FIELDS.findIndex((keys) => keys.some((key) => serverErrors[key]))
      if (firstStep >= 0) await go(firstStep)
      else formError.value = Object.values(errors).flat()[0]
    } else {
      formError.value = error.response ? (error.response.data?.message || 'The account couldn’t be created. Please try again.') : 'We couldn’t reach the server. Your details are still here — try again.'
    }
  } finally {
    saving.value = false
  }
}

onMounted(() => document.getElementById('aw-first')?.focus())
</script>

<template>
  <section class="aw" aria-labelledby="aw-title">
    <header class="aw-head">
      <div>
        <p class="aw-eyebrow">Admin accounts</p>
        <h1 id="aw-title">Add an account</h1>
      </div>
      <button type="button" class="aw-close" aria-label="Close and go back to the list" title="Close" @click="emit('close')"><AppIcon name="x" :size="20" /></button>
    </header>

    <div class="aw-layout">
      <nav class="aw-steps" aria-label="Steps">
        <ol>
          <li v-for="(item, index) in STEPS" :key="item.key">
            <button type="button" class="aw-step" :class="`is-${stepState(index)}`" :disabled="!canOpen(index)" :aria-current="index === step ? 'step' : undefined" @click="go(index)">
              <span class="aw-step-dot" aria-hidden="true">
                <AppIcon v-if="stepState(index) === 'done'" name="check" :size="14" />
                <AppIcon v-else-if="stepState(index) === 'problem'" name="x" :size="14" />
              </span>
              <span class="aw-step-label">{{ item.label }}</span>
              <span class="sr-only">{{ { done: ' — done', problem: ' — needs attention', todo: '', current: ' — current step' }[stepState(index)] }}</span>
            </button>
          </li>
        </ol>
      </nav>

      <aside class="aw-guide" aria-live="polite">
        <p class="aw-guide-step">Step {{ step + 1 }} of {{ STEPS.length }}</p>
        <h2>{{ STEPS[step].title }}</h2>
        <p>{{ STEPS[step].guide }}</p>
        <p v-for="message in guideMessages" :key="message.text" class="aw-note" :class="`aw-note--${message.type}`"><AppIcon :name="message.type === 'error' ? 'alert-circle' : 'info'" :size="15" />{{ message.text }}</p>
      </aside>

      <form class="aw-card" novalidate @submit.prevent="next">
        <h2 ref="headingEl" class="aw-card-title" tabindex="-1">{{ STEPS[step].title }}</h2>

        <!-- 1. Basics -->
        <div v-if="step === 0" class="aw-fields">
          <div class="aw-row">
            <div class="aw-field" :class="{ 'has-error': showError('firstName') }">
              <label for="aw-first">First name</label>
              <input id="aw-first" v-model="form.firstName" type="text" maxlength="50" autocomplete="off" @blur="touch('firstName')" />
              <p v-if="showError('firstName')" class="aw-err">{{ showError('firstName') }}</p>
            </div>
            <div class="aw-field" :class="{ 'has-error': showError('lastName') }">
              <label for="aw-last">Last name</label>
              <input id="aw-last" v-model="form.lastName" type="text" maxlength="50" autocomplete="off" @blur="touch('lastName')" />
              <p v-if="showError('lastName')" class="aw-err">{{ showError('lastName') }}</p>
            </div>
          </div>
          <div class="aw-field" :class="{ 'has-error': showError('displayName') }">
            <label for="aw-display">Display name <span class="aw-req" aria-hidden="true">*</span></label>
            <input id="aw-display" v-model="form.displayName" type="text" maxlength="100" autocomplete="off" required :aria-invalid="!!showError('displayName')" aria-describedby="aw-display-hint" @input="onDisplayInput" @blur="touch('displayName')" />
            <p v-if="showError('displayName')" class="aw-err">{{ showError('displayName') }}</p>
            <p id="aw-display-hint" class="aw-hint">Shown across the admin area. It fills in from the first and last name.</p>
          </div>
          <div class="aw-field" :class="{ 'has-error': showError('email') }">
            <label for="aw-email">Work email <span class="aw-req" aria-hidden="true">*</span></label>
            <input id="aw-email" v-model="form.email" type="email" inputmode="email" autocomplete="off" spellcheck="false" placeholder="name@company.com" required :aria-invalid="!!showError('email')" aria-describedby="aw-email-hint" @blur="touch('email')" />
            <p v-if="showError('email')" class="aw-err">{{ showError('email') }}</p>
            <p id="aw-email-hint" class="aw-hint">They sign in with this email.</p>
          </div>
          <div class="aw-field" :class="{ 'has-error': showError('phone') }">
            <label for="aw-phone">Phone number <span class="aw-optional">Optional</span></label>
            <input id="aw-phone" v-model="form.phone" type="tel" inputmode="tel" autocomplete="off" placeholder="012 345 678" aria-describedby="aw-phone-hint" @blur="touch('phone')" />
            <p v-if="showError('phone')" class="aw-err">{{ showError('phone') }}</p>
            <p id="aw-phone-hint" class="aw-hint">They can also sign in with this number.</p>
          </div>
        </div>

        <!-- 2. Sign-in -->
        <div v-else-if="step === 1" class="aw-fields">
          <label class="aw-check">
            <input v-model="form.autoPassword" type="checkbox" />
            <span><strong>Create a password automatically</strong><small>A strong password is made for you. You’ll see it once, after the account is created, so you can share it.</small></span>
          </label>
          <div v-if="!form.autoPassword" class="aw-field aw-indent" :class="{ 'has-error': showError('password') }">
            <label for="aw-password">Password <span class="aw-req" aria-hidden="true">*</span></label>
            <div class="aw-password">
              <input id="aw-password" v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="new-password" :aria-invalid="!!showError('password')" aria-describedby="aw-password-rule" @blur="touch('password')" />
              <button type="button" class="aw-icon-btn" :aria-pressed="showPassword" :aria-label="showPassword ? 'Hide password' : 'Show password'" @click="showPassword = !showPassword"><AppIcon :name="showPassword ? 'eye-off' : 'eye'" :size="18" /></button>
            </div>
            <p v-if="showError('password')" class="aw-err">{{ showError('password') }}</p>
            <p id="aw-password-rule" class="aw-rule" :class="{ 'is-met': form.password.length >= 8 }"><AppIcon :name="form.password.length >= 8 ? 'check-circle' : 'circle-dot'" :size="14" />At least 8 characters</p>
          </div>
          <label class="aw-check">
            <input v-model="form.mustChange" type="checkbox" />
            <span><strong>Ask them to choose a new password when they first sign in</strong><small>Recommended. Until they do, they can’t open anything else.</small></span>
          </label>
        </div>

        <!-- 3. Role -->
        <fieldset v-else-if="step === 2" class="aw-roles">
          <legend class="sr-only">Role</legend>
          <template v-for="group in ROLE_GROUPS" :key="group.value">
            <p class="aw-group">{{ group.label }}</p>
            <label v-for="role in STAFF_ROLES.filter((r) => r.group === group.value)" :key="role.value" class="aw-role" :class="{ 'is-selected': form.role === role.value, 'is-full': role.group === 'full' }">
              <input v-model="form.role" type="radio" name="aw-role" :value="role.value" />
              <span><strong>{{ role.label }}<em v-if="role.value === 'event_admin'" class="aw-tag">Most common</em></strong><small>{{ role.description }}</small></span>
            </label>
          </template>
          <p v-if="isMaster" class="aw-callout" role="alert"><AppIcon name="shield-check" :size="16" />{{ MASTER_ADMIN_WARNING }}</p>
        </fieldset>

        <!-- 4. Review -->
        <div v-else class="aw-review">
          <div v-if="reviewProblems.length" class="aw-problems" role="alert">
            <p v-for="problem in reviewProblems" :key="problem.step"><AppIcon name="x" :size="15" />{{ problem.text }} <button type="button" class="aw-link" @click="go(problem.step)">Fix it</button></p>
          </div>
          <p v-if="formError" class="aw-problems" role="alert"><AppIcon name="alert-circle" :size="15" />{{ formError }}</p>

          <section class="aw-summary">
            <header><h3>Name and contact</h3><button type="button" class="aw-link" aria-label="Edit name and contact" @click="go(0)">Edit</button></header>
            <dl>
              <div><dt>Display name</dt><dd>{{ form.displayName.trim() || '—' }}</dd></div>
              <div><dt>Work email</dt><dd>{{ form.email.trim() || '—' }}</dd></div>
              <div><dt>Phone</dt><dd>{{ form.phone.trim() || 'Not added' }}</dd></div>
            </dl>
          </section>
          <section class="aw-summary">
            <header><h3>Sign-in</h3><button type="button" class="aw-link" aria-label="Edit sign-in" @click="go(1)">Edit</button></header>
            <dl>
              <div><dt>Password</dt><dd>{{ form.autoPassword ? 'Created automatically' : 'Set by you' }}</dd></div>
              <div><dt>First sign-in</dt><dd>{{ form.mustChange ? 'They choose a new password' : 'They keep this password' }}</dd></div>
            </dl>
          </section>
          <section class="aw-summary">
            <header><h3>Role and access</h3><button type="button" class="aw-link" aria-label="Edit role" @click="go(2)">Edit</button></header>
            <dl>
              <div><dt>Role</dt><dd>{{ selectedRole?.label || '—' }}</dd></div>
              <div class="aw-wide"><dt>What they can do</dt><dd>{{ selectedRole?.description }}</dd></div>
            </dl>
            <p v-if="isMaster" class="aw-callout"><AppIcon name="shield-check" :size="16" />{{ MASTER_ADMIN_WARNING }}</p>
          </section>
        </div>

        <footer class="aw-actions">
          <p v-if="missing && step < 3" class="aw-missing">{{ missing }}</p>
          <button v-if="step > 0" type="button" class="aw-btn aw-btn--ghost" :disabled="saving" @click="back"><AppIcon name="arrow-left" :size="16" />Back</button>
          <button type="submit" class="aw-btn aw-btn--primary" :disabled="saving || (step < 3 ? !stepValid(step) : !allValid)" :aria-busy="saving">
            <span v-if="saving" class="aw-spinner" aria-hidden="true"></span>
            {{ step < 3 ? 'Next' : saving ? 'Creating account…' : 'Create account' }}
            <AppIcon v-if="step < 3" name="arrow-right" :size="16" />
          </button>
        </footer>
      </form>
    </div>
  </section>
</template>

<style scoped>
/* The site-wide stylesheet gives every button a top margin and padding, and every label a grid. */
.aw button { margin: 0; }
.aw { --aw-ink: #0f1c2e; --aw-text: #33475b; --aw-muted: #5f7286; --aw-line: #e3e9f0; --aw-green: #0b7f62; --aw-green-dark: #086a51; --aw-green-soft: #e8f5f0; --aw-red: #b42318; --aw-amber: #8a5a06; color: var(--aw-text); }
.aw-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 22px; }
.aw-eyebrow { margin: 0 0 6px; color: var(--aw-green); font-size: .7rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
.aw-head h1 { margin: 0; color: var(--aw-ink); font-size: clamp(1.5rem, 2.4vw, 1.85rem); font-weight: 700; letter-spacing: -.02em; }
.aw-close { display: grid; width: 42px; height: 42px; flex: none; place-items: center; padding: 0; border: 1px solid var(--aw-line); border-radius: 10px; background: #fff; color: var(--aw-muted); cursor: pointer; }
.aw-close:hover { background: #f6f8fa; color: var(--aw-ink); }

.aw-layout { display: grid; grid-template-columns: 200px minmax(0, 1fr) 280px; grid-template-areas: "steps card guide"; gap: 24px; align-items: start; }
.aw-steps { grid-area: steps; position: sticky; top: 92px; }
.aw-steps ol { position: relative; display: grid; gap: 4px; margin: 0; padding: 0; list-style: none; }
.aw-steps li { position: relative; }
/* A line from each dot's centre to the next one; the dots sit on top of it. */
.aw-steps li:not(:last-child)::after { content: ""; position: absolute; top: 24px; bottom: -28px; left: 23px; width: 2px; background: var(--aw-line); }
.aw-step { display: flex; width: 100%; min-height: 48px; align-items: center; gap: 12px; padding: 6px 10px; border: 0; border-radius: 10px; background: none; color: var(--aw-text); font: inherit; font-size: .9rem; text-align: left; cursor: pointer; }
.aw-step:hover:not(:disabled) { background: #f1f5f9; }
.aw-step:disabled { cursor: not-allowed; opacity: .55; }
.aw-step-dot { position: relative; z-index: 1; display: grid; width: 28px; height: 28px; flex: none; place-items: center; border: 2px solid #b9c6d3; border-radius: 50%; background: #fff; }
.aw-step.is-current { color: var(--aw-ink); font-weight: 700; }
.aw-step.is-current .aw-step-dot { border-color: var(--aw-green); background: var(--aw-green); box-shadow: 0 0 0 4px var(--aw-green-soft); }
.aw-step.is-done .aw-step-dot { border-color: var(--aw-green); background: var(--aw-green-soft); color: var(--aw-green); }
.aw-step.is-problem { color: var(--aw-red); }
.aw-step.is-problem .aw-step-dot { border-color: var(--aw-red); background: #fef4f3; color: var(--aw-red); }

.aw-guide { grid-area: guide; position: sticky; top: 92px; display: grid; gap: 8px; padding: 18px; border: 1px solid #cfe6dd; border-radius: 14px; background: #f4fbf8; }
.aw-guide-step { margin: 0; color: var(--aw-green); font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
.aw-guide h2 { margin: 0; color: var(--aw-ink); font-size: 1rem; font-weight: 700; }
.aw-guide p { margin: 0; font-size: .86rem; line-height: 1.55; }
.aw-note { display: flex; gap: 8px; padding: 9px 11px; border: 1px solid; border-radius: 9px; font-weight: 550; }
.aw-note svg { flex: none; margin-top: 2px; }
.aw-note--warn { border-color: #f1d8a8; background: #fffaf0; color: var(--aw-amber); }
.aw-note--error { border-color: #f5c2bd; background: #fef4f3; color: var(--aw-red); }

.aw-card { grid-area: card; min-width: 0; padding: 26px 28px 22px; border: 1px solid var(--aw-line); border-radius: 14px; background: #fff; box-shadow: 0 1px 2px rgba(15, 28, 46, .04), 0 6px 20px rgba(15, 28, 46, .04); }
.aw-card-title { margin: 0 0 20px; color: var(--aw-ink); font-size: 1.2rem; font-weight: 700; outline: none; }
.aw-fields { display: grid; gap: 18px; }
.aw-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.aw-field { display: grid; align-content: start; gap: 6px; }
.aw-field > label { display: block; margin: 0; color: var(--aw-ink); font-size: .84rem; font-weight: 600; }
.aw-req { color: var(--aw-red); }
.aw-optional { margin-left: 4px; color: var(--aw-muted); font-size: .74rem; font-weight: 500; }
.aw-field input { width: 100%; height: 44px; box-sizing: border-box; margin: 0; padding: 0 14px; border: 1px solid #cfd9e3; border-radius: 9px; background: #fff; color: var(--aw-ink); font: inherit; font-size: .9rem; }
.aw-field input::placeholder { color: #8a9bab; }
.aw-field input:focus { border-color: var(--aw-green); outline: none; box-shadow: 0 0 0 3px rgba(11, 127, 98, .16); }
.aw-field.has-error input { border-color: var(--aw-red); }
.aw-err { margin: 0; color: var(--aw-red); font-size: .8rem; font-weight: 550; }
.aw-hint { margin: 0; color: var(--aw-muted); font-size: .8rem; line-height: 1.45; }
.aw-rule { display: flex; align-items: center; gap: 6px; margin: 0; color: var(--aw-muted); font-size: .8rem; }
.aw-rule.is-met { color: var(--aw-green); }
.aw-password { position: relative; }
.aw-password input { padding-right: 48px; }
.aw-icon-btn { position: absolute; top: 4px; right: 4px; display: grid; width: 36px; height: 36px; place-items: center; padding: 0; border: 0; border-radius: 7px; background: transparent; color: var(--aw-muted); cursor: pointer; }
.aw-icon-btn:hover { background: rgba(15, 28, 46, .06); color: var(--aw-ink); }
.aw-indent { margin-left: 30px; }

.aw-check { display: flex; align-items: flex-start; gap: 12px; padding: 14px; border: 1px solid var(--aw-line); border-radius: 10px; cursor: pointer; }
.aw-check:hover { border-color: #b3c2d0; }
.aw-check input, .aw-role input { width: 18px; height: 18px; flex: none; margin: 2px 0 0; accent-color: var(--aw-green); }
.aw-check span, .aw-role span { display: grid; gap: 3px; }
.aw-check strong, .aw-role strong { color: var(--aw-ink); font-size: .88rem; font-weight: 650; }
.aw-check small, .aw-role small { color: var(--aw-muted); font-size: .8rem; line-height: 1.45; }

.aw-roles { display: grid; gap: 8px; margin: 0; padding: 0; border: 0; }
.aw-group { margin: 10px 0 2px; color: var(--aw-muted); font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
.aw-group:first-of-type { margin-top: 0; }
.aw-role { display: flex; align-items: flex-start; gap: 12px; padding: 13px 14px; border: 1px solid var(--aw-line); border-radius: 10px; cursor: pointer; transition: border-color .15s ease, background-color .15s ease; }
.aw-role:hover { border-color: #b3c2d0; }
.aw-role.is-selected { border-color: var(--aw-green); background: #f4fbf8; box-shadow: inset 0 0 0 1px var(--aw-green); }
.aw-role.is-full.is-selected { border-color: #d69e2e; background: #fffaf0; box-shadow: inset 0 0 0 1px #d69e2e; }
.aw-tag { margin-left: 8px; padding: 2px 8px; border-radius: 999px; background: var(--aw-green-soft); color: var(--aw-green-dark); font-size: .68rem; font-style: normal; font-weight: 700; }
.aw-callout { display: flex; align-items: flex-start; gap: 8px; margin: 6px 0 0; padding: 10px 12px; border: 1px solid #f1d8a8; border-radius: 9px; background: #fffaf0; color: var(--aw-amber); font-size: .84rem; font-weight: 550; line-height: 1.45; }
.aw-callout svg { flex: none; margin-top: 2px; }

.aw-review { display: grid; gap: 14px; }
.aw-problems { display: grid; gap: 6px; margin: 0; padding: 12px 14px; border: 1px solid #f5c2bd; border-radius: 10px; background: #fef4f3; color: var(--aw-red); font-size: .86rem; font-weight: 600; }
.aw-problems p { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 0; }
.aw-summary { padding: 14px 16px; border: 1px solid var(--aw-line); border-radius: 10px; }
.aw-summary header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
.aw-summary h3 { margin: 0; color: var(--aw-ink); font-size: .9rem; font-weight: 700; }
.aw-summary dl { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 20px; margin: 0; }
.aw-summary dt { color: var(--aw-muted); font-size: .76rem; }
.aw-summary dd { margin: 2px 0 0; color: var(--aw-ink); font-size: .88rem; font-weight: 550; overflow-wrap: anywhere; }
.aw-wide { grid-column: 1 / -1; }
.aw-link { padding: 2px 4px; border: 0; border-radius: 5px; background: none; color: var(--aw-green); font: inherit; font-size: .84rem; font-weight: 650; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }
.aw-link:hover { color: var(--aw-green-dark); }

.aw-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 10px; margin-top: 24px; padding-top: 18px; border-top: 1px solid #eef2f6; }
.aw-missing { flex: 1 1 220px; margin: 0; color: var(--aw-muted); font-size: .8rem; }
.aw-btn { display: inline-flex; min-height: 42px; align-items: center; justify-content: center; gap: 8px; padding: 0 18px; border: 1px solid transparent; border-radius: 9px; font: inherit; font-size: .88rem; font-weight: 650; cursor: pointer; }
.aw-btn:disabled { cursor: not-allowed; opacity: .5; }
.aw-btn[aria-busy="true"] { cursor: progress; opacity: .85; }
.aw-btn--primary { min-width: 120px; background: var(--aw-green); color: #fff; }
.aw-btn--primary:not(:disabled):hover { background: var(--aw-green-dark); }
.aw-btn--ghost { border-color: #cfd9e3; background: #fff; color: var(--aw-ink); }
.aw-btn--ghost:not(:disabled):hover { background: #f6f8fa; }
.aw-spinner { width: 15px; height: 15px; border: 2px solid rgba(255, 255, 255, .45); border-top-color: #fff; border-radius: 50%; animation: aw-spin .7s linear infinite; }
@keyframes aw-spin { to { transform: rotate(360deg); } }
.aw-btn:focus-visible, .aw-step:focus-visible, .aw-close:focus-visible, .aw-link:focus-visible, .aw-icon-btn:focus-visible { outline: 3px solid rgba(11, 127, 98, .35); outline-offset: 2px; }
.sr-only { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }

@media (max-width: 1180px) {
  .aw-layout { grid-template-columns: 190px minmax(0, 1fr); grid-template-areas: "steps guide" "steps card"; }
  .aw-guide { position: static; }
}
/* Phones: the guide sits above the form and the steps become a row. */
@media (max-width: 760px) {
  .aw-layout { grid-template-columns: minmax(0, 1fr); grid-template-areas: "steps" "guide" "card"; gap: 14px; }
  .aw-steps { position: static; width: 100%; }
  .aw-steps ol { width: 100%; grid-template-columns: repeat(4, minmax(0, 1fr)); }
  /* The form card already shows the step title. */
  .aw-guide h2 { display: none; }
  .aw-steps li:not(:last-child)::after { top: 17px; right: calc(-50% - 4px); bottom: auto; left: 50%; width: auto; height: 2px; }
  .aw-step { flex-direction: column; gap: 6px; min-height: 0; padding: 4px 2px; font-size: .74rem; text-align: center; }
  .aw-card { padding: 20px 16px 18px; }
  .aw-row, .aw-summary dl { grid-template-columns: minmax(0, 1fr); }
  .aw-indent { margin-left: 0; }
  .aw-actions .aw-btn { flex: 1 1 auto; }
}
@media (prefers-reduced-motion: reduce) { .aw-spinner { animation: none; } .aw-role { transition: none; } }
</style>
