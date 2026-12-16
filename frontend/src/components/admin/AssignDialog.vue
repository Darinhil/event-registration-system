<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import api from '../../services/api'
import AppIcon from '../AppIcon.vue'
import { AUTHORITIES, authorityHint, authorityLabel } from '../../utils/authorities'

// Admin Accounts → Assign: a person's position and what they may sign in each team (OrganisationController::assign).
const props = defineProps({
  account: { type: Object, required: true },
  organisation: { type: Object, required: true },
})
const emit = defineEmits(['close', 'saved'])

const dialogEl = ref(null)
const positions = computed(() => props.organisation.positions.filter((position) => !position.archived || position.id === props.account.position?.id))
const teams = computed(() => props.organisation.teams.filter((team) => !team.archived || props.account.teams?.some((own) => own.id === team.id)))
const form = reactive({
  positionId: props.account.position?.id ?? '',
  rows: (props.account.teams || []).map((team) => ({ key: team.id, teamId: team.id, authorities: [...team.authorities] })),
})
let nextKey = -1
const usedTeams = computed(() => new Set(form.rows.map((row) => Number(row.teamId)).filter(Boolean)))
const teamChoices = (row) => teams.value.filter((team) => team.id === Number(row.teamId) || !usedTeams.value.has(team.id))
const canAddRow = computed(() => form.rows.length < teams.value.length)
const addRow = () => {
  const key = nextKey--
  form.rows.push({ key, teamId: '', authorities: [] })
  nextTick(() => document.getElementById(`as-team-${key}`)?.focus())
}
const removeRow = (index) => form.rows.splice(index, 1)
const toggle = (row, authority) => {
  row.authorities = row.authorities.includes(authority)
    ? row.authorities.filter((item) => item !== authority)
    : AUTHORITIES.filter((item) => item === authority || row.authorities.includes(item))
}

const error = ref('')
const rowErrors = ref({})
const saving = ref(false)
const save = async () => {
  if (saving.value) return
  error.value = ''
  rowErrors.value = {}
  form.rows.forEach((row, index) => {
    if (!row.teamId) rowErrors.value[index] = 'Choose a team, or remove this row.'
    else if (!row.authorities.length) rowErrors.value[index] = 'Tick at least one authority, or remove this row.'
  })
  if (Object.keys(rowErrors.value).length) return
  saving.value = true
  try {
    const { data } = await api.put(`/admin/admin-accounts/${props.account.id}/assignment`, {
      position_id: form.positionId || null,
      teams: form.rows.map((row) => ({ team_id: Number(row.teamId), authorities: row.authorities })),
    })
    emit('saved', data.data)
  } catch (e) {
    const errors = e.response?.data?.errors || {}
    Object.entries(errors).forEach(([key, messages]) => {
      const match = key.match(/^teams\.(\d+)\./)
      if (match) rowErrors.value[Number(match[1])] = messages[0]
    })
    error.value = errors.position_id?.[0] || (!Object.keys(rowErrors.value).length && (e.response?.data?.message || 'The assignment couldn’t be saved. Please try again.')) || ''
  } finally {
    saving.value = false
  }
}

onMounted(() => { dialogEl.value?.showModal(); nextTick(() => document.getElementById('as-position')?.focus()) })
</script>

<template>
  <dialog ref="dialogEl" class="as" aria-labelledby="as-title" @close="emit('close')" @cancel.prevent="emit('close')">
    <form class="as-body" @submit.prevent="save">
      <header class="as-head">
        <h2 id="as-title">Assign {{ account.name }}</h2>
        <p>Their job title, and what they may sign in each team’s approvals.</p>
      </header>

      <label class="as-field" for="as-position">
        <span>Position</span>
        <select id="as-position" v-model="form.positionId">
          <option value="">No position yet</option>
          <option v-for="position in positions" :key="position.id" :value="position.id">{{ position.name }}</option>
        </select>
      </label>

      <fieldset class="as-teams">
        <legend>Teams and authority</legend>
        <p class="as-hint">A different person signs each step of one voucher or budget, so someone can hold several authorities in a team without signing the same document twice.</p>
        <p v-if="!form.rows.length" class="as-empty">Not in any team yet. They can’t send or sign vouchers and budgets until they are.</p>
        <div v-for="(row, index) in form.rows" :key="row.key" class="as-row" :class="{ 'is-invalid': rowErrors[index] }">
          <div class="as-row__top">
            <label class="sr-only" :for="`as-team-${row.key}`">Team</label>
            <select :id="`as-team-${row.key}`" v-model="row.teamId">
              <option value="" disabled>Choose a team</option>
              <option v-for="team in teamChoices(row)" :key="team.id" :value="team.id">{{ team.name }}{{ team.archived ? ' (archived)' : '' }}</option>
            </select>
            <button type="button" class="as-remove" :aria-label="`Remove this team`" @click="removeRow(index)"><AppIcon name="trash" :size="15" /></button>
          </div>
          <div class="as-checks" role="group" :aria-label="`Authorities in ${teams.find((team) => team.id === Number(row.teamId))?.name || 'this team'}`">
            <label v-for="authority in AUTHORITIES" :key="authority" class="as-check" :class="{ 'is-on': row.authorities.includes(authority) }" :title="authorityHint(authority)">
              <input type="checkbox" :checked="row.authorities.includes(authority)" @change="toggle(row, authority)" />{{ authorityLabel(authority) }}
            </label>
          </div>
          <p v-if="rowErrors[index]" class="as-error" role="alert">{{ rowErrors[index] }}</p>
        </div>
        <button v-if="canAddRow" type="button" class="as-add" @click="addRow"><AppIcon name="plus" :size="15" />{{ form.rows.length ? 'Add another team' : 'Add a team' }}</button>
      </fieldset>

      <p v-if="error" class="as-error as-error--form" role="alert">{{ error }}</p>
      <footer class="as-foot">
        <button type="button" class="as-btn" :disabled="saving" @click="emit('close')">Cancel</button>
        <button type="submit" class="as-btn as-btn--primary" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
      </footer>
    </form>
  </dialog>
</template>

<style scoped>
.as { width: min(560px, calc(100vw - 24px)); max-height: calc(100dvh - 24px); padding: 0; border: 0; border-radius: 18px; color: #33475b; box-shadow: 0 24px 60px rgba(15, 28, 46, .25); }
.as::backdrop { background: rgba(15, 28, 46, .45); }
.as-body { display: grid; gap: 16px; padding: 22px; }
.as-head h2 { margin: 0; color: #0f1c2e; font-size: 1.2rem; }
.as-head p { margin: 4px 0 0; color: #5f7286; font-size: .9rem; }
.as-field { display: grid; gap: 6px; }
.as-field span, .as-teams legend { color: #0f1c2e; font-size: .88rem; font-weight: 700; }
.as select { width: 100%; height: 40px; padding: 0 10px; border: 1px solid #cfd9e3; border-radius: 10px; background: #fff; color: #0f1c2e; font: inherit; font-size: .9rem; }
.as select:focus { border-color: #0b7f62; outline: 3px solid rgba(11, 127, 98, .15); }
.as-teams { display: grid; gap: 10px; margin: 0; padding: 0; border: 0; }
.as-hint, .as-empty { margin: 0; color: #5f7286; font-size: .82rem; line-height: 1.45; }
.as-empty { padding: 10px 12px; border: 1px dashed #cfd9e3; border-radius: 10px; }
.as-row { display: grid; gap: 8px; padding: 12px; border: 1px solid #e3e9f0; border-radius: 12px; background: #fbfcfd; }
.as-row.is-invalid { border-color: #f3c1bb; background: #fef6f5; }
.as-row__top { display: flex; gap: 8px; }
.as-remove { display: grid; flex: none; width: 40px; height: 40px; place-items: center; border: 1px solid #f5d2d7; border-radius: 10px; background: #fff7f8; color: #b42318; }
.as-checks { display: flex; flex-wrap: wrap; gap: 6px; }
.as-check { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border: 1px solid #d5dfe8; border-radius: 999px; background: #fff; color: #33475b; font-size: .84rem; font-weight: 600; cursor: pointer; }
.as-check input { width: 15px; height: 15px; margin: 0; accent-color: #0b7f62; }
.as-check.is-on { border-color: #0b7f62; background: #e8f5f0; color: #086a51; }
.as-check:focus-within { outline: 2px solid #0b7f62; outline-offset: 2px; }
.as-error { margin: 0; color: #b42318; font-size: .82rem; }
.as-error--form { padding: 10px 12px; border-radius: 10px; background: #fef6f5; }
.as-add { display: inline-flex; align-items: center; justify-self: start; gap: 6px; padding: 8px 12px; border: 1px dashed #9fc9b9; border-radius: 10px; background: #fff; color: #086a51; font-size: .86rem; font-weight: 700; }
.as-foot { display: flex; justify-content: flex-end; gap: 8px; }
.as-btn { height: 40px; padding: 0 18px; border: 1px solid #cfd9e3; border-radius: 10px; background: #fff; color: #0f1c2e; font-size: .9rem; font-weight: 700; }
.as-btn--primary { border-color: #0b7f62; background: #0b7f62; color: #fff; }
.as button:focus-visible { outline: 2px solid #0b7f62; outline-offset: 2px; }
@media (max-width: 480px) { .as-body { padding: 16px; } .as-foot .as-btn { flex: 1; } }
</style>
