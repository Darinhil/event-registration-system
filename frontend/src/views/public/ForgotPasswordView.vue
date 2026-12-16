<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api from '../../services/api'
import { useAuthStore } from '../../stores/auth'
import UserLayout from '../../layouts/UserLayout.vue'
import AppIcon from '../../components/AppIcon.vue'
import TwoFactorStep from '../../components/TwoFactorStep.vue'
import logo from '../../assets/LLEE_Cambodia_Inverse_L.png'

// "Forgot password?": an emailed 6-digit code (AuthController::sendResetCode), then a new password.
const router = useRouter()
const route = useRoute()
const auth = useAuthStore()
const keepRedirect = computed(() => (typeof route.query.redirect === 'string' ? { redirect: route.query.redirect } : undefined))
const focus = (id) => nextTick(() => document.getElementById(id)?.focus())
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const RESEND_SECONDS = 60

// The sign-in page passes the email typed there (in history state, so it never shows in the address bar).
const step = ref('email')
const form = reactive({ email: EMAIL_RE.test(window.history.state?.email || '') ? window.history.state.email : '', code: '', password: '', passwordConfirmation: '' })
const errors = reactive({})
const formError = ref('')
const busy = ref(false)
const minutes = ref(15)
const passwordVisible = ref(false)
const resendIn = ref(0)
const resent = ref(false)
let resendTimer = null

const clearErrors = () => { Object.keys(errors).forEach((key) => delete errors[key]); formError.value = '' }
const clear = (key) => { delete errors[key]; formError.value = '' }
const startResendCountdown = () => {
  clearInterval(resendTimer)
  resendIn.value = RESEND_SECONDS
  resendTimer = setInterval(() => { if (--resendIn.value <= 0) clearInterval(resendTimer) }, 1000)
}
onBeforeUnmount(() => clearInterval(resendTimer))

const requestError = (error, fallback) => !error.response
  ? 'We couldn’t reach the server. Check your connection and try again.'
  : error.response.status === 429 ? 'Too many attempts. Wait a minute, then try again.'
  : error.response.data?.message || fallback

const sendCode = async ({ again = false } = {}) => {
  if (busy.value) return
  clearErrors()
  form.email = form.email.trim()
  if (!EMAIL_RE.test(form.email)) { errors.email = 'Enter the email address you signed up with.'; focus('fp-email'); return }
  busy.value = true
  try {
    const { data } = await api.post('/auth/forgot-password', { email: form.email })
    minutes.value = data.minutes || minutes.value
    step.value = 'code'
    resent.value = again
    startResendCountdown()
    focus('fp-code')
  } catch (error) {
    formError.value = requestError(error, 'The code couldn’t be sent. Please try again.')
  } finally {
    busy.value = false
  }
}

const twoFactor = ref(null)
const signIn = (data) => {
  auth.saveSession(data)
  const requested = keepRedirect.value?.redirect || ''
  router.push(auth.canAccessAdmin ? (requested.startsWith('/admin') ? requested : '/admin') : (requested && !requested.startsWith('/admin') ? requested : '/me'))
}

const resetPassword = async () => {
  if (busy.value) return
  clearErrors()
  form.code = form.code.replace(/\D/g, '')
  if (form.code.length !== 6) errors.code = 'Enter the 6-digit code from the email.'
  if (form.password.length < 8) errors.password = 'Use at least 8 characters.'
  else if (form.password !== form.passwordConfirmation) errors.passwordConfirmation = 'The two passwords don’t match.'
  const first = ['code', 'password', 'passwordConfirmation'].find((key) => errors[key])
  if (first) { focus({ code: 'fp-code', password: 'fp-password', passwordConfirmation: 'fp-password-confirm' }[first]); return }
  busy.value = true
  try {
    const { data } = await api.post('/auth/reset-password', { email: form.email, code: form.code, password: form.password, password_confirmation: form.passwordConfirmation })
    // Accounts with two-step sign-in still enter their authenticator code.
    if (data.two_factor) { twoFactor.value = data; return }
    signIn(data)
  } catch (error) {
    const fieldErrors = error.response?.status === 422 ? error.response.data?.errors || {} : {}
    if (fieldErrors.code) { errors.code = [fieldErrors.code].flat()[0]; form.code = ''; focus('fp-code') }
    else if (fieldErrors.password) { errors.password = [fieldErrors.password].flat()[0]; focus('fp-password') }
    else formError.value = requestError(error, 'Your password couldn’t be changed. Please try again.')
  } finally {
    busy.value = false
  }
}

const useAnotherEmail = () => {
  clearErrors()
  Object.assign(form, { code: '', password: '', passwordConfirmation: '' })
  step.value = 'email'
  focus('fp-email')
}
</script>

<template>
  <UserLayout>
    <section class="au-page">
      <div class="au-wrap">
        <article class="au-card" aria-labelledby="fp-title">
          <img class="au-logo" :src="logo" alt="Live &amp; Learn Cambodia" />

          <template v-if="twoFactor">
            <p class="au-alert au-alert--info fp-changed" role="status"><AppIcon name="check-circle" :size="18" /><span>Your password has been changed.</span></p>
            <TwoFactorStep :step="twoFactor" @done="signIn" @restart="router.push({ path: '/login', query: keepRedirect })" />
          </template>

          <template v-else-if="step === 'email'">
            <header class="au-head">
              <h1 id="fp-title">Forgot your password?</h1>
              <p>Enter the email you signed up with. We’ll send you a 6-digit code to choose a new password.</p>
            </header>
            <div v-if="formError" class="au-alert" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ formError }}</span></div>
            <form class="au-form" novalidate :aria-busy="busy" @submit.prevent="sendCode()">
              <div class="au-field">
                <label for="fp-email">Email</label>
                <div class="au-input" :class="{ 'is-invalid': errors.email }">
                  <AppIcon name="mail" :size="18" />
                  <input id="fp-email" v-model="form.email" type="email" autocomplete="email" placeholder="you@example.com" :aria-invalid="errors.email ? 'true' : undefined" :aria-describedby="errors.email ? 'fp-email-error' : undefined" @input="clear('email')" />
                </div>
                <p v-if="errors.email" id="fp-email-error" class="au-error"><AppIcon name="alert-circle" :size="14" />{{ errors.email }}</p>
              </div>
              <button type="submit" class="au-submit" :disabled="busy"><span v-if="busy" class="au-spinner" aria-hidden="true"></span>{{ busy ? 'Sending…' : 'Send code' }}</button>
            </form>
            <p class="au-note fp-note"><AppIcon name="info" :size="16" />Signed up with a phone number only? Staff: ask a Master Admin for a new password. Attendees: ask the event organiser for help.</p>
          </template>

          <template v-else>
            <header class="au-head">
              <h1 id="fp-title">Check your email</h1>
              <p>If an account uses <strong>{{ form.email }}</strong>, we sent it a 6-digit code. It works for {{ minutes }} minutes. Look in your spam folder too.</p>
            </header>
            <div v-if="formError" class="au-alert" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ formError }}</span></div>
            <div v-else-if="resent" class="au-alert au-alert--info" role="status"><AppIcon name="check-circle" :size="18" /><span>A new code is on its way. Use the newest email.</span></div>
            <form class="au-form" novalidate :aria-busy="busy" @submit.prevent="resetPassword">
              <div class="au-field">
                <label for="fp-code">6-digit code</label>
                <div class="au-input" :class="{ 'is-invalid': errors.code }">
                  <AppIcon name="mail" :size="18" />
                  <input id="fp-code" v-model="form.code" class="fp-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" :aria-invalid="errors.code ? 'true' : undefined" :aria-describedby="errors.code ? 'fp-code-error' : undefined" @input="clear('code')" />
                </div>
                <p v-if="errors.code" id="fp-code-error" class="au-error"><AppIcon name="alert-circle" :size="14" />{{ errors.code }}</p>
              </div>
              <div class="au-field">
                <label for="fp-password">New password</label>
                <div class="au-input" :class="{ 'is-invalid': errors.password }">
                  <AppIcon name="lock" :size="18" />
                  <input id="fp-password" v-model="form.password" :type="passwordVisible ? 'text' : 'password'" autocomplete="new-password" placeholder="At least 8 characters" :aria-invalid="errors.password ? 'true' : undefined" :aria-describedby="errors.password ? 'fp-password-error' : undefined" @input="clear('password')" />
                  <button type="button" class="au-reveal" :aria-pressed="passwordVisible" :aria-label="passwordVisible ? 'Hide password' : 'Show password'" @click="passwordVisible = !passwordVisible"><AppIcon :name="passwordVisible ? 'eye' : 'eye-off'" :size="18" /></button>
                </div>
                <p v-if="errors.password" id="fp-password-error" class="au-error"><AppIcon name="alert-circle" :size="14" />{{ errors.password }}</p>
              </div>
              <div class="au-field">
                <label for="fp-password-confirm">Type it again</label>
                <div class="au-input" :class="{ 'is-invalid': errors.passwordConfirmation }">
                  <AppIcon name="lock" :size="18" />
                  <input id="fp-password-confirm" v-model="form.passwordConfirmation" :type="passwordVisible ? 'text' : 'password'" autocomplete="new-password" placeholder="Same password" :aria-invalid="errors.passwordConfirmation ? 'true' : undefined" :aria-describedby="errors.passwordConfirmation ? 'fp-password-confirm-error' : undefined" @input="clear('passwordConfirmation')" />
                </div>
                <p v-if="errors.passwordConfirmation" id="fp-password-confirm-error" class="au-error"><AppIcon name="alert-circle" :size="14" />{{ errors.passwordConfirmation }}</p>
              </div>
              <button type="submit" class="au-submit" :disabled="busy"><span v-if="busy" class="au-spinner" aria-hidden="true"></span>{{ busy ? 'Saving…' : 'Change password and sign in' }}</button>
            </form>
            <div class="au-row fp-again">
              <button type="button" class="au-link" :disabled="busy || resendIn > 0" @click="sendCode({ again: true })">{{ resendIn > 0 ? `Send a new code in ${resendIn}s` : 'Send a new code' }}</button>
              <button type="button" class="au-link" @click="useAnotherEmail">Use a different email</button>
            </div>
          </template>

          <p class="au-foot">Remembered it? <RouterLink :to="{ path: '/login', query: keepRedirect }">Back to sign in</RouterLink></p>
        </article>
      </div>
    </section>
  </UserLayout>
</template>

<style scoped>
.fp-note { margin: 16px 0 0; }
.fp-changed { margin-bottom: 18px; }
.fp-code { font-size: 1.2rem; font-weight: 700; letter-spacing: .3em; }
.fp-again { margin-top: 10px; }
.fp-again .au-link:disabled { color: #6f8295; cursor: default; text-decoration: none; }
</style>
