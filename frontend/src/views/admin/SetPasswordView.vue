<script setup>
import { computed, nextTick, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import AppIcon from '../../components/AppIcon.vue'
import logo from '../../assets/LLEE_Cambodia_Inverse_L.png'
import { useAuthStore } from '../../stores/auth'

// Shown instead of everything else while the account still has a password a Master Admin gave it.
const auth = useAuthStore()
const router = useRouter()
const form = reactive({ current_password: '', new_password: '', new_password_confirmation: '' })
const errors = reactive({})
const visible = ref(false)
const saving = ref(false)
const formError = ref('')
const fields = { current_password: 'sp-current', new_password: 'sp-new', new_password_confirmation: 'sp-confirm' }

const checks = computed(() => [
  { label: 'At least 8 characters', met: form.new_password.length >= 8 },
  { label: 'Different from the password you were given', met: !!form.new_password && form.new_password !== form.current_password },
  { label: 'Both new passwords match', met: !!form.new_password && form.new_password === form.new_password_confirmation },
])

const submit = async () => {
  if (saving.value) return
  Object.keys(errors).forEach((key) => delete errors[key])
  formError.value = ''
  if (!form.current_password) errors.current_password = 'Enter the password you were given.'
  if (form.new_password.length < 8) errors.new_password = 'Use at least 8 characters.'
  else if (form.new_password === form.current_password) errors.new_password = 'Choose a password different from the one you were given.'
  if (form.new_password_confirmation !== form.new_password) errors.new_password_confirmation = 'The two new passwords don’t match.'
  if (Object.keys(errors).length) {
    await nextTick()
    document.getElementById(fields[Object.keys(fields).find((key) => errors[key])])?.focus()
    return
  }
  saving.value = true
  try {
    await auth.updatePassword({ ...form })
    auth.markPasswordChanged()
    router.replace('/admin')
  } catch (error) {
    const serverErrors = error.response?.data?.errors || {}
    if (serverErrors.new_password) errors.new_password = serverErrors.new_password[0]
    else if (error.response?.status === 422) errors.current_password = error.response.data?.message || 'That isn’t the password you were given.'
    else formError.value = error.response ? 'Your password couldn’t be changed. Please try again.' : 'We couldn’t reach the server. Check your connection and try again.'
  } finally {
    saving.value = false
  }
}

const signOut = async () => {
  await router.push({ path: '/login', query: { logout: '1' } })
  await auth.logout()
}
</script>

<template>
  <main class="sp-page">
    <section class="sp-card" aria-labelledby="sp-title">
      <img :src="logo" alt="" class="sp-logo" />
      <span class="sp-icon" aria-hidden="true"><AppIcon name="lock" :size="22" /></span>
      <h1 id="sp-title">Choose your own password</h1>
      <p class="sp-lead">Hi {{ auth.user?.name || 'there' }}. You signed in with a password from your administrator. Choose a new one that only you know to continue.</p>

      <form class="sp-form" novalidate @submit.prevent="submit">
        <p v-if="formError" class="sp-alert" role="alert"><AppIcon name="alert-circle" :size="16" />{{ formError }}</p>

        <div class="sp-field" :class="{ 'has-error': errors.current_password }">
          <label for="sp-current">Password you were given</label>
          <input id="sp-current" v-model="form.current_password" :type="visible ? 'text' : 'password'" autocomplete="current-password" :aria-invalid="!!errors.current_password" :aria-describedby="errors.current_password ? 'sp-current-err' : undefined" />
          <p v-if="errors.current_password" id="sp-current-err" class="sp-err">{{ errors.current_password }}</p>
        </div>

        <div class="sp-field" :class="{ 'has-error': errors.new_password }">
          <label for="sp-new">New password</label>
          <input id="sp-new" v-model="form.new_password" :type="visible ? 'text' : 'password'" autocomplete="new-password" :aria-invalid="!!errors.new_password" :aria-describedby="errors.new_password ? 'sp-new-err sp-checks' : 'sp-checks'" />
          <p v-if="errors.new_password" id="sp-new-err" class="sp-err">{{ errors.new_password }}</p>
        </div>

        <div class="sp-field" :class="{ 'has-error': errors.new_password_confirmation }">
          <label for="sp-confirm">Re-enter new password</label>
          <input id="sp-confirm" v-model="form.new_password_confirmation" :type="visible ? 'text' : 'password'" autocomplete="new-password" :aria-invalid="!!errors.new_password_confirmation" :aria-describedby="errors.new_password_confirmation ? 'sp-confirm-err' : undefined" />
          <p v-if="errors.new_password_confirmation" id="sp-confirm-err" class="sp-err">{{ errors.new_password_confirmation }}</p>
        </div>

        <ul id="sp-checks" class="sp-checks">
          <li v-for="check in checks" :key="check.label" :class="{ 'is-met': check.met }"><AppIcon :name="check.met ? 'check-circle' : 'circle-dot'" :size="14" />{{ check.label }}<span class="sr-only">{{ check.met ? ' — done' : '' }}</span></li>
        </ul>

        <label class="sp-show"><input v-model="visible" type="checkbox" />Show passwords</label>

        <button type="submit" class="sp-btn" :disabled="saving" :aria-busy="saving">{{ saving ? 'Saving…' : 'Save and continue' }}</button>
      </form>

      <button type="button" class="sp-link" @click="signOut"><AppIcon name="log-out" :size="15" />Sign out instead</button>
    </section>
  </main>
</template>

<style scoped>
.sp-page { display: grid; min-height: 100dvh; box-sizing: border-box; place-items: center; padding: 32px 16px; background: #f3f6f8; color: #33475b; }
.sp-card { display: grid; width: min(440px, 100%); box-sizing: border-box; justify-items: start; gap: 6px; padding: 28px; border: 1px solid #e3e9f0; border-radius: 16px; background: #fff; box-shadow: 0 10px 30px rgba(15, 28, 46, .06); }
.sp-logo { width: 150px; height: auto; margin-bottom: 14px; padding: 8px 10px; border-radius: 10px; background: #0f2f39; }
.sp-icon { display: grid; width: 44px; height: 44px; place-items: center; border-radius: 12px; background: #e8f5f0; color: #0b7f62; }
.sp-card h1 { margin: 8px 0 0; color: #0f1c2e; font-size: 1.35rem; font-weight: 700; letter-spacing: -.01em; }
.sp-lead { margin: 0 0 10px; font-size: .9rem; line-height: 1.55; }
.sp-form { display: grid; width: 100%; gap: 16px; }
.sp-field { display: grid; gap: 6px; }
.sp-field label { display: block; margin: 0; color: #0f1c2e; font-size: .84rem; font-weight: 600; }
.sp-field input { width: 100%; height: 44px; box-sizing: border-box; padding: 0 14px; border: 1px solid #cfd9e3; border-radius: 9px; background: #fff; color: #0f1c2e; font: inherit; font-size: .92rem; }
.sp-field input:focus { border-color: #0b7f62; outline: none; box-shadow: 0 0 0 3px rgba(11, 127, 98, .16); }
.sp-field.has-error input { border-color: #b42318; }
.sp-err { margin: 0; color: #b42318; font-size: .8rem; font-weight: 550; }
.sp-alert { display: flex; gap: 8px; margin: 0; padding: 10px 12px; border: 1px solid #f5c2bd; border-radius: 9px; background: #fef4f3; color: #b42318; font-size: .84rem; font-weight: 550; }
.sp-checks { display: grid; gap: 4px; margin: -4px 0 0; padding: 0; list-style: none; color: #5f7286; font-size: .8rem; }
.sp-checks li { display: flex; align-items: center; gap: 6px; }
.sp-checks li.is-met { color: #0b7f62; }
.sp-show { display: flex; align-items: center; gap: 8px; color: #33475b; font-size: .84rem; cursor: pointer; }
.sp-show input { width: 16px; height: 16px; margin: 0; accent-color: #0b7f62; }
.sp-btn { min-height: 46px; margin: 0; padding: 0 20px; border: 0; border-radius: 9px; background: #0b7f62; color: #fff; font: inherit; font-size: .92rem; font-weight: 650; cursor: pointer; }
.sp-btn:hover:not(:disabled) { background: #086a51; }
.sp-btn:disabled { cursor: progress; opacity: .7; }
.sp-btn:focus-visible, .sp-link:focus-visible { outline: 3px solid rgba(11, 127, 98, .35); outline-offset: 2px; }
.sp-link { display: inline-flex; align-items: center; gap: 6px; margin: 10px auto 0; padding: 6px 8px; border: 0; border-radius: 7px; background: none; color: #5f7286; font: inherit; font-size: .84rem; cursor: pointer; }
.sp-link:hover { color: #0f1c2e; }
.sr-only { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
</style>
