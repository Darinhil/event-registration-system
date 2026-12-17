<script setup>
import { computed, reactive } from 'vue'
import AppIcon from '../AppIcon.vue'
import RequestFormParts from './RequestFormParts.vue'
import RequestSubmitted from './RequestSubmitted.vue'
import { useStaffRequestForm } from '../../utils/staffRequestForm'
import lleeLogo from '../../assets/LLEE_Cambodia_Inverse_L.png'

const blankDsaRow = () => ({ date: '', description: '', rate: '', deducted: '', remarks: '' })
const blankTransportRow = () => ({ date: '', description: '', amount: '', remarks: '' })
const blank = () => ({
  traveler_name: '', position: '', place_of_activity: '', purpose: '', remarks: '',
  dsa_rows: Array.from({ length: 8 }, blankDsaRow),
  transport_rows: Array.from({ length: 5 }, blankTransportRow),
})
const form = reactive(blank())
const request = useStaffRequestForm('dsa_claim')
const { approvers, approverId, attachment, saving, saved, formError, errors, formEl } = request

const money = (value) => (value ? value.toFixed(2) : '-')
const rowTotal = (row) => (Number(row.rate) || 0) - (Number(row.deducted) || 0)
const dsaTotal = computed(() => form.dsa_rows.reduce((sum, row) => sum + rowTotal(row), 0))
const transportTotal = computed(() => form.transport_rows.reduce((sum, row) => sum + (Number(row.amount) || 0), 0))
const filledRows = (rows) => rows.filter((row) => Object.values(row).some((value) => String(value).trim() !== ''))
// The server reports row problems per cell (dsa_rows.0.rate); show them under the tables.
const rowsError = computed(() => errors.rows || Object.entries(errors).find(([key]) => /^(dsa|transport)_rows/.test(key))?.[1] || '')
const badNumber = (value) => value !== '' && (!Number.isFinite(Number(value)) || Number(value) < 0)

const validate = () => {
  const found = {}
  if (!form.traveler_name.trim()) found.traveler_name = 'Enter the traveler’s name.'
  if (!form.position.trim()) found.position = 'Enter the traveler’s position.'
  if (!form.place_of_activity.trim()) found.place_of_activity = 'Enter the place of activity.'
  if (!form.purpose.trim()) found.purpose = 'Describe the purpose of the mission.'
  const dsa = filledRows(form.dsa_rows)
  const transport = filledRows(form.transport_rows)
  if (!dsa.length && !transport.length) found.rows = 'Fill in at least one DSA or transportation row.'
  else if (dsa.some((row) => !row.date.trim() || !row.description.trim() || row.rate === '') || transport.some((row) => !row.date.trim() || !row.description.trim() || row.amount === '')) found.rows = 'Each row you use needs a date, a description and an amount.'
  else if (dsa.some((row) => badNumber(row.rate) || badNumber(row.deducted)) || transport.some((row) => badNumber(row.amount))) found.rows = 'Amounts must be numbers of 0 or more.'
  else if (dsa.some((row) => rowTotal(row) < 0)) found.rows = 'A deducted amount can’t be more than the standard rate.'
  if (!approverId.value) found.approver_id = 'Choose who should approve this request.'
  Object.keys(errors).forEach((key) => delete errors[key])
  Object.assign(errors, found)
  return !Object.keys(found).length
}
const submit = () => {
  if (!validate()) return request.focusFirstError()
  const trim = (row) => Object.fromEntries(Object.entries(row).map(([key, value]) => [key, typeof value === 'string' ? value.trim() : value]))
  request.submit({
    traveler_name: form.traveler_name.trim(),
    position: form.position.trim(),
    place_of_activity: form.place_of_activity.trim(),
    purpose: form.purpose.trim(),
    remarks: form.remarks.trim(),
    dsa_rows: filledRows(form.dsa_rows).map((row) => ({ ...trim(row), deducted: row.deducted === '' ? 0 : row.deducted })),
    transport_rows: filledRows(form.transport_rows).map(trim),
  })
}
const startAnother = () => { Object.assign(form, blank()); request.reset() }
const printForm = () => {
  const pageTitle = document.title
  document.title = ''
  window.print()
  document.title = pageTitle
}
</script>

<template>
  <div class="lv claim-form-page">
    <div class="claim-page-heading">
      <h1 class="claim-page-title">DSA Claim</h1>
      <button type="button" class="claim-print-btn" @click="printForm"><AppIcon name="printer" :size="18" />Print</button>
    </div>
    <div class="claim-sheet">
      <header class="claim-header">
        <div class="claim-brand">
          <img class="claim-brand__logo" :src="lleeLogo" alt="Live & Learn Cambodia logo" />
        </div>
        <div class="claim-title-block">
          <div class="claim-title-block__kh">ប្រាក់ឧបត្ថម្ភបេសកកម្ម</div>
          <h1 class="claim-title">MISSION/TRAVEL CLAIM</h1>
        </div>
      </header>

      <RequestSubmitted v-if="saved" :request="saved" @again="startAnother" />
      <form v-else ref="formEl" class="rq-form claim-form" novalidate @submit.prevent="submit">
        <p v-if="formError" class="lv-alert" role="alert"><AppIcon name="alert-circle" :size="18" />{{ formError }}</p>

        <div class="form-grid form-grid--two">
          <div class="field-block">
            <label for="dsa-traveler-name">Name of traveler <span class="lv-req" aria-hidden="true">*</span></label>
            <input id="dsa-traveler-name" v-model="form.traveler_name" type="text" :aria-invalid="errors.traveler_name ? 'true' : undefined" />
            <p v-if="errors.traveler_name" class="lv-error"><AppIcon name="alert-circle" :size="14" />{{ errors.traveler_name }}</p>
          </div>

          <div class="field-block">
            <label for="dsa-position">Position <span class="lv-req" aria-hidden="true">*</span></label>
            <input id="dsa-position" v-model="form.position" type="text" :aria-invalid="errors.position ? 'true' : undefined" />
            <p v-if="errors.position" class="lv-error"><AppIcon name="alert-circle" :size="14" />{{ errors.position }}</p>
          </div>
        </div>

        <div class="field-block field-block--full field-block--single">
          <label for="dsa-place">Place of activity <span class="lv-req" aria-hidden="true">*</span></label>
          <input id="dsa-place" v-model="form.place_of_activity" type="text" :aria-invalid="errors.place_of_activity ? 'true' : undefined" />
          <p v-if="errors.place_of_activity" class="lv-error"><AppIcon name="alert-circle" :size="14" />{{ errors.place_of_activity }}</p>
        </div>

        <div class="field-block field-block--full field-block--single">
          <label for="dsa-purpose">Purpose of mission <span class="lv-req" aria-hidden="true">*</span></label>
          <textarea id="dsa-purpose" v-model="form.purpose" rows="2" :aria-invalid="errors.purpose ? 'true' : undefined"></textarea>
          <p v-if="errors.purpose" class="lv-error"><AppIcon name="alert-circle" :size="14" />{{ errors.purpose }}</p>
        </div>

        <div class="section-title">DSA claim (in USD)</div>
        <div class="rate-note">
          <p>1. National Mission: <strong>39.00 USD</strong></p>
          <p>2. Local Mission (2.1. Sub National Governance: <strong>30.00 USD</strong> and 2.2. Staff and Participants include commune and village authorities: <strong>28.00 USD</strong>)</p>
        </div>

        <div class="detail-grid detail-grid--dsa" aria-label="DSA claim detail fields">
          <div class="detail-head">
            <span>Date<br />(DD-MMM-YY)</span>
            <span>Description<br />(Activity and Location)</span>
            <span>Standard<br />rate</span>
            <span>Deducted<br />amount</span>
            <span>Total<br />amount</span>
            <span>Remarks</span>
          </div>

          <div v-for="(row, index) in form.dsa_rows" :key="index" class="detail-row">
            <input v-model="row.date" type="text" maxlength="20" :placeholder="index === 0 ? 'DD-MMM-YY' : ''" :aria-label="`DSA row ${index + 1} date`" />
            <input v-model="row.description" type="text" maxlength="300" :aria-label="`DSA row ${index + 1} description`" />
            <input v-model="row.rate" type="number" min="0" step="0.01" :aria-label="`DSA row ${index + 1} standard rate`" />
            <input v-model="row.deducted" type="number" min="0" step="0.01" :aria-label="`DSA row ${index + 1} deducted amount`" />
            <input :value="money(rowTotal(row))" type="text" readonly tabindex="-1" :aria-label="`DSA row ${index + 1} total`" />
            <input v-model="row.remarks" type="text" maxlength="300" :aria-label="`DSA row ${index + 1} remarks`" />
          </div>

          <div class="detail-row detail-row--total">
            <div class="detail-total-label">TOTAL</div>
            <div></div>
            <div></div>
            <div></div>
            <input :value="money(dsaTotal)" type="text" readonly tabindex="-1" aria-label="DSA total" />
            <div></div>
          </div>
        </div>

        <div class="section-title">Transportation Claim (in USD)</div>

        <div class="detail-grid detail-grid--transport" aria-label="Transportation claim detail fields">
          <div class="detail-head">
            <span>Date<br />(DD-MMM-YY)</span>
            <span>Description<br />(Type of expense, origin, destination)</span>
            <span>Total amount</span>
            <span>Remarks</span>
          </div>

          <div v-for="(row, index) in form.transport_rows" :key="index" class="detail-row">
            <input v-model="row.date" type="text" maxlength="20" :placeholder="index === 0 ? 'DD-MMM-YY' : ''" :aria-label="`Transportation row ${index + 1} date`" />
            <input v-model="row.description" type="text" maxlength="300" :aria-label="`Transportation row ${index + 1} description`" />
            <input v-model="row.amount" type="number" min="0" step="0.01" :aria-label="`Transportation row ${index + 1} amount`" />
            <input v-model="row.remarks" type="text" maxlength="300" :aria-label="`Transportation row ${index + 1} remarks`" />
          </div>

          <div class="detail-row detail-row--total">
            <div class="detail-total-label">TOTAL</div>
            <div></div>
            <input :value="money(transportTotal)" type="text" readonly tabindex="-1" aria-label="Transportation total" />
            <div></div>
          </div>
        </div>

        <p v-if="rowsError" class="lv-error" role="alert"><AppIcon name="alert-circle" :size="14" />{{ rowsError }}</p>

        <div class="remarks-box">
          <label for="dsa-remarks">Remarks: DSA:</label>
          <textarea id="dsa-remarks" v-model="form.remarks" rows="3" maxlength="1000"></textarea>
        </div>

        <div class="certified-box">
          <div class="certified-header">Certified Statement</div>
          <p>I certify that the statements made above are true and correct, and that the expense listed have been incurred by me.</p>

          <div class="signature-row">
            <div class="signature-box">
              <span>Requester</span>
              <div class="signature-line"></div>
              <label>Signature:</label>
              <label>Name:</label>
              <input type="text" />
              <label>Position:</label>
              <input type="text" />
              <label>Date</label>
              <input type="text" />
            </div>

            <div class="signature-box">
              <span>Checker</span>
              <div class="signature-line"></div>
              <label>Signature:</label>
              <label>Name:</label>
              <input type="text" />
              <label>Position:</label>
              <input type="text" />
              <label>Date</label>
              <input type="text" />
            </div>

            <div class="signature-box">
              <span>Approver</span>
              <div class="signature-line"></div>
              <label>Signature:</label>
              <label>Name:</label>
              <input type="text" />
              <label>Position:</label>
              <input type="text" />
              <label>Date</label>
              <input type="text" />
            </div>
          </div>
        </div>

        <RequestFormParts v-model:approver-id="approverId" v-model:attachment="attachment" :approvers="approvers" :errors="errors" />

        <footer class="lv-form__foot claim-form-footer">
          <span></span>
          <button type="submit" class="lv-btn lv-btn--primary lv-btn--lg" :disabled="saving"><AppIcon name="send" :size="17" />{{ saving ? 'Submitting…' : 'Submit claim' }}</button>
        </footer>
      </form>
    </div>
  </div>
</template>

<style scoped>
.claim-form-page {
  width: 100%;
}

.claim-page-title {
  margin: 0;
  color: #17365f;
  font-family: inherit;
  font-size: 1.6rem;
  font-weight: 700;
  letter-spacing: -0.01em;
}

.claim-page-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin: 0 0 14px;
}

.claim-print-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  min-width: 196px;
  min-height: 54px;
  padding: 12px 20px;
  border: 1px solid #d5dde5;
  border-radius: 12px;
  background: #ffffff;
  color: #17365f;
  font: inherit;
  font-size: 1.05rem;
  font-weight: 700;
  cursor: pointer;
  box-shadow: 0 4px 12px rgba(15, 32, 48, 0.05);
}

.claim-print-btn:hover {
  border-color: #9fb0bf;
  background: #f8fafb;
}

.claim-sheet {
  border: 1px solid #dfe7ee;
  border-radius: 18px;
  background: #ffffff;
  box-shadow: 0 8px 24px rgba(15, 32, 48, 0.04);
  overflow: hidden;
}

.claim-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 18px;
  padding: 18px 18px 16px;
  border-bottom: 1px solid #d9e0e8;
  background: #ffffff;
}

.claim-brand {
  display: flex;
  align-items: center;
  min-width: 0;
  padding: 0;
  border: 0;
  border-radius: 0;
  background: transparent;
}

.claim-brand__logo {
  display: block;
  width: min(20vw, 260px);
  max-width: 100%;
  height: auto;
  object-fit: contain;
}

.claim-title-block {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  justify-content: center;
  flex: 1;
  text-align: right;
}

.claim-title-block__kh {
  font-family: "Noto Sans Khmer", "Khmer OS", "Khmer Mondulkiri", serif;
  font-size: clamp(1.2rem, 2vw, 2.4rem);
  line-height: 1.05;
  letter-spacing: 0.02em;
  font-weight: 900;
  color: #111111;
  margin-bottom: 6px;
}

.claim-title {
  margin: 0;
  color: #1d2d3d;
  font-size: clamp(0.85rem, 1.1vw, 1.4rem);
  font-weight: 900;
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.claim-form {
  width: 100%;
  max-width: none;
  padding: 0;
  border: 0;
  background: #f9fbfc;
  box-shadow: none;
}

.form-grid {
  display: grid;
  gap: 0;
}

.form-grid--two {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.field-block {
  display: grid;
  gap: 6px;
  padding: 12px 14px 14px;
  border-right: 1px solid #dfe7ee;
  border-bottom: 1px solid #dfe7ee;
  background: #f9fbfc;
}

.field-block:last-child {
  border-right: 0;
}

.field-block--full {
  border-right: 0;
}

.field-block--single {
  border-top: 0;
}

.field-block label {
  font-size: 0.8rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #1d2d3d;
}

.field-block input,
.field-block textarea,
.detail-row input,
.remarks-box textarea,
.signature-box input {
  width: 100%;
  box-sizing: border-box;
  border: 1px solid #ccd6df;
  border-radius: 8px;
  background: rgba(255,255,255,.7);
  color: #1d2d3d;
  font: inherit;
  font-size: 1rem;
  min-height: 42px;
  padding: 10px 12px;
}

.field-block textarea,
.remarks-box textarea {
  resize: vertical;
  min-height: 72px;
}

.section-title {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 16px 16px 14px;
  border-bottom: 1px solid #dfe7ee;
  font-size: 0.9rem;
  font-weight: 900;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #1d2d3d;
  background: #f9fbfc;
}

.section-title::before {
  content: "";
  display: inline-block;
  width: 9px;
  height: 9px;
  border-radius: 2px;
  background: #0c8c77;
}

.rate-note {
  padding: 14px 16px;
  border-bottom: 1px solid #dfe7ee;
  font-size: 0.8rem;
  line-height: 1.6;
  color: #1d2d3d;
  background: #f9fbfc;
}

.rate-note p {
  margin: 0;
}

.detail-grid {
  width: 100%;
  border-bottom: 1px solid #dfe7ee;
  background: #f9fbfc;
}

.detail-head,
.detail-row {
  display: grid;
  grid-template-columns: 1.05fr 2.1fr 1fr 1fr 1.05fr 1fr;
}

.detail-head {
  background: #f9fbfc;
  border-bottom: 1px solid #dfe7ee;
}

.detail-head span {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 68px;
  padding: 8px 8px;
  border-right: 1px solid #dfe7ee;
  text-align: center;
  font-size: 0.75rem;
  font-weight: 900;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #1d2d3d;
}

.detail-head span:last-child {
  border-right: 0;
}

.detail-row {
  border-bottom: 1px solid #dfe7ee;
}

.detail-row:last-child {
  border-bottom: 0;
}

.detail-row > * {
  min-height: 42px;
  border-right: 1px solid #dfe7ee;
}

.detail-row > *:last-child {
  border-right: 0;
}

.detail-row input {
  border: 0;
  border-radius: 0;
  min-height: 48px;
  background: transparent;
  padding: 8px 10px;
  font-size: 0.95rem;
}

.detail-row--total {
  display: grid;
  align-items: stretch;
  background: #f9fbfc;
}

.detail-total-label {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.7rem;
  font-weight: 900;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #1d2d3d;
}

.detail-grid--transport .detail-head,
.detail-grid--transport .detail-row {
  grid-template-columns: 1.05fr 2.6fr 1.05fr 1fr;
}

.remarks-box {
  display: grid;
  gap: 8px;
  padding: 14px 16px;
  border-bottom: 1px solid #dfe7ee;
  background: #f9fbfc;
}

.remarks-box label {
  font-size: 0.8rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #1d2d3d;
}

.certified-box {
  padding: 12px 14px 14px;
  border-bottom: 1px solid #dfe7ee;
  background: #f9fbfc;
}

.certified-header {
  margin-bottom: 10px;
  font-size: 0.8rem;
  font-weight: 900;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #1d2d3d;
}

.certified-box p {
  margin: 0 0 18px;
  color: #1d2d3d;
  font-size: 0.72rem;
  line-height: 1.6;
}

.signature-row {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

.signature-box {
  display: grid;
  gap: 6px;
  padding: 10px 12px 12px;
  border: 1px solid #cfd9e2;
  border-radius: 10px;
  min-height: 220px;
  background: #f9fbfc;
}

.signature-box > span {
  display: block;
  font-size: 0.72rem;
  font-weight: 900;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #1d2d3d;
}

.signature-line {
  min-height: 38px;
  border-bottom: 1px solid #cfd9e2;
  margin-bottom: 8px;
}

.signature-box label {
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: #1d2d3d;
}

.signature-box input {
  min-height: 30px;
  margin-bottom: 4px;
}

.claim-form-footer {
  padding: 12px 18px 18px;
}

.lv-alert,
.lv-error {
  margin: 0;
}

@media (max-width: 820px) {
  .claim-header {
    flex-direction: column;
    align-items: flex-start;
  }

  .form-grid--two,
  .signature-row {
    grid-template-columns: 1fr;
  }

  .detail-head {
    display: none;
  }

  .detail-grid .detail-row {
    grid-template-columns: 1fr 1fr;
  }

  .detail-row > * {
    border-bottom: 1px solid #dfe7ee;
  }

  .detail-total-label {
    grid-column: 1 / -1;
    min-height: 36px;
  }
}

@media (max-width: 520px) {
  .claim-page-heading {
    flex-direction: column;
    align-items: stretch;
  }

  .claim-print-btn {
    min-width: 150px;
  }
}

@media print {
  body * {
    visibility: hidden !important;
  }

  .claim-form-page,
  .claim-form-page * {
    visibility: visible !important;
  }

  .claim-form-page {
    position: absolute;
    inset: 0 auto auto 0;
    width: 100%;
    box-sizing: border-box;
    padding: 8mm;
  }

  .claim-page-title,
  .claim-print-btn,
  .claim-form-footer,
  .lv-alert {
    display: none !important;
  }

  .claim-page-heading {
    margin: 0;
  }

  .claim-sheet {
    border: 0;
    border-radius: 0;
    box-shadow: none;
  }

  @page {
    margin: 0;
  }
}
</style>
