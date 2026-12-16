<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import QRCodeVue from 'qrcode.vue'
import api from '../services/api'
import AppIcon from './AppIcon.vue'

// The second sign-in step for accounts with two-step sign-in (AuthController::twoFactor): a code from
// an authenticator app, or a one-time backup code. The first time, it shows the key to add to the app.
const props = defineProps({
  // The login answer: { two_factor: 'verify' | 'setup', challenge, setup?: { secret, uri } }.
  step: { type: Object, required: true },
})
const emit = defineEmits(['done', 'restart'])

const settingUp = computed(() => props.step.two_factor === 'setup')
const useBackup = ref(false)
const code = ref('')
const backupCode = ref('')
const error = ref('')
const expired = ref(false)
const busy = ref(false)
const recoveryCodes = ref(null)
const signedIn = ref(null)
const copied = ref(false)
// The key in groups of four, easier to type into an app by hand.
const spacedSecret = computed(() => (props.step.setup?.secret || '').match(/.{1,4}/g)?.join(' ') || '')

const focus = (id) => nextTick(() => document.getElementById(id)?.focus())
onMounted(() => focus('tf-code'))

const submit = async () => {
  if (busy.value) return
  error.value = ''
  const payload = { challenge: props.step.challenge }
  if (useBackup.value) {
    if (!backupCode.value.trim()) { error.value = 'Enter one of your backup codes.'; focus('tf-backup'); return }
    payload.recovery_code = backupCode.value.trim()
  } else {
    code.value = code.value.replace(/\D/g, '')
    if (code.value.length !== 6) { error.value = 'Enter the 6-digit code your app shows.'; focus('tf-code'); return }
    payload.code = code.value
  }
  busy.value = true
  try {
    const { data } = await api.post('/auth/two-factor', payload)
    // The first time, the backup codes are shown once before going on.
    if (data.recovery_codes) { recoveryCodes.value = data.recovery_codes; signedIn.value = data; return }
    emit('done', data)
  } catch (requestError) {
    const errors = requestError.response?.status === 422 ? requestError.response.data?.errors || {} : {}
    if (errors.challenge) { expired.value = true; error.value = [errors.challenge].flat()[0]; return }
    error.value = [errors.code || errors.recovery_code].flat()[0]
      || (!requestError.response ? 'We couldn’t reach the server. Check your connection and try again.'
        : requestError.response.status === 429 ? 'Too many attempts. Wait a minute, then try again.'
          : 'The code couldn’t be checked. Please try again.')
    code.value = ''
    focus(useBackup.value ? 'tf-backup' : 'tf-code')
  } finally {
    busy.value = false
  }
}

const switchMethod = () => {
  useBackup.value = !useBackup.value
  error.value = ''
  focus(useBackup.value ? 'tf-backup' : 'tf-code')
}

const copyCodes = async () => {
  try {
    await navigator.clipboard.writeText(recoveryCodes.value.join('\n'))
    copied.value = true
  } catch {
    copied.value = false
  }
}
</script>

<template>
  <!-- Backup codes, shown once after setting up -->
  <div v-if="recoveryCodes" class="tf">
    <header class="au-head">
      <h1 id="au-title">Save your backup codes</h1>
      <p>If you lose your phone, each of these codes signs you in once. Keep them somewhere safe — they won’t be shown again.</p>
    </header>
    <ol class="tf-codes" aria-label="Backup codes">
      <li v-for="item in recoveryCodes" :key="item"><code>{{ item }}</code></li>
    </ol>
    <button type="button" class="au-link tf-copy" @click="copyCodes"><AppIcon :name="copied ? 'check' : 'copy'" :size="16" />{{ copied ? 'Copied' : 'Copy all codes' }}</button>
    <button type="button" class="au-submit" @click="emit('done', signedIn)">I’ve saved them — continue</button>
  </div>

  <div v-else class="tf">
    <header class="au-head">
      <h1 id="au-title">{{ settingUp ? 'Set up two-step sign-in' : 'Two-step sign-in' }}</h1>
      <p v-if="settingUp">Your account needs a code from an authenticator app as well as your password. You only set this up once.</p>
      <p v-else-if="useBackup">Enter one of the backup codes you saved when you set up two-step sign-in.</p>
      <p v-else>Open your authenticator app and enter the 6-digit code it shows for this account.</p>
    </header>

    <ol v-if="settingUp" class="tf-steps">
      <li>Install an authenticator app on your phone, such as <strong>Google Authenticator</strong> or <strong>Microsoft Authenticator</strong>.</li>
      <li>
        In the app, add an account and scan this code:
        <div class="tf-qr"><QRCodeVue :value="step.setup.uri" :size="176" level="M" render-as="svg" /></div>
        <details class="tf-manual">
          <summary>Can’t scan it? Type this key instead</summary>
          <code class="tf-secret">{{ spacedSecret }}</code>
        </details>
      </li>
      <li>Enter the 6-digit code the app shows.</li>
    </ol>

    <div v-if="error" class="au-alert" role="alert"><AppIcon name="alert-circle" :size="18" /><span>{{ error }}</span></div>
    <template v-if="expired">
      <button type="button" class="au-submit" @click="emit('restart')">Sign in again</button>
    </template>
    <form v-else class="au-form" novalidate :aria-busy="busy" @submit.prevent="submit">
      <div v-if="!useBackup" class="au-field">
        <label for="tf-code">6-digit code</label>
        <div class="au-input">
          <AppIcon name="lock" :size="18" />
          <input id="tf-code" v-model="code" class="tf-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" @input="error = ''" />
        </div>
      </div>
      <div v-else class="au-field">
        <label for="tf-backup">Backup code</label>
        <div class="au-input">
          <AppIcon name="lock" :size="18" />
          <input id="tf-backup" v-model="backupCode" class="tf-input" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="abcd-1234" @input="error = ''" />
        </div>
      </div>
      <button type="submit" class="au-submit" :disabled="busy"><span v-if="busy" class="au-spinner" aria-hidden="true"></span>{{ busy ? 'Checking…' : settingUp ? 'Turn on and sign in' : 'Sign in' }}</button>
    </form>
    <div class="au-row tf-links">
      <button v-if="!settingUp && !expired" type="button" class="au-link" @click="switchMethod">{{ useBackup ? 'Use the app code instead' : 'Lost your phone? Use a backup code' }}</button>
      <button type="button" class="au-link" @click="emit('restart')">Back to sign in</button>
    </div>
    <p v-if="!settingUp && useBackup" class="au-note tf-note"><AppIcon name="info" :size="16" />No backup codes left? Another Master Admin can reset your two-step sign-in on Admin Accounts.</p>
  </div>
</template>

<style scoped>
.tf-steps { display: grid; gap: 12px; margin: 0 0 18px; padding-left: 22px; list-style: decimal; color: #33475c; font-size: .92rem; line-height: 1.5; }
.tf-qr { display: grid; place-items: center; margin: 10px 0 6px; padding: 12px; border: 1px solid #e3eaf0; border-radius: 12px; background: #fff; }
.tf-manual summary { color: #087a5e; font-size: .86rem; font-weight: 700; cursor: pointer; }
.tf-secret { display: block; margin-top: 8px; padding: 10px 12px; border-radius: 10px; background: #f0f4f7; color: #0f1c2e; font-size: .95rem; letter-spacing: .06em; word-break: normal; overflow-wrap: anywhere; }
.tf-input { font-size: 1.15rem; font-weight: 700; letter-spacing: .2em; }
.tf-links { margin-top: 10px; flex-wrap: wrap; }
.tf-note { margin: 12px 0 0; }
.tf-codes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin: 0 0 12px; padding: 14px; border: 1px dashed #b9c8d6; border-radius: 12px; background: #f8fafc; list-style: none; }
.tf-codes code { color: #0f1c2e; font-size: 1rem; font-weight: 700; letter-spacing: .04em; }
.tf-copy { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; }
</style>
