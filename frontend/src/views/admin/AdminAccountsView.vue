<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import AdminLayout from '../../layouts/AdminLayout.vue'
import AppIcon from '../../components/AppIcon.vue'
import AdminAccountWizard from '../../components/admin/AdminAccountWizard.vue'
import AssignDialog from '../../components/admin/AssignDialog.vue'
import OrganisationPanel from '../../components/admin/OrganisationPanel.vue'
import { teamLine } from '../../utils/authorities'
import { downloadPersonnelDocument, getStaffPersonnelProfile } from '../../services/staffRequestService'
import { saveBlob } from '../../utils/staffRequestForm'
import { MASTER_ADMIN_WARNING, ROLE_GROUPS, STAFF_ROLES, generatePassword, roleLabel, roleOf } from '../../utils/staffRoles'
import api from '../../services/api'
import { useAuthStore } from '../../stores/auth'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const PHONE_RE = /^[+]?[0-9][0-9\s().-]{7,24}$/

const accounts = ref([])
const loading = ref(true)
const loadError = ref('')
const meId = computed(() => auth.user?.id)

/* ---------- Notifications ---------- */
const toast = ref(null)
let toastTimer
const notify = (type, text) => {
  toast.value = { type, text }
  clearTimeout(toastTimer)
  if (type === 'success') toastTimer = setTimeout(() => (toast.value = null), 6000)
}
onBeforeUnmount(() => clearTimeout(toastTimer))

/* ---------- Load ---------- */
// Silent loads re-sync after a change; the list is already updated locally, so their failures stay quiet.
let loadTicket = 0
const load = async ({ silent = false } = {}) => {
  const ticket = ++loadTicket
  if (!silent) { loading.value = true; loadError.value = '' }
  try {
    const rows = (await api.get('/admin/admin-accounts')).data.data || []
    if (ticket === loadTicket) {
      accounts.value = rows
      // Accounts deleted elsewhere can't stay selected.
      for (const id of [...selected]) if (!rows.some((a) => a.id === id)) selected.delete(id)
    }
  } catch (e) {
    if (!silent && ticket === loadTicket) loadError.value = e.response?.data?.message || 'We couldn’t load the team list. Check your connection and try again.'
  } finally {
    if (ticket === loadTicket) loading.value = false
  }
}

/* ---------- Add an account (wizard at ?add=1, so the browser Back button closes it) ---------- */
const wizardRef = ref(null)
const adding = computed(() => route.query.add === '1')
let allowLeave = false
const listQuery = () => { const { add: _add, ...rest } = route.query; return rest }
const openWizard = () => router.push({ query: { ...route.query, add: '1' } })
const closeWizard = () => {
  allowLeave = true
  // Back to the list entry that opened the wizard, so Back afterwards doesn't reopen it.
  if (typeof window.history.state?.back === 'string' && !window.history.state.back.includes('add=1') && window.history.state.back.startsWith(route.path)) router.back()
  else router.replace({ query: listQuery() })
}
const requestClose = (trigger) => (wizardRef.value?.dirty ? openDialog({ type: 'discard' }, trigger) : closeWizard())
const leavingDirtyWizard = () => !allowLeave && adding.value && wizardRef.value?.dirty
onBeforeRouteUpdate((to) => {
  if (to.query.add !== '1' && leavingDirtyWizard() && !window.confirm('Discard this new account? What you entered will be lost.')) return false
  allowLeave = false
})
onBeforeRouteLeave(() => {
  if (leavingDirtyWizard() && !window.confirm('Discard this new account? What you entered will be lost.')) return false
})

const newIds = reactive(new Set())
const onCreated = ({ account, password, autoPassword }) => {
  if (account?.id) {
    accounts.value = [account, ...accounts.value.filter((a) => a.id !== account.id)]
    newIds.add(account.id)
  }
  closeWizard()
  openDialog({ type: 'created', account, password, autoPassword })
  load({ silent: true })
}

/* ---------- Team list ---------- */
const query = ref('')
const roleFilter = ref('all')
const teamFilter = ref('all')

/* ---------- Teams, positions and who signs what (tabs, and Assign on each account) ---------- */
const TABS = [{ value: 'accounts', label: 'Accounts', icon: 'users' }, { value: 'teams', label: 'Teams & approvals', icon: 'users-group' }, { value: 'positions', label: 'Positions', icon: 'user-check' }]
const tab = computed(() => (TABS.some((item) => item.value === route.query.tab) ? route.query.tab : 'accounts'))
const setTab = (value) => router.replace({ query: { ...route.query, tab: value === 'accounts' ? undefined : value } })
const organisation = ref(null)
const orgLoading = ref(false)
const orgError = ref('')
const loadOrganisation = async () => {
  orgLoading.value = true
  orgError.value = ''
  try {
    organisation.value = (await api.get('/admin/organisation')).data.data
  } catch (e) {
    orgError.value = e.response?.data?.message || 'We couldn’t load the teams. Check your connection and try again.'
  } finally {
    orgLoading.value = false
  }
}
const teamOptions = computed(() => (organisation.value?.teams || []).filter((team) => !team.archived || accounts.value.some((a) => a.teams?.some((own) => own.id === team.id))))
const assigning = ref(null)
const openAssign = (accountOrId) => {
  const account = typeof accountOrId === 'object' ? accountOrId : accounts.value.find((a) => a.id === accountOrId)
  if (account && organisation.value) assigning.value = account
}
const onAssigned = (assignment) => {
  const name = assigning.value.name
  replaceAccount({ id: assigning.value.id, ...assignment })
  assigning.value = null
  notify('success', `${name}’s position and teams were saved.`)
  loadOrganisation()
}
const roleCount = (value) => accounts.value.filter((a) => a.role === value).length
const roleOptions = computed(() => STAFF_ROLES.filter((role) => roleCount(role.value)))
const masterCount = computed(() => roleCount('admin'))
const pendingCount = computed(() => accounts.value.filter((a) => a.must_change_password).length)
// Accounts added just now first, then by role from Master Admin down, then by name.
const roleRank = (value) => { const index = STAFF_ROLES.findIndex((role) => role.value === value); return index < 0 ? STAFF_ROLES.length : index }
const nameOrder = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true })
const visibleAccounts = computed(() => {
  const term = query.value.trim().toLowerCase()
  return accounts.value
    .filter((a) => (roleFilter.value === 'all' || a.role === roleFilter.value) && (!term || `${a.name} ${a.email} ${a.phone || ''}`.toLowerCase().includes(term)))
    .filter((a) => teamFilter.value === 'all' || (teamFilter.value === 'none' ? !a.teams?.length : a.teams?.some((team) => team.id === Number(teamFilter.value))))
    .sort((a, b) => Number(newIds.has(b.id)) - Number(newIds.has(a.id)) || roleRank(a.role) - roleRank(b.role) || nameOrder.compare(a.name, b.name))
})
const clearFilters = () => { query.value = ''; roleFilter.value = 'all'; teamFilter.value = 'all' }
const initials = (name = '') => name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]?.toUpperCase() || '').join('') || '?'
const dateFmt = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric' })
const addedOn = (value) => { const d = value ? new Date(value) : null; return d && !Number.isNaN(d.getTime()) ? dateFmt.format(d) : '' }

/* ---------- Selection (for Delete in the toolbar) ---------- */
const selected = reactive(new Set())
const selectable = computed(() => visibleAccounts.value.filter((a) => a.id !== meId.value))
const selectedAccounts = computed(() => accounts.value.filter((a) => selected.has(a.id)))
const allSelected = computed(() => selectable.value.length > 0 && selectable.value.every((a) => selected.has(a.id)))
const someSelected = computed(() => !allSelected.value && selectable.value.some((a) => selected.has(a.id)))
const toggleAll = () => { const select = !allSelected.value; selectable.value.forEach((a) => (select ? selected.add(a.id) : selected.delete(a.id))) }
const toggle = (id) => (selected.has(id) ? selected.delete(id) : selected.add(id))

/* ---------- Export ---------- */
const exportList = () => {
  const cell = (value) => `"${String(value ?? '').replaceAll('"', '""')}"`
  const rows = [['Name', 'Email', 'Phone', 'Role', 'Position', 'Teams and authority', 'Status', 'Added'], ...visibleAccounts.value.map((a) => [a.name, a.email, a.phone || '', roleLabel(a.role), a.position?.name || '', (a.teams || []).map(teamLine).join('; '), a.must_change_password ? 'Must set a password' : 'Active', addedOn(a.created_at)])]
  // The byte-order mark lets Excel read Khmer names correctly.
  saveBlob(new Blob(['﻿' + rows.map((row) => row.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8' }), `admin-accounts-${new Date().toISOString().slice(0, 10)}.csv`)
  notify('success', `Exported ${visibleAccounts.value.length} ${visibleAccounts.value.length === 1 ? 'account' : 'accounts'}.`)
}

/* ---------- Dialogs (created, discard, role, edit, HR profile, delete, delete selected) ---------- */
const dialogEl = ref(null)
const dialog = ref(null)
const dialogBusy = ref(false)
const dialogError = ref('')
const nextRole = ref('')
const editForm = reactive({ name: '', phone: '', password: '', mustChange: true, resetTwoFactor: false })
const editShowPassword = ref(false)
const staffProfile = ref(null)
const staffProfileLoading = ref(false)
const copied = ref('')
let copiedTimer
let returnFocus = null

const openDialog = async (state, trigger) => {
  returnFocus = trigger || document.activeElement
  dialog.value = state
  dialogError.value = ''
  copied.value = ''
  nextRole.value = state.account?.role || ''
  Object.assign(editForm, { name: state.account?.name || '', phone: state.account?.phone || '', password: '', mustChange: true, resetTwoFactor: false })
  editShowPassword.value = false
  staffProfile.value = null
  await nextTick()
  if (!dialogEl.value?.open) dialogEl.value?.showModal()
  if (state.type === 'profile') loadStaffProfile(state.account)
}
const loadStaffProfile = async (account) => {
  staffProfileLoading.value = true
  try {
    staffProfile.value = (await getStaffPersonnelProfile(account.id)).data.data
  } catch {
    dialogError.value = 'We couldn’t load this profile.'
  } finally {
    staffProfileLoading.value = false
  }
}
const profileRows = computed(() => {
  const p = staffProfile.value?.profile
  if (!p) return []
  const list = (rows, line) => (rows || []).map(line).filter(Boolean).join('; ')
  return [
    ['Name in Khmer', p.khmerName], ['Gender', p.gender], ['Date of birth', p.dob], ['Place of birth', p.birthPlace], ['Citizenship', p.citizenship], ['ID or passport', p.idNumber],
    ['Phone', [p.phone, p.altPhone].filter(Boolean).join(', ')], ['Email', p.email], ['Address', p.address],
    ['Education', list(p.education, (row) => [row.degree, row.institution, row.year].filter(Boolean).join(', '))],
    ['Experience', list(p.experience, (row) => [row.position, row.organisation].filter(Boolean).join(', '))],
    ['Marital status', p.maritalStatus], ['Spouse or partner', p.spouse],
    ['Children', list(p.children, (row) => [row.name, row.dob].filter(Boolean).join(', '))],
    ['Emergency contacts', list(p.contacts, (row) => [row.name, row.relationship, row.phone].filter(Boolean).join(', '))],
    ['Beneficiaries', list(p.beneficiaries, (row) => (row.name ? `${row.name} (${row.share}%)` : ''))],
  ].filter(([, value]) => value)
})
const DOCUMENT_LABELS = { id: 'National ID or passport', cv: 'CV', certificate: 'Highest qualification', bank: 'Bank details' }
const saveDocument = async (slot, document) => {
  try { saveBlob((await downloadPersonnelDocument(staffProfile.value.user_id, slot)).data, document.name) } catch { dialogError.value = 'We couldn’t download this file.' }
}
const closeDialog = () => { if (!dialogBusy.value) dialogEl.value?.close() }
const onDialogClosed = () => {
  dialog.value = null
  clearTimeout(copiedTimer)
  const target = returnFocus
  returnFocus = null
  if (target?.isConnected) target.focus()
}
const onDialogCancel = (event) => { if (dialogBusy.value) event.preventDefault() }
onBeforeUnmount(() => clearTimeout(copiedTimer))

const signInUrl = `${window.location.origin}/login`
const copy = async (what, text) => {
  try {
    await navigator.clipboard.writeText(text)
    copied.value = what
  } catch {
    dialogError.value = 'Your browser blocked copying. Select the text and copy it yourself.'
    return
  }
  clearTimeout(copiedTimer)
  copiedTimer = setTimeout(() => (copied.value = ''), 2500)
}
const signInDetails = (state) => [`Sign in at: ${signInUrl}`, `Email: ${state.account.email}`, `Password: ${state.password}`, state.account.must_change_password ? 'You will be asked to choose your own password when you first sign in.' : ''].filter(Boolean).join('\n')
const addAnother = () => { dialogEl.value?.close(); openWizard() }

const roleChangeWarning = computed(() => {
  const from = dialog.value?.account?.role
  if (!from || nextRole.value === from) return ''
  if (nextRole.value === 'admin') return MASTER_ADMIN_WARNING
  if (from === 'admin') return 'They will lose access to other people’s events, admin accounts and settings.'
  return ''
})
const editErrors = computed(() => ({
  name: !editForm.name.trim() ? 'Enter a name.' : '',
  phone: editForm.phone.trim() && !PHONE_RE.test(editForm.phone.trim()) ? 'Enter a phone number, like 012 345 678.' : '',
  password: editForm.password && editForm.password.length < 8 ? 'Use at least 8 characters.' : '',
}))
const editInvalid = computed(() => Object.values(editErrors.value).some(Boolean))
const fillPassword = () => { editForm.password = generatePassword(); editShowPassword.value = true }
const confirmDisabled = computed(() => {
  const state = dialog.value
  if (!state) return true
  if (state.type === 'role') return nextRole.value === state.account.role
  if (state.type === 'edit') return editInvalid.value
  if (state.type === 'bulk-delete') return selectedAccounts.value.length === 0
  return false
})
const confirmLabel = computed(() => {
  const busy = dialogBusy.value
  return { edit: busy ? 'Saving…' : 'Save changes', role: busy ? 'Saving…' : 'Change role', delete: busy ? 'Deleting…' : 'Delete account', 'bulk-delete': busy ? 'Deleting…' : `Delete ${selectedAccounts.value.length === 1 ? 'account' : `${selectedAccounts.value.length} accounts`}`, discard: 'Discard' }[dialog.value?.type] || 'OK'
})
const replaceAccount = (account) => { accounts.value = accounts.value.map((a) => (a.id === account.id ? { ...a, ...account } : a)) }

const confirmDialog = async () => {
  if (dialogBusy.value || !dialog.value || confirmDisabled.value) return
  const { type, account } = dialog.value
  if (type === 'discard') { returnFocus = null; dialogEl.value?.close(); closeWizard(); return }
  dialogBusy.value = true
  dialogError.value = ''
  try {
    if (type === 'edit') {
      const body = { name: editForm.name.trim(), phone: editForm.phone.trim() || null, ...(editForm.password ? { password: editForm.password, must_change_password: editForm.mustChange } : {}), ...(editForm.resetTwoFactor ? { reset_two_factor: true } : {}) }
      const { data } = await api.put(`/admin/admin-accounts/${account.id}`, body)
      replaceAccount(data.data)
      notify('success', editForm.password || editForm.resetTwoFactor ? `${data.data.name}’s account was updated and they were signed out everywhere.` : `${data.data.name}’s account was updated.`)
    } else if (type === 'role') {
      const { data } = await api.put(`/admin/admin-accounts/${account.id}`, { role: nextRole.value })
      replaceAccount(data.data)
      notify('success', `${account.name} is now ${roleLabel(data.data?.role || nextRole.value)}.`)
    } else if (type === 'bulk-delete') {
      const failed = []
      let deleted = 0
      for (const target of selectedAccounts.value) {
        try {
          await api.delete(`/admin/admin-accounts/${target.id}`)
          deleted++
        } catch (e) {
          if (e.response?.status !== 404) { failed.push(target.name); continue }
        }
        accounts.value = accounts.value.filter((a) => a.id !== target.id)
        selected.delete(target.id)
      }
      if (failed.length) notify('error', `${deleted} deleted. We couldn’t delete ${failed.join(', ')} — try again.`)
      else notify('success', `${deleted} ${deleted === 1 ? 'account was' : 'accounts were'} deleted.`)
    } else {
      await api.delete(`/admin/admin-accounts/${account.id}`)
      accounts.value = accounts.value.filter((a) => a.id !== account.id)
      selected.delete(account.id)
      notify('success', `${account.name}’s account was deleted.`)
    }
    dialogBusy.value = false
    dialogEl.value?.close()
    load({ silent: true })
  } catch (e) {
    dialogBusy.value = false
    if (e.response?.status === 404) {
      dialogEl.value?.close()
      notify('error', `${account.name}’s account no longer exists. The list has been refreshed.`)
      accounts.value = accounts.value.filter((a) => a.id !== account.id)
      load({ silent: true })
      return
    }
    dialogError.value = Object.values(e.response?.data?.errors || {}).flat()[0] || e.response?.data?.message || 'We couldn’t reach the server. Please try again.'
  }
}

onMounted(() => { load(); loadOrganisation() })
</script>

<template>
  <AdminLayout>
    <section class="aa-page">
      <AdminAccountWizard v-if="adding" ref="wizardRef" :accounts="accounts" @close="requestClose($event)" @created="onCreated" />

      <template v-else>
        <header class="aa-head">
          <div>
            <p class="aa-eyebrow">Administration</p>
            <h1 id="aa-title">Admin accounts</h1>
            <p class="aa-sub">Everyone who can sign in to the admin area, and what they can do.</p>
            <button type="button" class="aa-guide-btn" @click="openDialog({ type: 'roles' }, $event.currentTarget)"><AppIcon name="info" :size="15" />What can each role do?</button>
          </div>
          <dl v-if="!loading && !loadError" class="aa-stats">
            <div><dt>Accounts</dt><dd>{{ accounts.length }}</dd></div>
            <div><dt>Master Admins</dt><dd>{{ masterCount }}</dd></div>
            <div v-if="pendingCount"><dt>Must set a password</dt><dd>{{ pendingCount }}</dd></div>
          </dl>
        </header>

        <div class="aa-live" role="status" aria-live="polite">
          <Transition name="aa-fade">
            <div v-if="toast" class="aa-toast" :class="`aa-toast--${toast.type}`">
              <AppIcon :name="toast.type === 'success' ? 'check-circle' : 'alert-circle'" :size="18" />
              <span>{{ toast.text }}</span>
              <button type="button" class="aa-icon-btn" aria-label="Dismiss message" @click="toast = null"><AppIcon name="x" :size="16" /></button>
            </div>
          </Transition>
        </div>

        <nav class="aa-tabs" aria-label="Admin accounts sections">
          <button v-for="item in TABS" :key="item.value" type="button" class="aa-tab" :class="{ 'is-active': tab === item.value }" :aria-current="tab === item.value ? 'page' : undefined" @click="setTab(item.value)">
            <AppIcon :name="item.icon" :size="16" />{{ item.label }}
          </button>
        </nav>

        <article v-if="tab !== 'accounts'" class="aa-card">
          <OrganisationPanel :tab="tab" :organisation="organisation" :loading="orgLoading" :error="orgError" @changed="loadOrganisation(); load({ silent: true })" @notify="notify" @assign="openAssign" />
        </article>

        <article v-else class="aa-card" aria-labelledby="aa-title">
          <div class="aa-toolbar" role="toolbar" aria-label="Account actions">
            <button type="button" class="aa-btn aa-btn--primary" @click="openWizard"><AppIcon name="user-plus" :size="17" />Add an account</button>
            <button type="button" class="aa-btn aa-btn--quiet" :disabled="loading" @click="load()"><AppIcon name="refresh" :size="16" />Refresh</button>
            <button type="button" class="aa-btn aa-btn--quiet" :disabled="!visibleAccounts.length" @click="exportList"><AppIcon name="download" :size="16" />Export list</button>
            <button type="button" class="aa-btn aa-btn--quiet aa-btn--danger" :disabled="!selectedAccounts.length" @click="openDialog({ type: 'bulk-delete' }, $event.currentTarget)"><AppIcon name="trash" :size="16" />Delete<span v-if="selectedAccounts.length" class="aa-count">{{ selectedAccounts.length }}</span></button>
            <div class="aa-filters">
              <label class="aa-search">
                <span class="sr-only">Search accounts</span>
                <AppIcon name="search" :size="16" />
                <input v-model="query" type="search" placeholder="Search name, email or phone" />
              </label>
              <label class="aa-select">
                <span class="sr-only">Filter by role</span>
                <select v-model="roleFilter">
                  <option value="all">All roles ({{ accounts.length }})</option>
                  <option v-for="role in roleOptions" :key="role.value" :value="role.value">{{ role.label }} ({{ roleCount(role.value) }})</option>
                </select>
                <AppIcon class="aa-select-chevron" name="chevron-down" :size="16" />
              </label>
              <label v-if="teamOptions.length" class="aa-select">
                <span class="sr-only">Filter by team</span>
                <select v-model="teamFilter">
                  <option value="all">All teams</option>
                  <option v-for="team in teamOptions" :key="team.id" :value="String(team.id)">{{ team.name }}</option>
                  <option value="none">Not in a team</option>
                </select>
                <AppIcon class="aa-select-chevron" name="chevron-down" :size="16" />
              </label>
            </div>
          </div>

          <div v-if="loading" class="aa-skeletons" aria-busy="true" aria-label="Loading accounts">
            <div v-for="n in 4" :key="n" class="aa-skeleton-row">
              <span class="aa-skeleton aa-skeleton--avatar"></span>
              <span class="aa-skeleton-lines"><span class="aa-skeleton aa-skeleton--w60"></span><span class="aa-skeleton aa-skeleton--w40"></span></span>
              <span class="aa-skeleton aa-skeleton--pill"></span>
            </div>
          </div>

          <div v-else-if="loadError" class="aa-state" role="alert">
            <span class="aa-state-icon is-error" aria-hidden="true"><AppIcon name="alert-circle" :size="22" /></span>
            <strong>Account list unavailable</strong>
            <p>{{ loadError }}</p>
            <button type="button" class="aa-btn aa-btn--ghost" @click="load()"><AppIcon name="refresh" :size="16" />Try again</button>
          </div>

          <div v-else-if="visibleAccounts.length === 0" class="aa-state">
            <span class="aa-state-icon" aria-hidden="true"><AppIcon name="search" :size="22" /></span>
            <strong>No one matches these filters</strong>
            <p>Try a different name, email or role.</p>
            <button type="button" class="aa-btn aa-btn--ghost" @click="clearFilters">Clear filters</button>
          </div>

          <table v-else class="aa-table">
            <caption class="sr-only">Admin accounts</caption>
            <thead>
              <tr>
                <th class="aa-col-check"><input type="checkbox" :checked="allSelected" :indeterminate="someSelected" :disabled="!selectable.length" aria-label="Select all accounts shown" @change="toggleAll" /></th>
                <th>Name</th>
                <th>Role</th>
                <th>Position · Teams</th>
                <th>Status</th>
                <th><span class="sr-only">Actions</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="account in visibleAccounts" :key="account.id" :class="{ 'is-new': newIds.has(account.id), 'is-selected': selected.has(account.id) }">
                <td class="aa-col-check"><input type="checkbox" :checked="selected.has(account.id)" :disabled="account.id === meId" :aria-label="account.id === meId ? 'You can’t select your own account' : `Select ${account.name}`" @change="toggle(account.id)" /></td>
                <td>
                  <div class="aa-person">
                    <span class="aa-avatar" :class="{ 'is-master': account.role === 'admin' }" aria-hidden="true">{{ initials(account.name) }}</span>
                    <div class="aa-person-main">
                      <p class="aa-person-name"><strong>{{ account.name }}</strong><span v-if="account.id === meId" class="aa-badge">You</span><span v-if="newIds.has(account.id)" class="aa-badge aa-badge--new">NEW</span></p>
                      <p class="aa-person-sub">{{ account.email }}<template v-if="account.phone"> · {{ account.phone }}</template></p>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="aa-role" :class="account.role === 'admin' ? 'aa-role--master' : roleOf(account.role)?.group === 'events' ? 'aa-role--events' : 'aa-role--portal'" :title="roleOf(account.role)?.description">
                    <AppIcon v-if="account.role === 'admin'" name="shield-check" :size="13" />{{ roleLabel(account.role) }}
                  </span>
                </td>
                <td class="aa-col-org">
                  <p class="aa-position" :class="{ 'is-empty': !account.position }">{{ account.position?.name || 'No position' }}</p>
                  <ul v-if="account.teams?.length" class="aa-team-list">
                    <li v-for="team in account.teams" :key="team.id" class="aa-team-chip" :class="{ 'is-archived': team.archived }"><strong>{{ team.name }}</strong>{{ team.authorities.map((item) => item[0].toUpperCase() + item.slice(1)).join(', ') }}</li>
                  </ul>
                  <p v-else class="aa-position is-empty">Not in a team</p>
                </td>
                <td>
                  <span class="aa-status" :class="account.must_change_password ? 'is-pending' : 'is-active'">{{ account.must_change_password ? 'Must set a password' : 'Active' }}</span>
                  <small v-if="account.two_factor && account.two_factor !== 'off'" class="aa-added aa-2fa" :class="{ 'is-on': account.two_factor === 'on' }"><AppIcon name="shield-check" :size="12" />{{ account.two_factor === 'on' ? 'Two-step sign-in on' : 'Sets up two-step sign-in at next sign-in' }}</small>
                  <small v-if="addedOn(account.created_at)" class="aa-added">Added {{ addedOn(account.created_at) }}</small>
                </td>
                <td class="aa-col-actions">
                  <div v-if="account.id === meId" class="aa-actions">
                    <button type="button" title="Assign" class="aa-btn aa-btn--quiet" :disabled="!organisation" :aria-label="`Assign your position and teams`" @click="openAssign(account)"><AppIcon name="users-group" :size="15" /><span>Assign</span></button>
                    <span class="aa-self-note">Signed in</span>
                  </div>
                  <div v-else class="aa-actions">
                    <button type="button" title="Assign" class="aa-btn aa-btn--quiet" :disabled="!organisation" :aria-label="`Assign ${account.name}’s position and teams`" @click="openAssign(account)"><AppIcon name="users-group" :size="15" /><span>Assign</span></button>
                    <button type="button" title="Profile" class="aa-btn aa-btn--quiet" :aria-label="`View ${account.name}’s personnel profile`" @click="openDialog({ type: 'profile', account }, $event.currentTarget)"><AppIcon name="eye" :size="15" /><span>Profile</span></button>
                    <button type="button" title="Edit" class="aa-btn aa-btn--quiet" :aria-label="`Edit ${account.name}’s account`" @click="openDialog({ type: 'edit', account }, $event.currentTarget)"><AppIcon name="user" :size="15" /><span>Edit</span></button>
                    <RouterLink :to="{ path: '/admin/activity', query: { person: account.id } }" title="History" class="aa-btn aa-btn--quiet" :aria-label="`${account.name}’s activity history`"><AppIcon name="activity" :size="15" /><span>History</span></RouterLink>
                    <button type="button" title="Role" class="aa-btn aa-btn--quiet" :aria-label="`Change role for ${account.name}`" @click="openDialog({ type: 'role', account }, $event.currentTarget)"><AppIcon name="pen" :size="15" /><span>Role</span></button>
                    <button type="button" title="Delete" class="aa-btn aa-btn--quiet aa-btn--danger" :aria-label="`Delete ${account.name}’s account`" @click="openDialog({ type: 'delete', account }, $event.currentTarget)"><AppIcon name="trash" :size="15" /><span>Delete</span></button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="!loading && !loadError && accounts.length" class="aa-footnote">
            <AppIcon name="info" :size="14" />You can’t delete or change your own account here, so there is always at least one Master Admin.
          </p>
        </article>
      </template>

      <!-- Dialogs -->
      <dialog ref="dialogEl" class="aa-dialog" :class="{ 'aa-dialog--wide': dialog?.type === 'created', 'aa-dialog--guide': dialog?.type === 'roles' }" aria-labelledby="aa-dialog-title" @close="onDialogClosed" @cancel="onDialogCancel">
        <form v-if="dialog" method="dialog" class="aa-dialog-body" @submit.prevent="confirmDialog">
          <template v-if="dialog.type === 'created'">
            <span class="aa-dialog-icon" aria-hidden="true"><AppIcon name="check-circle" :size="22" /></span>
            <h2 id="aa-dialog-title">{{ dialog.account.name }} can now sign in</h2>
            <dl class="aa-facts">
              <div><dt>Sign-in email</dt><dd>{{ dialog.account.email }}</dd></div>
              <div v-if="dialog.account.phone"><dt>Phone</dt><dd>{{ dialog.account.phone }}</dd></div>
              <div><dt>Role</dt><dd>{{ roleLabel(dialog.account.role) }}</dd></div>
              <div><dt>Sign-in page</dt><dd>{{ signInUrl }}</dd></div>
            </dl>
            <div class="aa-secret">
              <span class="aa-secret-label">{{ dialog.autoPassword ? 'Temporary password' : 'Password' }}</span>
              <code>{{ dialog.password }}</code>
              <button type="button" class="aa-btn aa-btn--ghost aa-btn--sm" @click="copy('password', dialog.password)"><AppIcon :name="copied === 'password' ? 'check' : 'copy'" :size="15" />{{ copied === 'password' ? 'Copied' : 'Copy' }}</button>
            </div>
            <p class="aa-hint"><strong>This is the only time the password is shown.</strong> Share it privately, for example in person or by phone. {{ dialog.account.must_change_password ? 'They’ll choose their own password the first time they sign in.' : 'They’ll keep using this password.' }}</p>
            <p v-if="dialogError" class="aa-form-error" role="alert"><AppIcon name="alert-circle" :size="16" />{{ dialogError }}</p>
            <div class="aa-dialog-actions">
              <button type="button" class="aa-btn aa-btn--ghost" @click="copy('details', signInDetails(dialog))"><AppIcon :name="copied === 'details' ? 'check' : 'copy'" :size="15" />{{ copied === 'details' ? 'Copied' : 'Copy sign-in details' }}</button>
              <button type="button" class="aa-btn aa-btn--ghost" @click="addAnother"><AppIcon name="user-plus" :size="15" />Add another</button>
              <button type="button" class="aa-btn aa-btn--primary" @click="closeDialog">Done</button>
            </div>
          </template>

          <template v-else>
            <template v-if="dialog.type === 'discard'">
              <span class="aa-dialog-icon is-warn" aria-hidden="true"><AppIcon name="alert-circle" :size="22" /></span>
              <h2 id="aa-dialog-title">Discard this new account?</h2>
              <p>What you entered will be lost.</p>
            </template>

            <template v-else-if="dialog.type === 'role'">
              <span class="aa-dialog-icon" aria-hidden="true"><AppIcon name="pen" :size="20" /></span>
              <h2 id="aa-dialog-title">Change role</h2>
              <p><strong>{{ dialog.account.name }}</strong> · {{ dialog.account.email }}<br />Current role: {{ roleLabel(dialog.account.role) }}</p>
              <div class="aa-field">
                <label for="aa-next-role">New role</label>
                <div class="aa-select">
                  <select id="aa-next-role" v-model="nextRole" aria-describedby="aa-next-role-desc">
                    <optgroup v-for="group in ROLE_GROUPS" :key="group.value" :label="group.label">
                      <option v-for="role in STAFF_ROLES.filter((r) => r.group === group.value)" :key="role.value" :value="role.value">{{ role.label }}</option>
                    </optgroup>
                  </select>
                  <AppIcon class="aa-select-chevron" name="chevron-down" :size="16" />
                </div>
                <p id="aa-next-role-desc" class="aa-hint">{{ roleOf(nextRole)?.description }}</p>
              </div>
              <p v-if="roleChangeWarning" class="aa-callout"><AppIcon name="alert-circle" :size="16" />{{ roleChangeWarning }}</p>
            </template>

            <template v-else-if="dialog.type === 'edit'">
              <h2 id="aa-dialog-title">Edit account</h2>
              <p>{{ dialog.account.email }}</p>
              <div class="aa-field" :class="{ 'has-error': editErrors.name }">
                <label for="aa-edit-name">Display name</label>
                <input id="aa-edit-name" v-model="editForm.name" type="text" maxlength="100" required />
                <p v-if="editErrors.name" class="aa-err">{{ editErrors.name }}</p>
              </div>
              <div class="aa-field" :class="{ 'has-error': editErrors.phone }">
                <label for="aa-edit-phone">Phone number <span class="aa-optional">Optional</span></label>
                <input id="aa-edit-phone" v-model="editForm.phone" type="tel" inputmode="tel" placeholder="012 345 678" />
                <p v-if="editErrors.phone" class="aa-err">{{ editErrors.phone }}</p>
              </div>
              <div class="aa-field" :class="{ 'has-error': editErrors.password }">
                <label for="aa-edit-password">New password</label>
                <div class="aa-password">
                  <input id="aa-edit-password" v-model="editForm.password" :type="editShowPassword ? 'text' : 'password'" autocomplete="new-password" aria-describedby="aa-edit-password-hint" />
                  <button type="button" class="aa-icon-btn aa-password-toggle" :aria-pressed="editShowPassword" :aria-label="editShowPassword ? 'Hide password' : 'Show password'" @click="editShowPassword = !editShowPassword"><AppIcon :name="editShowPassword ? 'eye-off' : 'eye'" :size="18" /></button>
                </div>
                <p v-if="editErrors.password" class="aa-err">{{ editErrors.password }}</p>
                <p id="aa-edit-password-hint" class="aa-hint">Leave empty to keep their current password. A new one signs them out everywhere. <button type="button" class="aa-link" @click="fillPassword">Create one for me</button></p>
              </div>
              <label v-if="editForm.password" class="aa-check"><input v-model="editForm.mustChange" type="checkbox" />Ask them to choose a new password when they next sign in</label>
              <label v-if="dialog.account?.two_factor === 'on'" class="aa-check"><input v-model="editForm.resetTwoFactor" type="checkbox" /><span>Reset two-step sign-in <small class="aa-check-note">For a lost or new phone: they set up their authenticator app again when they next sign in.</small></span></label>
            </template>

            <template v-else-if="dialog.type === 'profile'">
              <h2 id="aa-dialog-title">{{ dialog.account.name }}</h2>
              <p>{{ staffProfileLoading ? 'Loading…' : !staffProfile?.profile ? 'No personnel profile yet.' : staffProfile.submitted_at ? `Submitted ${addedOn(staffProfile.submitted_at)}` : 'Draft — not submitted yet' }}</p>
              <dl v-if="profileRows.length" class="aa-profile">
                <div v-for="[label, value] in profileRows" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
              </dl>
              <div v-if="staffProfile && Object.keys(staffProfile.documents).length" class="aa-profile-docs">
                <button v-for="(document, slot) in staffProfile.documents" :key="slot" type="button" class="aa-btn aa-btn--ghost" @click="saveDocument(slot, document)"><AppIcon name="download" :size="15" />{{ DOCUMENT_LABELS[slot] || slot }}</button>
              </div>
            </template>

            <template v-else-if="dialog.type === 'roles'">
              <span class="aa-dialog-icon" aria-hidden="true"><AppIcon name="shield-check" :size="20" /></span>
              <h2 id="aa-dialog-title">What each role can do</h2>
              <p>Roles go from the most access to the least. Choose the lowest role that still lets someone do their job.</p>
              <ul class="aa-guide">
                <li v-for="role in STAFF_ROLES" :key="role.value" class="aa-guide-role">
                  <div class="aa-guide-head">
                    <span class="aa-role" :class="role.value === 'admin' ? 'aa-role--master' : role.group === 'events' ? 'aa-role--events' : 'aa-role--portal'"><AppIcon v-if="role.value === 'admin'" name="shield-check" :size="13" />{{ role.label }}</span>
                    <span v-if="!loading && !loadError" class="aa-guide-count">{{ roleCount(role.value) === 1 ? '1 person' : `${roleCount(role.value)} people` }}</span>
                  </div>
                  <p>{{ role.description }}</p>
                  <ul class="aa-guide-access" :aria-label="`${role.label} access`">
                    <li :class="{ 'is-off': role.access.events === 'No event pages' }"><AppIcon name="calendar" :size="13" />{{ role.access.events }}</li>
                    <li :class="{ 'is-off': !role.access.approves }"><AppIcon :name="role.access.approves ? 'check' : 'x'" :size="13" />{{ role.access.approves ? 'Approves requests' : 'Doesn’t approve requests' }}</li>
                    <li><AppIcon name="receipt" :size="13" />Finance: {{ role.access.finance }}</li>
                    <li v-if="role.access.settings"><AppIcon name="user-plus" :size="13" />Admin accounts and settings</li>
                  </ul>
                </li>
              </ul>
              <p class="aa-hint">All four Officer levels have the same access. The number is only a label for your records, such as a job grade. Finance vouchers go: prepared → checked by a Manager → verified by an Event Admin → approved by a Master Admin.</p>
            </template>

            <template v-else-if="dialog.type === 'bulk-delete'">
              <span class="aa-dialog-icon is-danger" aria-hidden="true"><AppIcon name="trash" :size="20" /></span>
              <h2 id="aa-dialog-title">Delete {{ selectedAccounts.length === 1 ? 'this account' : `${selectedAccounts.length} accounts` }}?</h2>
              <ul class="aa-delete-list">
                <li v-for="target in selectedAccounts" :key="target.id"><strong>{{ target.name }}</strong><span>{{ target.email }} · {{ roleLabel(target.role) }}</span></li>
              </ul>
              <ul class="aa-consequences">
                <li>They will no longer be able to sign in.</li>
                <li>Events they created are kept; only Master Admins can manage them afterwards.</li>
                <li>Any event registrations made with these accounts are removed.</li>
              </ul>
              <p class="aa-strong-note">This can’t be undone.</p>
            </template>

            <template v-else>
              <span class="aa-dialog-icon is-danger" aria-hidden="true"><AppIcon name="trash" :size="20" /></span>
              <h2 id="aa-dialog-title">Delete this account?</h2>
              <div class="aa-dialog-person">
                <span class="aa-avatar" :class="{ 'is-master': dialog.account.role === 'admin' }" aria-hidden="true">{{ initials(dialog.account.name) }}</span>
                <div><strong>{{ dialog.account.name }}</strong><span>{{ dialog.account.email }}</span><span>{{ roleLabel(dialog.account.role) }}</span></div>
              </div>
              <ul class="aa-consequences">
                <li>They will no longer be able to sign in.</li>
                <li>Events they created are kept; only Master Admins can manage them afterwards.</li>
                <li>Any event registrations made with this account are removed.</li>
              </ul>
              <p class="aa-strong-note">This can’t be undone.</p>
            </template>

            <p v-if="dialogError" class="aa-form-error" role="alert"><AppIcon name="alert-circle" :size="16" />{{ dialogError }}</p>

            <div class="aa-dialog-actions">
              <button type="button" class="aa-btn aa-btn--ghost" :disabled="dialogBusy" @click="closeDialog">{{ ['profile', 'roles'].includes(dialog.type) ? 'Close' : dialog.type === 'discard' ? 'Keep editing' : 'Cancel' }}</button>
              <button v-if="!['profile', 'roles'].includes(dialog.type)" type="submit" class="aa-btn" :class="['delete', 'bulk-delete', 'discard'].includes(dialog.type) ? 'aa-btn--danger-solid' : 'aa-btn--primary'" :disabled="dialogBusy || confirmDisabled" :aria-busy="dialogBusy">
                <span v-if="dialogBusy" class="aa-spinner" aria-hidden="true"></span>{{ confirmLabel }}
              </button>
            </div>
          </template>
        </form>
      </dialog>
      <AssignDialog v-if="assigning && organisation" :account="assigning" :organisation="organisation" @close="assigning = null" @saved="onAssigned" />
    </section>
  </AdminLayout>
</template>

<style scoped>
.aa-page {
  --aa-ink: #0f1c2e;
  --aa-text: #33475b;
  --aa-muted: #5f7286;
  --aa-line: #e3e9f0;
  --aa-line-soft: #eef2f6;
  --aa-green: #0b7f62;
  --aa-green-dark: #086a51;
  --aa-green-soft: #e8f5f0;
  --aa-red: #b42318;
  --aa-amber: #8a5a06;
  max-width: 1240px;
  margin: 0 auto;
  padding: 28px 0 40px;
  color: var(--aa-text);
}

/* Header */
.aa-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 22px; }
.aa-eyebrow { margin: 0 0 6px; color: var(--aa-green); font-size: .7rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
.aa-head h1 { margin: 0; color: var(--aa-ink); font-size: clamp(1.5rem, 2.4vw, 1.85rem); font-weight: 700; letter-spacing: -.02em; line-height: 1.2; }
.aa-sub { margin: 6px 0 0; color: var(--aa-muted); font-size: .9rem; }
.aa-guide-btn { display: inline-flex; align-items: center; gap: 6px; margin: 10px 0 0; padding: 6px 12px; border: 1px solid #cfe6dd; border-radius: 999px; background: var(--aa-green-soft); color: #075e48; font: inherit; font-size: .8rem; font-weight: 650; cursor: pointer; }
.aa-guide-btn:hover, .aa-guide-btn:not(:disabled):hover { border-color: #9fd3bf; background: #dcf1e9; transform: none; }
.aa-guide-btn:focus-visible { outline: 3px solid rgba(11, 127, 98, .3); outline-offset: 2px; }
.aa-stats { display: flex; gap: 10px; margin: 0; }
.aa-stats div { min-width: 104px; padding: 10px 14px; border: 1px solid var(--aa-line); border-radius: 10px; background: #fff; }
.aa-stats dt { color: var(--aa-muted); font-size: .7rem; font-weight: 600; }
.aa-stats dd { margin: 2px 0 0; color: var(--aa-ink); font-size: 1.2rem; font-weight: 700; font-variant-numeric: tabular-nums; }

/* Toast */
.aa-live:empty { display: none; }
.aa-toast { display: flex; align-items: flex-start; gap: 10px; margin: 0 0 18px; padding: 12px 12px 12px 16px; border: 1px solid; border-radius: 10px; font-size: .88rem; font-weight: 550; line-height: 1.45; }
.aa-toast > svg { flex: none; margin-top: 1px; }
.aa-toast span { flex: 1; }
.aa-toast--success { border-color: #b7e4d2; background: #f0faf6; color: #075e48; }
.aa-toast--error { border-color: #f5c2bd; background: #fef4f3; color: var(--aa-red); }
.aa-fade-enter-active, .aa-fade-leave-active { transition: opacity .18s ease, transform .18s ease; }
.aa-fade-enter-from, .aa-fade-leave-to { opacity: 0; transform: translateY(-4px); }

/* Card + toolbar */
.aa-card { min-width: 0; overflow: hidden; border: 1px solid var(--aa-line); border-radius: 14px; background: #fff; box-shadow: 0 1px 2px rgba(15, 28, 46, .04), 0 6px 20px rgba(15, 28, 46, .04); container-type: inline-size; }
.aa-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 14px 18px; border-bottom: 1px solid var(--aa-line-soft); }
.aa-toolbar > .aa-btn--primary { margin-right: 6px; }
.aa-count { display: inline-grid; min-width: 20px; height: 20px; place-items: center; padding: 0 6px; box-sizing: border-box; border-radius: 999px; background: var(--aa-red); color: #fff; font-size: .7rem; }
.aa-filters { display: flex; flex: 1 1 320px; justify-content: flex-end; gap: 8px; }
.aa-search { position: relative; display: flex; flex: 1 1 auto; max-width: 300px; min-width: 0; align-items: center; }
.aa-search svg { position: absolute; left: 12px; color: var(--aa-muted); pointer-events: none; }
.aa-search input { width: 100%; height: 40px; box-sizing: border-box; margin: 0; padding: 0 12px 0 36px; border: 1px solid #cfd9e3; border-radius: 9px; background: #fff; color: var(--aa-ink); font: inherit; font-size: .88rem; }
.aa-search input:focus, .aa-select select:focus, .aa-field input:focus { border-color: var(--aa-green); outline: none; box-shadow: 0 0 0 3px rgba(11, 127, 98, .16); }
.aa-select { position: relative; display: block; flex: 0 0 170px; }
.aa-select select { width: 100%; height: 40px; box-sizing: border-box; margin: 0; padding: 0 38px 0 12px; border: 1px solid #cfd9e3; border-radius: 9px; background: #fff; color: var(--aa-ink); font: inherit; font-size: .88rem; appearance: none; cursor: pointer; }
.aa-select-chevron { position: absolute; top: 50%; right: 12px; color: var(--aa-muted); pointer-events: none; transform: translateY(-50%); }

/* Table */
.aa-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
.aa-table th { padding: 10px 14px; border-bottom: 1px solid var(--aa-line); background: #fafbfc; color: var(--aa-muted); font-size: .74rem; font-weight: 650; letter-spacing: .02em; text-align: left; white-space: nowrap; }
.aa-table td { padding: 12px 14px; border-bottom: 1px solid var(--aa-line-soft); vertical-align: middle; }
.aa-table tbody tr { transition: background-color .4s ease; }
.aa-table tbody tr:hover { background: #fafbfc; }
.aa-table tbody tr.is-selected { background: #f6f9ff; }
.aa-table tbody tr.is-new { background: #effaf5; }
.aa-table tbody tr:last-child td { border-bottom: 0; }
.aa-col-check { width: 36px; padding-right: 0 !important; }
.aa-col-check input { width: 17px; height: 17px; margin: 0; accent-color: var(--aa-green); cursor: pointer; }
.aa-col-check input:disabled { cursor: not-allowed; opacity: .4; }
.aa-person { display: flex; align-items: center; gap: 12px; min-width: 0; }
.aa-person-main { min-width: 0; }
.aa-person-name { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 0; }
.aa-person-name strong { color: var(--aa-ink); font-size: .92rem; font-weight: 650; }
.aa-person-sub { margin: 2px 0 0; color: var(--aa-muted); font-size: .82rem; overflow-wrap: anywhere; }
.aa-avatar { display: grid; width: 38px; height: 38px; flex: none; place-items: center; border-radius: 50%; background: #e2e8f0; color: #334155; font-size: .76rem; font-weight: 700; }
.aa-avatar.is-master { background: #0f2f39; color: #fff; }
.aa-badge { padding: 2px 8px; border-radius: 999px; background: var(--aa-green-soft); color: var(--aa-green-dark); font-size: .68rem; font-weight: 700; }
.aa-badge--new { background: var(--aa-green); color: #fff; letter-spacing: .04em; }
.aa-role { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border: 1px solid; border-radius: 999px; font-size: .76rem; font-weight: 650; white-space: nowrap; }
.aa-role--master { border-color: #0f2f39; background: #0f2f39; color: #fff; }
.aa-role--events { border-color: #cfe6dd; background: var(--aa-green-soft); color: #075e48; }
.aa-role--portal { border-color: #d8e1ea; background: #f4f7fa; color: #3c5066; }
.aa-status { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; font-weight: 600; white-space: nowrap; }
.aa-status::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
.aa-status.is-active { color: var(--aa-green); }
.aa-status.is-pending { color: var(--aa-amber); }
.aa-added { display: block; margin-top: 3px; color: var(--aa-muted); font-size: .74rem; }
/* Tabs and the Position · Teams column */
.aa-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 12px; }
.aa-tab { display: inline-flex; align-items: center; gap: 7px; height: 40px; padding: 0 16px; border: 1px solid var(--aa-line); border-radius: 999px; background: #fff; color: var(--aa-text); font-size: .9rem; font-weight: 700; }
.aa-tab:hover { border-color: #b9c8d6; }
.aa-tab.is-active { border-color: var(--aa-green); background: var(--aa-green); color: #fff; }
.aa-tab:focus-visible { outline: 3px solid rgba(11, 127, 98, .35); outline-offset: 2px; }
.aa-col-org { min-width: 180px; }
/* Laptop widths: the row actions become icons (each has a tooltip and a spoken label) so names stay on one line. */
@media (max-width: 1500px) {
  .aa-actions .aa-btn > span { display: none; }
  .aa-actions .aa-btn { padding-inline: 9px; }
  .aa-actions .aa-btn svg { flex: none; }
}
.aa-position { margin: 0 0 4px; color: var(--aa-ink); font-size: .84rem; font-weight: 600; }
.aa-position.is-empty { color: var(--aa-muted); font-weight: 400; font-style: italic; }
.aa-team-list { display: flex; flex-wrap: wrap; gap: 4px; margin: 0; padding: 0; list-style: none; }
.aa-team-chip { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border-radius: 999px; background: var(--aa-green-soft); color: var(--aa-green-dark); font-size: .72rem; }
.aa-team-chip strong { font-weight: 800; }
.aa-team-chip.is-archived { background: #f0f4f7; color: var(--aa-muted); }
.aa-2fa { display: flex; align-items: center; gap: 4px; }
.aa-2fa.is-on { color: var(--aa-green-dark); }
.aa-check-note { display: block; margin-top: 2px; color: var(--aa-muted); font-size: .8rem; }
.aa-col-actions { text-align: right; }
.aa-actions { display: flex; flex-wrap: nowrap; justify-content: flex-end; gap: 2px; }
.aa-self-note { color: var(--aa-muted); font-size: .8rem; }
.aa-footnote { display: flex; align-items: flex-start; gap: 8px; margin: 0; padding: 12px 18px 14px; border-top: 1px solid var(--aa-line-soft); background: #fafbfc; color: var(--aa-muted); font-size: .78rem; line-height: 1.45; }
.aa-footnote svg { flex: none; margin-top: 2px; }

/* Narrow: each account becomes a card. */
@container (max-width: 820px) {
  .aa-table thead { display: none; }
  .aa-table, .aa-table tbody { display: block; }
  .aa-table tr { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; grid-template-areas: "check person person" ". role status" ". actions actions"; gap: 8px 10px; padding: 14px 16px; border-bottom: 1px solid var(--aa-line-soft); }
  .aa-table td { padding: 0; border: 0; }
  .aa-table td:nth-child(1) { grid-area: check; align-self: center; }
  .aa-table td:nth-child(2) { grid-area: person; }
  .aa-table td:nth-child(3) { grid-area: role; }
  .aa-table td:nth-child(4) { grid-area: status; text-align: right; }
  .aa-table td:nth-child(5) { grid-area: actions; text-align: left; }
  .aa-actions { flex-wrap: wrap; justify-content: flex-start; }
  .aa-filters { flex-basis: 100%; justify-content: stretch; }
  .aa-search { max-width: none; }
}

/* Buttons */
.aa-btn { display: inline-flex; min-width: 0; text-decoration: none; min-height: 40px; align-items: center; justify-content: center; gap: 8px; margin: 0; padding: 0 16px; border: 1px solid transparent; border-radius: 9px; background: transparent; box-shadow: none; font: inherit; font-size: .86rem; font-weight: 650; line-height: 1; white-space: nowrap; cursor: pointer; transition: background-color .15s ease, border-color .15s ease, color .15s ease; }
.aa-btn:hover, .aa-btn:not(:disabled):hover { transform: none; }
.aa-btn:disabled { cursor: not-allowed; opacity: .5; }
.aa-btn[aria-busy="true"] { cursor: progress; opacity: .85; }
.aa-btn--primary { background: var(--aa-green); color: #fff; }
.aa-btn--primary:not(:disabled):hover { background: var(--aa-green-dark); }
.aa-btn--ghost { border-color: #cfd9e3; background: #fff; color: var(--aa-ink); }
.aa-btn--ghost:not(:disabled):hover { border-color: #b3c2d0; background: #f6f8fa; }
.aa-btn--quiet { min-height: 36px; padding: 0 10px; color: var(--aa-text); font-size: .82rem; }
.aa-btn--quiet:not(:disabled):hover { background: #f1f5f9; color: var(--aa-ink); }
.aa-btn--danger { color: var(--aa-red); }
.aa-btn--danger:not(:disabled):hover { background: #fef4f3; color: #912018; }
.aa-btn--danger-solid { background: var(--aa-red); color: #fff; }
.aa-btn--danger-solid:not(:disabled):hover { background: #912018; }
.aa-btn--sm { min-height: 34px; padding: 0 12px; font-size: .8rem; }
.aa-icon-btn { display: grid; width: 36px; min-width: 0; height: 36px; min-height: 0; place-items: center; margin: 0; padding: 0; border: 0; border-radius: 7px; background: transparent; box-shadow: none; color: var(--aa-muted); cursor: pointer; }
.aa-icon-btn:hover, .aa-icon-btn:not(:disabled):hover { background: rgba(15, 28, 46, .06); color: var(--aa-ink); transform: none; }
.aa-btn:focus-visible, .aa-icon-btn:focus-visible, .aa-link:focus-visible { outline: 3px solid rgba(11, 127, 98, .35); outline-offset: 2px; }
.aa-spinner { width: 15px; height: 15px; border: 2px solid rgba(255, 255, 255, .45); border-top-color: #fff; border-radius: 50%; animation: aa-spin .7s linear infinite; }
@keyframes aa-spin { to { transform: rotate(360deg); } }
.aa-link { margin: 0; padding: 0 2px; border: 0; background: none; color: var(--aa-green); font: inherit; font-weight: 650; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }

/* States */
.aa-state { display: grid; justify-items: center; gap: 6px; padding: 48px 24px; text-align: center; }
.aa-state strong { color: var(--aa-ink); font-size: .95rem; }
.aa-state p { max-width: 36ch; margin: 0 0 8px; color: var(--aa-muted); font-size: .86rem; }
.aa-state-icon { display: grid; width: 48px; height: 48px; margin-bottom: 6px; place-items: center; border-radius: 12px; background: var(--aa-green-soft); color: var(--aa-green); }
.aa-state-icon.is-error { background: #fef4f3; color: var(--aa-red); }
.aa-skeletons { padding: 8px 22px 14px; }
.aa-skeleton-row { display: flex; align-items: center; gap: 14px; padding: 12px 0; }
.aa-skeleton { display: block; border-radius: 6px; background: linear-gradient(90deg, #eef2f6 25%, #f6f8fa 50%, #eef2f6 75%); background-size: 200% 100%; animation: aa-shimmer 1.3s ease infinite; }
.aa-skeleton--avatar { flex: none; width: 38px; height: 38px; border-radius: 50%; }
.aa-skeleton-lines { display: grid; flex: 1; gap: 8px; }
.aa-skeleton--w60 { width: 55%; height: 11px; }
.aa-skeleton--w40 { width: 38%; height: 10px; }
.aa-skeleton--pill { flex: none; width: 96px; height: 24px; border-radius: 999px; }
@keyframes aa-shimmer { to { background-position: -200% 0; } }

/* Dialog */
.aa-dialog { position: fixed; inset: 0; width: min(460px, calc(100vw - 32px)); height: fit-content; max-height: calc(100dvh - 32px); margin: auto; padding: 0; border: 0; border-radius: 14px; background: #fff; box-shadow: 0 24px 60px rgba(15, 28, 46, .28); color: var(--aa-text); }
.aa-dialog--wide { width: min(520px, calc(100vw - 32px)); }
.aa-dialog--guide { width: min(620px, calc(100vw - 32px)); }
/* Role guide */
.aa-guide { display: grid; gap: 10px; margin: 0; padding: 0; list-style: none; }
.aa-guide-role { display: grid; gap: 8px; padding: 12px 14px; border: 1px solid var(--aa-line); border-radius: 11px; background: #fcfdfe; }
.aa-guide-role > p { margin: 0; color: var(--aa-text); font-size: .84rem; line-height: 1.5; }
.aa-guide-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.aa-guide-count { color: var(--aa-muted); font-size: .76rem; font-weight: 600; white-space: nowrap; }
.aa-guide-access { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none; }
.aa-guide-access li { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; background: var(--aa-green-soft); color: #075e48; font-size: .74rem; font-weight: 600; }
.aa-guide-access li.is-off { background: #f1f4f7; color: var(--aa-muted); }
.aa-dialog::backdrop { background: rgba(15, 28, 46, .5); }
.aa-dialog-body { display: grid; gap: 14px; padding: 24px; }
.aa-dialog-body h2 { margin: 0; color: var(--aa-ink); font-size: 1.12rem; font-weight: 700; }
.aa-dialog-body > p { margin: 0; font-size: .9rem; line-height: 1.5; }
.aa-dialog-icon { display: grid; width: 44px; height: 44px; place-items: center; border-radius: 12px; background: var(--aa-green-soft); color: var(--aa-green); }
.aa-dialog-icon.is-warn { background: #fdf3e1; color: var(--aa-amber); }
.aa-dialog-icon.is-danger { background: #fef4f3; color: var(--aa-red); }
.aa-field { display: grid; gap: 6px; }
.aa-field > label { display: block; margin: 0; color: var(--aa-ink); font-size: .84rem; font-weight: 600; }
.aa-field input { width: 100%; height: 42px; box-sizing: border-box; padding: 0 12px; border: 1px solid #cfdbe7; border-radius: 9px; background: #fff; color: var(--aa-ink); font: inherit; font-size: .9rem; }
.aa-field.has-error input { border-color: var(--aa-red); }
.aa-optional { margin-left: 4px; color: var(--aa-muted); font-size: .74rem; font-weight: 500; }
.aa-err { margin: 0; color: var(--aa-red); font-size: .8rem; font-weight: 550; }
.aa-hint { margin: 0; color: var(--aa-muted); font-size: .8rem; line-height: 1.5; }
.aa-password { position: relative; }
.aa-password input { padding-right: 48px; }
.aa-password-toggle { position: absolute; top: 3px; right: 3px; }
.aa-check { display: flex; align-items: flex-start; gap: 10px; color: var(--aa-text); font-size: .86rem; cursor: pointer; }
.aa-check input { width: 17px; height: 17px; flex: none; margin: 1px 0 0; accent-color: var(--aa-green); }
.aa-facts { display: grid; gap: 0; margin: 0; border: 1px solid var(--aa-line); border-radius: 10px; }
.aa-facts > div { display: flex; justify-content: space-between; gap: 16px; padding: 9px 12px; border-bottom: 1px solid var(--aa-line-soft); font-size: .86rem; }
.aa-facts > div:last-child { border-bottom: 0; }
.aa-facts dt { flex: none; color: var(--aa-muted); }
.aa-facts dd { margin: 0; color: var(--aa-ink); font-weight: 600; text-align: right; overflow-wrap: anywhere; }
.aa-secret { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px; border: 1px dashed #9fd3bf; border-radius: 10px; background: #f4fbf8; }
.aa-secret-label { flex-basis: 100%; color: var(--aa-muted); font-size: .76rem; font-weight: 650; }
.aa-secret code { flex: 1; min-width: 0; color: var(--aa-ink); font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 1.05rem; font-weight: 600; letter-spacing: .04em; overflow-wrap: anywhere; }
.aa-profile { display: grid; max-height: 50vh; gap: 0; margin: 0; overflow-y: auto; }
.aa-profile > div { display: flex; justify-content: space-between; gap: 16px; padding: 8px 0; border-bottom: 1px solid #e6ecf1; font-size: .88rem; }
.aa-profile dt { flex: none; color: #5f7286; }
.aa-profile dd { margin: 0; text-align: right; overflow-wrap: anywhere; }
.aa-profile-docs { display: flex; flex-wrap: wrap; gap: 8px; }
.aa-dialog-person { display: flex; align-items: center; gap: 12px; padding: 12px; border: 1px solid var(--aa-line); border-radius: 10px; background: #f8fafc; }
.aa-dialog-person div { display: grid; min-width: 0; gap: 2px; }
.aa-dialog-person strong { color: var(--aa-ink); font-size: .92rem; }
.aa-dialog-person span:not(.aa-avatar) { overflow: hidden; color: var(--aa-muted); font-size: .82rem; text-overflow: ellipsis; white-space: nowrap; }
.aa-delete-list { display: grid; max-height: 200px; gap: 0; margin: 0; padding: 0; overflow-y: auto; border: 1px solid var(--aa-line); border-radius: 10px; list-style: none; }
.aa-delete-list li { display: grid; gap: 2px; padding: 9px 12px; border-bottom: 1px solid var(--aa-line-soft); font-size: .86rem; }
.aa-delete-list li:last-child { border-bottom: 0; }
.aa-delete-list span { color: var(--aa-muted); font-size: .8rem; }
.aa-consequences { display: grid; gap: 6px; margin: 0; padding-left: 20px; font-size: .88rem; line-height: 1.45; list-style: disc; }
.aa-strong-note { color: var(--aa-red); font-weight: 650; }
.aa-callout { display: flex; align-items: flex-start; gap: 8px; margin: 0; padding: 10px 12px; border: 1px solid #f1d8a8; border-radius: 9px; background: #fffaf0; color: var(--aa-amber); font-size: .84rem; font-weight: 550; }
.aa-callout svg { flex: none; margin-top: 2px; }
.aa-form-error { display: flex; align-items: flex-start; gap: 8px; margin: 0; padding: 10px 12px; border: 1px solid #f5c2bd; border-radius: 9px; background: #fef4f3; color: var(--aa-red); font-size: .84rem; font-weight: 550; }
.aa-form-error svg { flex: none; margin-top: 2px; }
.aa-dialog-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 10px; margin-top: 4px; }

.sr-only { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }

@media (max-width: 640px) {
  .aa-page { padding-top: 18px; }
  .aa-head { flex-direction: column; align-items: stretch; }
  .aa-stats div { flex: 1; min-width: 0; }
  .aa-toolbar { padding: 12px; }
  .aa-toolbar > .aa-btn--primary { flex-basis: 100%; margin-right: 0; }
  .aa-filters { flex-direction: column; }
  .aa-select { flex-basis: auto; }
  .aa-dialog-actions { flex-direction: column-reverse; }
  .aa-dialog-actions .aa-btn { width: 100%; min-height: 44px; }
}
@media (prefers-reduced-motion: reduce) {
  .aa-skeleton, .aa-spinner { animation: none; }
  .aa-table tbody tr, .aa-fade-enter-active, .aa-fade-leave-active { transition: none; }
}
</style>
