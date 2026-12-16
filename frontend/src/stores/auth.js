import { defineStore } from 'pinia'
import api from '../services/api'
import { clearActivity, markActive } from '../utils/idleLogout'

const normalizeUserPhoto = (user) => {
  if (!user?.profile_photo) return user
  try {
    const photoPath = new URL(user.profile_photo, window.location.origin).pathname
    const apiOrigin = api.defaults.baseURL.replace(/\/api\/?$/, '')
    return { ...user, profile_photo: apiOrigin + photoPath }
  } catch {
    return user
  }
}

let profileStateVersion = 0

const storedUser = () => { try { return JSON.parse(localStorage.getItem('event_user') || 'null') } catch { return null } }

export const useAuthStore = defineStore('auth', {
  state: () => ({
    user: storedUser(),
    token: localStorage.getItem('event_token'),
    profilePhotoPreview: null,
    loading: false,
    error: null,
  }),
  getters: {
    isAuthenticated: (state) => Boolean(state.token),
    isAdmin: (state) => state.user?.role === 'admin',
    isEventAdmin: (state) => state.user?.role === 'event_admin',
    canManageEvents: (state) => ['admin', 'event_admin'].includes(state.user?.role),
    canAccessAdmin: (state) => ['admin', 'event_admin', 'manager', 'officer_3', 'officer_2', 'officer_1', 'officer_0'].includes(state.user?.role),
    roleLabel: (state) => ({ admin: 'Master Admin', event_admin: 'Event Admin', manager: 'Manager', officer_3: 'Officer Level 3', officer_2: 'Officer Level 2', officer_1: 'Officer Level 1', officer_0: 'Officer Level 0' }[state.user?.role] || 'Attendee'),
  },
  actions: {
    setProfilePhotoPreview(blob) {
      if (this.profilePhotoPreview?.startsWith('blob:')) URL.revokeObjectURL(this.profilePhotoPreview)
      this.profilePhotoPreview = URL.createObjectURL(blob)
      return this.profilePhotoPreview
    },
    clearProfilePhotoPreview() {
      if (this.profilePhotoPreview?.startsWith('blob:')) URL.revokeObjectURL(this.profilePhotoPreview)
      this.profilePhotoPreview = null
    },
    saveSession(data) {
      this.user = normalizeUserPhoto(data.data)
      this.token = data.token
      localStorage.setItem('event_token', data.token)
      localStorage.setItem('event_user', JSON.stringify(this.user))
      markActive()
    },
    async login(credentials) {
      this.loading = true
      this.error = null
      try {
        const { data } = await api.post('/auth/login', credentials)
        // Two-step sign-in: no session yet, the caller asks for the authenticator code (TwoFactorStep).
        if (data.two_factor) return data
        this.saveSession(data)
        return null
      } catch (error) { this.error = error.response?.data?.message || 'Unable to sign in.'; throw error } finally { this.loading = false }
    },
    async registerAccount(details) {
      this.loading = true
      this.error = null
      try { this.saveSession((await api.post('/auth/register', details)).data) } catch (error) { this.error = error.response?.data?.message || 'Unable to create account.'; throw error } finally { this.loading = false }
    },
    async fetchMe() {
      if (!this.token) return
      const requestVersion = profileStateVersion
      const { data } = await api.get('/me')
      if (requestVersion !== profileStateVersion) return
      this.user = normalizeUserPhoto(data.data)
      if (!this.user?.profile_photo) this.clearProfilePhotoPreview()
      localStorage.setItem('event_user', JSON.stringify(this.user))
    },
    async updateProfile(payload, requestOptions = {}) {
      // Invalidate any older /me request so it cannot restore stale profile data.
      profileStateVersion += 1
      this.loading = true
      this.error = null
      try {
        // Let Axios/browser add the multipart boundary automatically.
        const { data } = await api.post('/me/profile', payload, requestOptions)
        this.user = normalizeUserPhoto(data.data)
        if (!this.user?.profile_photo) this.clearProfilePhotoPreview()
        localStorage.setItem('event_user', JSON.stringify(this.user))
        return this.user
      } catch (error) {
        this.error = error.response?.data?.message || 'Unable to save profile changes.'
        throw error
      } finally {
        this.loading = false
      }
    },
    async updatePassword(payload) {
      this.loading = true
      this.error = null
      try {
        return (await api.patch('/me/password', payload)).data
      } catch (error) {
        this.error = error.response?.data?.message || 'Unable to change password.'
        throw error
      } finally {
        this.loading = false
      }
    },
    // After choosing their own password, someone given one by an admin can use the rest of the app.
    markPasswordChanged() {
      if (!this.user) return
      this.user = { ...this.user, must_change_password: false }
      localStorage.setItem('event_user', JSON.stringify(this.user))
    },
    clearSession() {
      this.clearProfilePhotoPreview()
      this.user = null
      this.token = null
      localStorage.removeItem('event_token')
      localStorage.removeItem('event_user')
      // Cached admin data belongs to this account; the next person on this browser must not see it.
      localStorage.removeItem('event_list')
      clearActivity()
    },
    async logout() {
      // Sign out here straight away, then revoke the token on the server (it is no longer in storage, so pass it).
      const token = this.token
      this.clearSession()
      if (!token) return
      try { await api.post('/auth/logout', null, { headers: { Authorization: `Bearer ${token}` } }) } catch { /* already signed out locally */ }
    },
  },
})
