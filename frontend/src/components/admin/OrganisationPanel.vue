<script setup>
import { computed, nextTick, ref } from 'vue'
import api from '../../services/api'
import AppIcon from '../AppIcon.vue'
import { AUTHORITIES, authorityLabel } from '../../utils/authorities'

// Admin Accounts → "Teams & approvals" and "Positions" (OrganisationController). People are put in
// teams with the Assign button on the Accounts tab; here each team's approval chain is shown.
const props = defineProps({
  tab: { type: String, required: true }, // 'teams' | 'positions'
  organisation: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const emit = defineEmits(['changed', 'notify', 'assign'])

const kind = computed(() => (props.tab === 'teams' ? 'team' : 'position'))
const items = computed(() => (props.tab === 'teams' ? props.organisation?.teams : props.organisation?.positions) || [])
const showArchived = ref(false)
const visible = computed(() => items.value.filter((item) => showArchived.value || !item.archived))
const archivedCount = computed(() => items.value.filter((item) => item.archived).length)
// Teams missing a step can't finish a voucher or budget without a Master Admin stepping in.
const missingSteps = (team) => AUTHORITIES.filter((step) => !team.chain?.[step]?.length)
const incomplete = computed(() => (props.tab === 'teams' ? visible.value.filter((team) => !team.archived && missingSteps(team).length) : []))

const newName = ref('')
const adding = ref(false)
const addError = ref('')
const add = async () => {
  const name = newName.value.trim()
  if (!name || adding.value) return
  adding.value = true
  addError.value = ''
  try {
    await api.post(`/admin/${kind.value}s`, { name })
    newName.value = ''
    emit('notify', 'success', `${name} was added.`)
    emit('changed')
  } catch (e) {
    addError.value = e.response?.data?.errors?.name?.[0] || e.response?.data?.message || `The ${kind.value} couldn’t be added. Please try again.`
  } finally {
    adding.value = false
  }
}

const editingId = ref(null)
const editName = ref('')
const busyId = ref(null)
const startRename = (item) => {
  editingId.value = item.id
  editName.value = item.name
  nextTick(() => document.getElementById(`og-rename-${item.id}`)?.focus())
}
const save = async (item, changes, message) => {
  if (busyId.value) return
  busyId.value = item.id
  try {
    await api.put(`/admin/${kind.value}s/${item.id}`, changes)
    editingId.value = null
    emit('notify', 'success', message)
    emit('changed')
  } catch (e) {
    emit('notify', 'error', e.response?.data?.errors?.name?.[0] || e.response?.data?.message || 'That change couldn’t be saved. Please try again.')
  } finally {
    busyId.value = null
  }
}
const rename = (item) => {
  const name = editName.value.trim()
  if (!name || name === item.name) { editingId.value = null; return }
  save(item, { name }, `${item.name} is now called ${name}.`)
}
const toggleArchive = (item) => save(item, { archived: !item.archived }, item.archived ? `${item.name} is back in use.` : `${item.name} was archived. Past records keep it.`)
const confirmingDelete = ref(null)
const remove = async (item) => {
  if (busyId.value) return
  busyId.value = item.id
  try {
    await api.delete(`/admin/${kind.value}s/${item.id}`)
    confirmingDelete.value = null
    emit('notify', 'success', `${item.name} was deleted.`)
    emit('changed')
  } catch (e) {
    confirmingDelete.value = null
    emit('notify', 'error', e.response?.data?.message || 'It couldn’t be deleted. Please try again.')
  } finally {
    busyId.value = null
  }
}
const memberCount = (team) => team.members?.length || 0
</script>

<template>
  <section class="og" :aria-label="tab === 'teams' ? 'Teams and approvals' : 'Positions'">
    <header class="og-intro">
      <div v-if="tab === 'teams'">
        <h2>Teams and their approval chains</h2>
        <p>Every voucher and budget belongs to a team. The team’s people sign it in this order, and <strong>a different person signs each step</strong>. To put someone in a team, use <strong>Assign</strong> on the Accounts tab.</p>
        <ol class="og-flow" aria-label="Approval order">
          <li v-for="(step, index) in AUTHORITIES" :key="step"><span>{{ index + 1 }}</span>{{ authorityLabel(step) }}</li>
        </ol>
      </div>
      <div v-else>
        <h2>Positions</h2>
        <p>The job titles staff can have. Each person has one, set with <strong>Assign</strong> on the Accounts tab.</p>
      </div>
      <form class="og-add" @submit.prevent="add">
        <label :for="`og-new-${kind}`" class="sr-only">New {{ kind }} name</label>
        <input :id="`og-new-${kind}`" v-model="newName" type="text" maxlength="80" :placeholder="tab === 'teams' ? 'New team, e.g. WASH' : 'New position, e.g. Driver'" @input="addError = ''" />
        <button type="submit" class="og-btn og-btn--primary" :disabled="!newName.trim() || adding"><AppIcon name="plus" :size="16" />{{ adding ? 'Adding…' : `Add ${kind}` }}</button>
        <p v-if="addError" class="og-error" role="alert">{{ addError }}</p>
      </form>
    </header>

    <div v-if="loading && !organisation" class="og-state" aria-busy="true">Loading…</div>
    <div v-else-if="error" class="og-state og-state--error" role="alert"><AppIcon name="alert-circle" :size="20" />{{ error }}<button type="button" class="og-btn" @click="emit('changed')">Try again</button></div>

    <template v-else>
      <p v-if="incomplete.length" class="og-warning" role="status">
        <AppIcon name="alert-circle" :size="17" />
        <span><strong>{{ incomplete.length }} {{ incomplete.length === 1 ? 'team has' : 'teams have' }} an empty step.</strong> Their vouchers and budgets stop at that step until someone is assigned (or a Master Admin signs it).</span>
      </p>

      <!-- Teams: one card per team with its chain -->
      <ul v-if="tab === 'teams'" class="og-teams">
        <li v-for="team in visible" :key="team.id" class="og-team" :class="{ 'is-archived': team.archived }">
          <div class="og-team__head">
            <form v-if="editingId === team.id" class="og-rename" @submit.prevent="rename(team)">
              <label :for="`og-rename-${team.id}`" class="sr-only">Team name</label>
              <input :id="`og-rename-${team.id}`" v-model="editName" type="text" maxlength="80" @keydown.esc="editingId = null" />
              <button type="submit" class="og-btn og-btn--primary og-btn--sm" :disabled="busyId === team.id">Save</button>
              <button type="button" class="og-btn og-btn--sm" @click="editingId = null">Cancel</button>
            </form>
            <h3 v-else>{{ team.name }}<span v-if="team.archived" class="og-tag">Archived</span></h3>
            <span class="og-team__count">{{ memberCount(team) }} {{ memberCount(team) === 1 ? 'person' : 'people' }}</span>
            <div v-if="editingId !== team.id" class="og-team__actions">
              <button type="button" class="og-link" @click="startRename(team)">Rename</button>
              <button type="button" class="og-link" :disabled="busyId === team.id" @click="toggleArchive(team)">{{ team.archived ? 'Unarchive' : 'Archive' }}</button>
              <template v-if="!memberCount(team)">
                <button v-if="confirmingDelete !== team.id" type="button" class="og-link og-link--danger" @click="confirmingDelete = team.id">Delete</button>
                <span v-else class="og-confirm">Delete {{ team.name }}? <button type="button" class="og-link og-link--danger" :disabled="busyId === team.id" @click="remove(team)">Yes, delete</button><button type="button" class="og-link" @click="confirmingDelete = null">No</button></span>
              </template>
            </div>
          </div>
          <ol class="og-chain" :aria-label="`${team.name} approval chain`">
            <li v-for="step in AUTHORITIES" :key="step" :class="{ 'is-empty': !team.chain?.[step]?.length }">
              <span class="og-chain__step">{{ authorityLabel(step) }}</span>
              <span v-if="team.chain?.[step]?.length" class="og-chain__names">
                <button v-for="person in team.chain[step]" :key="person.id" type="button" class="og-person" :title="`Assign ${person.name}`" @click="emit('assign', person.id)">{{ person.name }}</button>
              </span>
              <span v-else class="og-chain__nobody">Nobody yet</span>
            </li>
          </ol>
        </li>
      </ul>

      <!-- Positions -->
      <table v-else class="og-table">
        <caption class="sr-only">Positions</caption>
        <thead><tr><th>Position</th><th>People</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="position in visible" :key="position.id" :class="{ 'is-archived': position.archived }">
            <td>
              <form v-if="editingId === position.id" class="og-rename" @submit.prevent="rename(position)">
                <label :for="`og-rename-${position.id}`" class="sr-only">Position name</label>
                <input :id="`og-rename-${position.id}`" v-model="editName" type="text" maxlength="80" @keydown.esc="editingId = null" />
                <button type="submit" class="og-btn og-btn--primary og-btn--sm" :disabled="busyId === position.id">Save</button>
                <button type="button" class="og-btn og-btn--sm" @click="editingId = null">Cancel</button>
              </form>
              <strong v-else>{{ position.name }}<span v-if="position.archived" class="og-tag">Archived</span></strong>
            </td>
            <td>{{ position.users_count }}</td>
            <td class="og-table__actions">
              <template v-if="editingId !== position.id">
                <button type="button" class="og-link" @click="startRename(position)">Rename</button>
                <button type="button" class="og-link" :disabled="busyId === position.id" @click="toggleArchive(position)">{{ position.archived ? 'Unarchive' : 'Archive' }}</button>
                <template v-if="!position.users_count">
                  <button v-if="confirmingDelete !== position.id" type="button" class="og-link og-link--danger" @click="confirmingDelete = position.id">Delete</button>
                  <span v-else class="og-confirm">Delete? <button type="button" class="og-link og-link--danger" :disabled="busyId === position.id" @click="remove(position)">Yes</button><button type="button" class="og-link" @click="confirmingDelete = null">No</button></span>
                </template>
              </template>
            </td>
          </tr>
        </tbody>
      </table>

      <label v-if="archivedCount" class="og-show-archived"><input v-model="showArchived" type="checkbox" />Show archived ({{ archivedCount }})</label>
    </template>
  </section>
</template>

<style scoped>
.og { --og-ink: #0f1c2e; --og-text: #33475b; --og-muted: #5f7286; --og-line: #e3e9f0; --og-green: #0b7f62; --og-green-soft: #e8f5f0; --og-red: #b42318; --og-amber: #8a5a06; display: grid; gap: 16px; padding: 18px; color: var(--og-text); }
.og-intro { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 14px; }
.og-intro > div { flex: 1 1 420px; min-width: 0; }
.og-intro h2 { margin: 0 0 4px; color: var(--og-ink); font-size: 1.1rem; }
.og-intro p { margin: 0; max-width: 720px; font-size: .9rem; line-height: 1.5; }
.og-flow { display: flex; flex-wrap: wrap; gap: 6px; margin: 10px 0 0; padding: 0; list-style: none; }
.og-flow li { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px 4px 4px; border-radius: 999px; background: var(--og-green-soft); color: var(--og-green); font-size: .8rem; font-weight: 700; }
.og-flow li span { display: grid; width: 20px; height: 20px; place-items: center; border-radius: 50%; background: var(--og-green); color: #fff; font-size: .72rem; }
.og-add { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-start; }
.og-add input, .og-rename input { min-width: 0; height: 38px; padding: 0 12px; border: 1px solid #cfd9e3; border-radius: 10px; font: inherit; font-size: .9rem; }
.og-add input { width: 230px; max-width: 100%; }
.og-add input:focus, .og-rename input:focus { border-color: var(--og-green); outline: 3px solid rgba(11, 127, 98, .15); }
.og-error { flex-basis: 100%; margin: 0; color: var(--og-red); font-size: .82rem; }
.og-btn { display: inline-flex; align-items: center; gap: 6px; height: 38px; padding: 0 14px; border: 1px solid #cfd9e3; border-radius: 10px; background: #fff; color: var(--og-ink); font-size: .88rem; font-weight: 700; }
.og-btn--primary { border-color: var(--og-green); background: var(--og-green); color: #fff; }
.og-btn--sm { height: 32px; padding: 0 10px; font-size: .82rem; }
.og-link { padding: 4px 6px; border: 0; background: none; color: var(--og-green); font-size: .82rem; font-weight: 700; }
.og-link:hover:not(:disabled) { text-decoration: underline; }
.og-link--danger { color: var(--og-red); }
.og-confirm { display: inline-flex; align-items: center; gap: 2px; color: var(--og-ink); font-size: .82rem; }
.og-tag { margin-left: 8px; padding: 1px 8px; border-radius: 999px; background: #f0f4f7; color: var(--og-muted); font-size: .7rem; font-weight: 700; vertical-align: middle; }
.og-state { display: flex; align-items: center; gap: 10px; padding: 24px; color: var(--og-muted); }
.og-state--error { color: var(--og-red); }
.og-warning { display: flex; align-items: flex-start; gap: 8px; margin: 0; padding: 10px 12px; border: 1px solid #f3d9a6; border-radius: 10px; background: #fff8eb; color: #6b4a10; font-size: .86rem; }
.og-warning svg { flex: none; margin-top: 1px; }
.og-teams { display: grid; gap: 12px; margin: 0; padding: 0; list-style: none; }
.og-team { padding: 14px; border: 1px solid var(--og-line); border-radius: 14px; background: #fff; }
.og-team.is-archived { background: #f8fafb; opacity: .8; }
.og-team__head { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; margin-bottom: 10px; }
.og-team__head h3 { margin: 0; color: var(--og-ink); font-size: 1rem; }
.og-team__count { color: var(--og-muted); font-size: .8rem; }
.og-team__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 2px; margin-left: auto; }
.og-rename { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.og-chain { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; margin: 0; padding: 0; list-style: none; counter-reset: step; }
.og-chain li { position: relative; display: grid; align-content: start; gap: 6px; min-width: 0; padding: 10px; border: 1px solid #d6eee5; border-radius: 10px; background: #f6fbf9; }
.og-chain li:not(:last-child)::after { position: absolute; top: 14px; right: -8px; z-index: 1; color: #9fb3c4; font-size: .8rem; content: "→"; transform: translateX(50%); }
.og-chain li.is-empty { border-color: #f3d9a6; background: #fffaf0; }
.og-chain__step { color: var(--og-green); font-size: .72rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
.og-chain li.is-empty .og-chain__step { color: var(--og-amber); }
.og-chain__names { display: flex; flex-wrap: wrap; gap: 4px; }
.og-person { max-width: 100%; overflow: hidden; padding: 2px 8px; border: 1px solid #cfe6dc; border-radius: 999px; background: #fff; color: var(--og-ink); font-size: .78rem; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
.og-person:hover { border-color: var(--og-green); }
.og-chain__nobody { color: var(--og-amber); font-size: .8rem; font-style: italic; }
.og-table { width: 100%; border-collapse: collapse; font-size: .9rem; }
.og-table th { padding: 8px 10px; border-bottom: 1px solid var(--og-line); color: var(--og-muted); font-size: .76rem; text-align: left; text-transform: uppercase; }
.og-table td { padding: 10px; border-bottom: 1px solid #eef2f6; }
.og-table tr.is-archived td { color: var(--og-muted); }
.og-table__actions { text-align: right; white-space: nowrap; }
.og-show-archived { display: inline-flex; align-items: center; gap: 8px; color: var(--og-muted); font-size: .86rem; }
.og button:focus-visible { outline: 2px solid var(--og-green); outline-offset: 2px; }
@media (max-width: 860px) {
  .og-chain { grid-template-columns: 1fr; }
  .og-chain li:not(:last-child)::after { top: auto; right: auto; bottom: -8px; left: 18px; content: "↓"; transform: translateY(50%); }
  .og-chain li { grid-template-columns: 90px 1fr; align-items: center; }
}
@media (max-width: 600px) { .og { padding: 14px; } .og-table__actions { white-space: normal; } }
</style>
