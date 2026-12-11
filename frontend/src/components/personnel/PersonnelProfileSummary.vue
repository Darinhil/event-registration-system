<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import AppIcon from '../AppIcon.vue'
import { useAuthStore } from '../../stores/auth'
import { getPersonnelProfile } from '../../services/staffRequestService'
import { createStyledXlsx } from '../../utils/styledXlsx'

const auth = useAuthStore()
const loading = ref(true)
const loadError = ref('')
const response = ref(null)
const downloadMenuOpen = ref(false)
const profile = computed(() => response.value?.profile || {})
const documents = computed(() => response.value?.documents || {})
const basicRecord = computed(() => profile.value.basicRecords?.[0] || {})
const staffId = computed(() => basicRecord.value.staffId || (auth.user?.id ? `ST-${String(auth.user.id).padStart(5, '0')}` : '—'))
const fullName = computed(() => [basicRecord.value.firstName || profile.value.firstName, basicRecord.value.surname || profile.value.surname].filter(Boolean).join(' ') || auth.user?.name || '—')
const uploadedCount = computed(() => ['id', 'cv', 'certificate', 'bank'].filter((slot) => documents.value[slot]).length)
const label = (value) => value === null || value === undefined || String(value).trim() === '' ? '—' : String(value)
const rowAddress = (address) => [address.houseNumber, address.streetNumber, address.village, address.commune, address.district, address.province, address.postalCode].filter(Boolean).join(', ')
const currentAddress = computed(() => {
  const addresses = profile.value.addresses || []
  const current = addresses.find((item) => item.type === 'Current')
  if (current) return rowAddress(current)
  if (addresses.length) return `${addresses[0].type || 'Address'}: ${rowAddress(addresses[0])}`
  return [profile.value.houseNumber, profile.value.streetNumber, profile.value.village, profile.value.commune, profile.value.district, profile.value.province, profile.value.postalCode].filter(Boolean).join(', ') || '—'
})
const motherTongue = computed(() => profile.value.motherTongue === 'Other' ? profile.value.otherMotherTongue || 'Other' : profile.value.motherTongue)
const contactValue = (kind, type, fallback) => profile.value.contactDetails?.find((item) => (item[`${kind}Type`] || 'Primary').toLowerCase() === type.toLowerCase())?.[kind] || fallback
const initials = computed(() => fullName.value.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase() || '—')
const qualifiedRows = computed(() => [
  ['Education history', (profile.value.education || []).length],
  ['Training courses', (profile.value.trainingCourses || []).length],
  ['Expertise', (profile.value.expertise || []).length],
  ['Employment history', (profile.value.experience || []).length],
  ['Other languages', (profile.value.languages || []).length],
  ['Geographic experience', (profile.value.geographicExperience || []).length],
  ['Memberships', (profile.value.memberships || []).length],
  ['Documents uploaded', `${uploadedCount.value} of 4`],
])
const basicRows = computed(() => [
  ['Full Name', fullName.value], ['Staff ID', staffId.value],
  ['Date of birth', basicRecord.value.dob || profile.value.dob], ['Gender', basicRecord.value.gender || profile.value.gender],
  ['Place of birth', basicRecord.value.birthPlace || profile.value.birthPlace], ['Citizenship', basicRecord.value.citizenship || profile.value.citizenship],
  ['ID / Passport number', basicRecord.value.idNumber || profile.value.idNumber], ['Mother tongue', motherTongue.value],
])
const contactRows = computed(() => [
  ['Primary phone', contactValue('phone', 'Primary', profile.value.phone || auth.user?.phone)], ['Alternate phone', contactValue('phone', 'Alternate', profile.value.altPhone)],
  ['Primary email', contactValue('email', 'Primary', profile.value.email || auth.user?.email)], ['Alternate email', contactValue('email', 'Alternate', profile.value.altEmail)],
  ['Current address', currentAddress.value],
])
const familyList = (items, formatter) => items?.length ? items.map((item, index) => `${index + 1}. ${formatter(item)}`).join('\n') : '—'
const familyRows = computed(() => [
  ['Family situation', [profile.value.maritalStatus, profile.value.spouse ? `Spouse: ${profile.value.spouse}` : ''].filter(Boolean).join(' · ')],
  ['Children under 18', familyList(profile.value.children, (child) => [child.name, child.dob, child.sex].filter(Boolean).join(' · '))],
  ['Emergency contacts', familyList(profile.value.contacts, (contact) => [contact.name, contact.relationship, contact.phone, contact.email, contact.address].filter(Boolean).join(' · '))],
  ['Beneficiaries', familyList(profile.value.beneficiaries, (person) => [person.name, person.relationship, person.phone, person.share !== null && person.share !== undefined ? `${person.share}% share` : '', person.id_number, person.dob, person.address].filter(Boolean).join(' · '))],
])
const familySummaryRows = computed(() => [
  familyRows.value[0],
  ['Children under 18', (profile.value.children || []).length],
  ['Emergency contacts', (profile.value.contacts || []).length],
  ['Beneficiaries', (profile.value.beneficiaries || []).length],
])
const declarationText = 'I confirm that all details and documents submitted in this Personnel Profile are complete, true, and correct to the best of my knowledge. I understand that any false, misleading, or suppressed information may result in immediate disciplinary action or termination of employment in accordance with the organization policy. I undertake to inform administration and HR team immediately of any changes to this information.'
const signedDate = computed(() => {
  const date = response.value?.submitted_at
  return date ? new Date(date).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
})
const declarationRows = computed(() => [
  ['Declaration confirmed', profile.value.declarations?.accurate ? 'Yes' : 'No'],
  ['Signature', profile.value.signature],
  ['Date submitted', signedDate.value],
])
const printRows = computed(() => [
  ...basicRows.value,
  ...contactRows.value,
  ...familyRows.value,
  ...qualifiedRows.value.slice(0, -1),
  ['Emergency contacts', (profile.value.contacts || []).length],
  qualifiedRows.value.at(-1),
  ...declarationRows.value,
])
const wrapForCell = (value, limit = 84) => {
  const lines = []
  let line = ''
  for (const word of String(value).split(/\s+/)) {
    const next = line ? `${line} ${word}` : word
    if (line && next.length > limit) { lines.push(line); line = word } else line = next
  }
  if (line) lines.push(line)
  return lines.join('\n')
}
const rowsFromRecords = (items, fields) => items?.length
  ? items.map((item, index) => [`Record ${index + 1}`, fields.map(([name, key]) => item[key] !== null && item[key] !== undefined && item[key] !== '' ? `${name}: ${item[key]}` : '').filter(Boolean).join(' · ') || '—'])
  : [['Records', 'No information recorded']]
const exportContactRows = computed(() => [
  ...contactRows.value,
  ...rowsFromRecords(profile.value.contactDetails, [['Phone', 'phone'], ['Phone type', 'phoneType'], ['Email', 'email'], ['Email type', 'emailType']]),
  ...rowsFromRecords(profile.value.addresses, [['Type', 'type'], ['House number', 'houseNumber'], ['Street number', 'streetNumber'], ['Village', 'village'], ['Commune', 'commune'], ['District', 'district'], ['Province', 'province'], ['Postal code', 'postalCode']]),
])
const documentDetailRows = computed(() => {
  const details = [...(profile.value.documentDetails || []), ...(profile.value.extraDocuments || [])]
  const keys = [...new Set([...details.map((item) => item.key).filter(Boolean), ...Object.keys(documents.value)])]
  return keys.length ? keys.map((key, index) => {
    const metadata = details.find((item) => item.key === key) || {}
    const file = documents.value[key] || {}
    return [`Document ${index + 1}`, [['Key', key], ['Title', metadata.title || file.title], ['File', file.name], ['Description', metadata.description || file.description], ['Remark', metadata.remark || file.remark], ['Uploaded', file.uploaded_at], ['File size (bytes)', file.size]].filter(([, value]) => value !== null && value !== undefined && value !== '').map(([name, value]) => `${name}: ${value}`).join(' · ') || 'No file uploaded']
  }) : [['Documents', 'No documents recorded']]
})
const downloadExcel = () => {
  downloadMenuOpen.value = false
  const sheets = []
  const sectionRows = (title, rows) => [[`__SECTION__:${title}`, ''], ...rows]
  const addSheet = (name, title, rows) => {
    const formattedRows = rows.map(([key, value]) => String(key).startsWith('__SECTION__:') ? [key, ''] : [key, wrapForCell(label(value), 72)])
    sheets.push({ name, title, rows: formattedRows })
  }
  const basicRecordRows = rowsFromRecords(profile.value.basicRecords, [['Staff ID', 'staffId'], ['First name', 'firstName'], ['Surname', 'surname'], ['Name in Khmer', 'khmerName'], ['Gender', 'gender'], ['Date of birth', 'dob'], ['Place of birth', 'birthPlace'], ['Citizenship', 'citizenship'], ['ID / Passport number', 'idNumber']])
  addSheet('Profile Overview', 'MY PROFILE · PROFILE OVERVIEW', [
    ...sectionRows('Basic Information', [['Full Name', fullName.value], ['Staff ID', staffId.value], ...basicRows.value.filter(([key]) => !['Full Name', 'Staff ID'].includes(key)), ...basicRecordRows]),
    ...sectionRows('Contact and Address', exportContactRows.value),
    ...sectionRows('Profile Summary', [...qualifiedRows.value.slice(0, -1), ['Emergency contacts', (profile.value.contacts || []).length], qualifiedRows.value.at(-1)]),
    ...sectionRows('Notes', [['Notes to the organization', profile.value.notes]]),
    ...sectionRows('Declaration', [...declarationRows.value, ['Declaration text', wrapForCell(declarationText)]]),
  ])
  addSheet('Family Information', 'MY PROFILE · FAMILY INFORMATION', familyRows.value)
  addSheet('Professional Records', 'MY PROFILE · PROFESSIONAL RECORDS', [
    ...sectionRows('Education History', rowsFromRecords(profile.value.education, [['Start date', 'start_date'], ['End date', 'end_date'], ['Institution', 'institution'], ['Degree', 'degree'], ['Major', 'major'], ['Year', 'year']])),
    ...sectionRows('Training Courses', rowsFromRecords(profile.value.trainingCourses, [['Course', 'course_title'], ['Provider', 'provider'], ['Start date', 'start_date'], ['End date', 'end_date']])),
    ...sectionRows('Expertise', (profile.value.expertise || []).length ? profile.value.expertise.map((value, index) => [`Record ${index + 1}`, typeof value === 'string' ? value : value.value]) : [['Records', 'No information recorded']]),
    ...sectionRows('Employment History', rowsFromRecords(profile.value.experience, [['From', 'from'], ['To', 'to'], ['Position', 'position'], ['Organization', 'organisation'], ['Project', 'project_title'], ['Job description', 'job_description']])),
    ...sectionRows('Language Proficiency', [['Mother tongue', motherTongue.value], ...rowsFromRecords(profile.value.languages, [['Language', 'language'], ['Reading', 'reading'], ['Writing', 'writing'], ['Speaking', 'speaking'], ['Understanding', 'understanding']])]),
    ...sectionRows('Geographic Experience', rowsFromRecords(profile.value.geographicExperience, [['Country', 'country'], ['Province or region', 'province']])),
    ...sectionRows('Memberships', rowsFromRecords(profile.value.memberships, [['Start date', 'start_date'], ['End date', 'end_date'], ['Institution', 'institution'], ['Role', 'role'], ['Description', 'description']])),
  ])
  addSheet('Supporting Documents', 'MY PROFILE · SUPPORTING DOCUMENTS', documentDetailRows.value)
  const blob = createStyledXlsx(sheets, { fullName: fullName.value, staffId: staffId.value })
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = `my-profile-${new Date().toISOString().slice(0, 10)}.xlsx`
  anchor.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}
const printProfile = () => window.print()
const downloadPdf = () => {
  downloadMenuOpen.value = false
  const pdfPageWidth = 595.28
  const pdfPageHeight = 841.89
  const canvas = document.createElement('canvas')
  canvas.width = Math.round(pdfPageWidth * 2)
  canvas.height = Math.round(pdfPageHeight * 2)
  const context = canvas.getContext('2d')
  if (!context) return
  context.scale(2, 2)
  context.fillStyle = '#ffffff'
  context.fillRect(0, 0, 595, 842)
  const left = 38
  const width = 519
  const wrap = (text, maxWidth) => {
    const words = String(text ?? '—').split(/\s+/)
    const lines = []
    let line = ''
    for (const word of words) {
      const candidate = line ? `${line} ${word}` : word
      if (line && context.measureText(candidate).width > maxWidth) { lines.push(line); line = word } else line = candidate
    }
    if (line) lines.push(line)
    return lines
  }
  context.fillStyle = '#172b4d'
  context.font = '700 20px Arial, "Noto Sans Khmer", sans-serif'
  context.fillText('My Profile', left, 38)
  context.fillStyle = '#70819d'
  context.font = '10px Arial, "Noto Sans Khmer", sans-serif'
  context.fillText('Complete staff profile, personal records, and document summary', left, 56)
  context.strokeStyle = '#e2eaf3'
  context.beginPath(); context.moveTo(left, 68); context.lineTo(left + width, 68); context.stroke()

  const detailsX = left
  const detailsWidth = width

  const drawProfileSection = (title, rows, x, y, cardWidth, columns = 2) => {
    const headerHeight = 23
    const contentX = x + 10
    const contentWidth = cardWidth - 20
    const colWidth = contentWidth / columns
    const groups = Math.ceil(rows.length / columns)
    const cardHeight = headerHeight + groups * 37
    context.fillStyle = '#fff'
    context.fillRect(x, y, cardWidth, cardHeight)
    context.strokeStyle = '#e2eaf3'
    context.strokeRect(x, y, cardWidth, cardHeight)
    context.fillStyle = '#f8fafc'
    context.fillRect(x, y, cardWidth, headerHeight)
    context.fillStyle = '#2864ec'
    context.fillRect(x, y, 3, headerHeight)
    context.fillStyle = '#45566f'
    context.font = '700 8px Arial, sans-serif'
    context.fillText(title.toUpperCase(), x + 10, y + 15, cardWidth - 18)
    rows.forEach(([key, value], index) => {
      const group = Math.floor(index / columns)
      const column = index % columns
      const cellX = contentX + column * colWidth
      const cellY = y + headerHeight + group * 37
      context.fillStyle = '#70819d'
      context.font = '7px Arial, "Noto Sans Khmer", sans-serif'
      context.fillText(String(key), cellX, cellY + 12, colWidth - 8)
      context.fillStyle = '#172b4d'
      context.font = '600 8px Arial, "Noto Sans Khmer", sans-serif'
      const valueLines = wrap(label(value), colWidth - 8).slice(0, 2)
      valueLines.forEach((line, lineIndex) => context.fillText(line, cellX, cellY + 25 + lineIndex * 9, colWidth - 8))
      if (column > 0) {
        context.strokeStyle = '#f0f3f7'
        context.beginPath(); context.moveTo(cellX - 5, cellY + 2); context.lineTo(cellX - 5, cellY + 35); context.stroke()
      }
      if (index < rows.length - columns) {
        context.strokeStyle = '#f0f3f7'
        context.beginPath(); context.moveTo(x + 1, cellY + 37); context.lineTo(x + cardWidth - 1, cellY + 37); context.stroke()
      }
    })
    return y + cardHeight + 10
  }
  let detailY = 82
  detailY = drawProfileSection('Basic Information', basicRows.value, detailsX, detailY, detailsWidth)
  detailY = drawProfileSection('Contact and Address', contactRows.value, detailsX, detailY, detailsWidth)
  detailY = drawProfileSection('Family Information', familySummaryRows.value, detailsX, detailY, detailsWidth)
  detailY = drawProfileSection('Qualifications, Experience and Documents', qualifiedRows.value, detailsX, detailY, detailsWidth)
  detailY = drawProfileSection('Declaration', declarationRows.value, detailsX, detailY, detailsWidth)
  context.fillStyle = '#91a1b8'
  context.font = '8px Arial, sans-serif'
  context.fillText(`Generated ${new Date().toLocaleDateString()}`, left, 820)

  const encoder = new TextEncoder()
  const encode = (value) => encoder.encode(value)
  const joinBytes = (parts) => {
    const output = new Uint8Array(parts.reduce((total, part) => total + part.length, 0))
    let offset = 0
    for (const part of parts) { output.set(part, offset); offset += part.length }
    return output
  }
  const pageCanvases = [canvas]
  const pages = pageCanvases.map((pageCanvas) => Uint8Array.from(atob(pageCanvas.toDataURL('image/jpeg', 0.94).split(',')[1]), (char) => char.charCodeAt(0)))
  const objects = []
  objects[1] = encode('<< /Type /Catalog /Pages 2 0 R >>')
  objects[2] = encode(`<< /Type /Pages /Kids [${pages.map((_, index) => `${3 + index * 3} 0 R`).join(' ')}] /Count ${pages.length} >>`)
  pages.forEach((imageBytes, index) => {
    const pageNumber = 3 + index * 3
    const contentNumber = pageNumber + 1
    const imageNumber = pageNumber + 2
    const pageCanvas = pageCanvases[index]
    objects[pageNumber] = encode(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${pdfPageWidth} ${pdfPageHeight}] /Resources << /XObject << /Im0 ${imageNumber} 0 R >> >> /Contents ${contentNumber} 0 R >>`)
    const stream = encode(`q ${pdfPageWidth} 0 0 ${pdfPageHeight} 0 0 cm /Im0 Do Q`)
    objects[contentNumber] = joinBytes([encode(`<< /Length ${stream.length} >>\nstream\n`), stream, encode('\nendstream')])
    objects[imageNumber] = joinBytes([encode(`<< /Type /XObject /Subtype /Image /Width ${pageCanvas.width} /Height ${pageCanvas.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${imageBytes.length} >>\nstream\n`), imageBytes, encode('\nendstream')])
  })
  const chunks = [encode('%PDF-1.4\n')]
  const offsets = [0]
  let offset = chunks[0].length
  for (let index = 1; index < objects.length; index += 1) {
    offsets[index] = offset
    const object = joinBytes([encode(`${index} 0 obj\n`), objects[index], encode('\nendobj\n')])
    chunks.push(object)
    offset += object.length
  }
  const xrefOffset = offset
  const xref = `xref\n0 ${objects.length}\n0000000000 65535 f \n${offsets.slice(1).map((value) => `${String(value).padStart(10, '0')} 00000 n \n`).join('')}trailer\n<< /Size ${objects.length} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF`
  chunks.push(encode(xref))
  const blob = new Blob([joinBytes(chunks)], { type: 'application/pdf' })
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = `my-profile-${new Date().toISOString().slice(0, 10)}.pdf`
  anchor.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}
const load = async () => {
  loading.value = true
  loadError.value = ''
  try {
    const { data } = await getPersonnelProfile()
    response.value = data.data
  } catch {
    loadError.value = 'Your profile could not be loaded. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}
onMounted(load)
</script>

<template>
  <div class="pm-summary">
    <div v-if="loading" class="pm-state" role="status">Loading your profile…</div>
    <div v-else-if="loadError" class="pm-state pm-state--error" role="alert"><span>{{ loadError }}</span><button type="button" @click="load"><AppIcon name="refresh" :size="15" />Try again</button></div>
    <template v-else>
      <header class="pm-head"><span class="pm-icon"><AppIcon name="user-check" :size="18" /></span><div class="pm-heading"><h1>My Profile</h1><p>Complete staff profile, personal records, and document summary</p></div></header>
      <div class="pm-layout">
        <aside class="pm-sidebar">
          <section class="pm-person"><div class="pm-person__identity"><span class="pm-avatar">{{ initials }}</span><div class="pm-person__name"><strong>{{ fullName }}</strong><span class="pm-staff-id">{{ staffId }}</span></div></div><small class="pm-person__email">{{ auth.user?.email || profile.email || '—' }}</small><div class="pm-person__metrics"><div><small>Documents</small><strong>{{ uploadedCount }} of 4</strong></div><div><small>Emergency</small><strong>{{ profile.contacts?.length || 0 }}</strong></div></div></section>
          <div class="pm-actions"><RouterLink :to="{ path: '/admin/personnel-profile', query: { section: 'update-profile' } }" class="pm-button pm-button--edit"><AppIcon name="pen" :size="15" />Edit personal information</RouterLink><button type="button" class="pm-button pm-button--print" @click="printProfile"><AppIcon name="printer" :size="15" />Print</button><div class="pm-download"><button type="button" class="pm-button pm-button--primary pm-button--download" aria-haspopup="menu" :aria-expanded="downloadMenuOpen" @click="downloadMenuOpen = !downloadMenuOpen"><AppIcon name="download" :size="15" />Download<AppIcon name="chevron-down" :size="12" /></button><div v-if="downloadMenuOpen" class="pm-download__menu" role="menu"><button type="button" role="menuitem" @click="downloadExcel"><AppIcon name="file-spreadsheet" :size="15" />Excel (.xlsx)</button><button type="button" role="menuitem" @click="downloadPdf"><AppIcon name="file-text" :size="15" />PDF (.pdf)</button></div></div></div>
        </aside>
        <div class="pm-details"><section class="pm-card"><h2><AppIcon name="user" :size="15" />Basic Information</h2><dl class="pm-grid"><div v-for="[name, value] in basicRows" :key="name"><dt>{{ name }}</dt><dd>{{ label(value) }}</dd></div></dl></section>
          <section class="pm-card"><h2><AppIcon name="mail" :size="15" />Contact &amp; Address</h2><dl class="pm-grid pm-grid--contact"><div v-for="[name, value] in contactRows" :key="name" :class="{ 'pm-wide': name === 'Current address' }"><dt>{{ name }}</dt><dd>{{ label(value) }}</dd></div></dl></section>
          <section class="pm-card"><h2><AppIcon name="users-group" :size="15" />Family Information</h2><dl class="pm-grid pm-grid--family"><div v-for="[name, value] in familyRows" :key="name"><dt>{{ name }}</dt><dd>{{ label(value) }}</dd></div></dl></section>
          <section class="pm-card"><h2><AppIcon name="file-text" :size="15" />Qualifications, Experience &amp; Documents</h2><dl class="pm-grid"><div v-for="[name, value] in qualifiedRows" :key="name"><dt>{{ name }}</dt><dd>{{ value }}</dd></div></dl></section>
          <section class="pm-card pm-declaration"><h2><AppIcon name="shield-check" :size="15" />Declaration</h2><p class="pm-declaration__text">{{ declarationText }}</p><dl class="pm-grid pm-grid--declaration"><div v-for="[name, value] in declarationRows" :key="name"><dt>{{ name }}</dt><dd>{{ label(value) }}</dd></div></dl></section>
        </div>
      </div>
      <section class="pm-print-preview" aria-label="Printable profile information"><h2>Profile information</h2><dl><div v-for="[name, value] in printRows" :key="name"><dt>{{ name }}</dt><dd>{{ label(value) }}</dd></div></dl><h3>Declaration</h3><p>{{ declarationText }}</p></section>
    </template>
  </div>
</template>

<style>
.pm-summary { overflow: visible; width: 100%; margin: 0 auto; border: 1px solid #e2eaf3; border-radius: 13px; background: #fff; color: #172b4d; font: 14px/1.45 Inter, system-ui, sans-serif; box-shadow: 0 2px 5px rgba(23, 43, 77, .04); }
.pm-state { padding: 24px; border: 1px solid #e2eaf3; border-radius: 12px; background: #fff; color: #647895; }
.pm-state--error { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.pm-state button { display: inline-flex; align-items: center; gap: 6px; padding: 8px 12px; border: 1px solid #dce5ef; border-radius: 8px; background: #fff; color: #34445c; cursor: pointer; }
.pm-head { display: flex; align-items: center; gap: 12px; padding: 21px 20px; border-bottom: 1px solid #edf2f7; }
.pm-icon { display: grid; width: 38px; height: 38px; flex: none; place-items: center; border: 1px solid #dbe9ff; border-radius: 10px; background: #eef5ff; color: #2864ec; }
.pm-heading h1 { margin: 0; color: #172b4d; font-size: 1.15rem; font-weight: 700; }
.pm-heading p { margin: 2px 0 0; color: #70819d; font-size: .84rem; }
.pm-layout { display: grid; grid-template-columns: 238px minmax(0, 1fr); align-items: start; gap: 24px; padding: 23px 20px; }
.pm-sidebar, .pm-details { display: grid; min-width: 0; gap: 8px; }
.pm-details { gap: 20px; }
.pm-actions { display: grid; width: 100%; gap: 8px; }
.pm-button { display: inline-flex; width: auto; min-width: 0; height: 36px !important; min-height: 36px !important; flex: 0 0 auto; align-items: center; justify-content: center; gap: 6px; margin: 0 !important; padding: 0 10px !important; border: 1px solid #dce5ef; border-radius: 8px; background: #fff; color: #34445c; font: inherit; font-size: 12px !important; font-weight: 600; line-height: 1 !important; text-decoration: none; white-space: nowrap; cursor: pointer; box-shadow: none; }
.pm-button--edit, .pm-button--print { width: 100%; justify-content: flex-start; padding: 0 14px !important; }
.pm-download { position: relative; width: 100%; }
.pm-download > .pm-button--download { width: 100%; justify-content: space-between; padding: 0 14px !important; }
.pm-download__menu { position: absolute; top: calc(100% + 6px); right: 0; z-index: 5; display: grid; min-width: 190px; gap: 2px; padding: 5px; border: 1px solid #dce5ef; border-radius: 9px; background: #fff; box-shadow: 0 8px 24px rgba(23, 54, 95, .14); }
.pm-download__menu button { display: flex; min-height: 36px; align-items: center; gap: 8px; padding: 0 10px; border: 0; border-radius: 6px; background: #fff; color: #34445c; font: inherit; font-size: .8rem; text-align: left; cursor: pointer; }
.pm-download__menu button:hover { background: #f3f7fc; color: #2864ec; }
.pm-button:hover { border-color: #b8c9dc; background: #f8fafc; }
.pm-button--primary { border-color: #2864ec; background: #2864ec; color: #fff; }
.pm-button--primary:hover { border-color: #1f54d2; background: #1f54d2; }
.pm-person { display: grid; min-width: 0; gap: 12px; padding: 16px; border: 1px solid #e2eaf3; border-radius: 12px; background: #f8fafc; }
.pm-person__identity { display: flex; min-width: 0; align-items: center; gap: 12px; }
.pm-avatar { display: grid; width: 44px; height: 44px; flex: none; place-items: center; border-radius: 10px; background: #2864ec; color: #fff; font-size: .95rem; font-weight: 700; }
.pm-person__name { display: grid; min-width: 0; justify-items: start; gap: 4px; }
.pm-person__name strong { color: #172b4d; font-size: .95rem; }
.pm-person__email { overflow: hidden; color: #70819d; text-overflow: ellipsis; white-space: nowrap; }
.pm-staff-id { padding: 3px 9px; border: 1px solid #d5e4ff; border-radius: 99px; background: #eef5ff; color: #2864ec; font-size: .75rem; white-space: nowrap; }
.pm-person__metrics { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; padding-top: 10px; border-top: 1px solid #e2eaf3; }
.pm-person__metrics > div { display: grid; gap: 2px; }
.pm-person__metrics small { color: #70819d; font-size: .75rem; }
.pm-person__metrics strong { color: #172b4d; font-size: .82rem; }
.pm-card { overflow: hidden; border: 1px solid #e2eaf3; border-radius: 11px; background: #fff; }
.pm-card h2 { display: flex; align-items: center; gap: 8px; margin: 0; padding: 10px 14px; border-bottom: 1px solid #e2eaf3; background: #f8fafc; color: #45566f; font-size: .75rem; font-weight: 700; letter-spacing: .035em; text-transform: uppercase; }
.pm-card h2 svg { color: #2864ec; }
.pm-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin: 0; }
.pm-grid > div { display: flex; min-width: 0; align-items: center; justify-content: space-between; gap: 14px; min-height: 40px; padding: 8px 14px; border-bottom: 1px solid #f0f3f7; }
.pm-grid > div:nth-child(odd) { border-right: 1px solid #f0f3f7; }
.pm-grid > div:nth-last-child(-n+2) { border-bottom: 0; }
.pm-grid dt { color: #70819d; font-size: .8rem; }
.pm-grid dd { min-width: 0; margin: 0; color: #172b4d; font-size: .8rem; font-weight: 550; text-align: right; overflow-wrap: anywhere; }
.pm-grid--contact .pm-wide { grid-column: 1 / -1; border-right: 0 !important; }
.pm-grid--contact .pm-wide dd { max-width: 76%; }
.pm-grid--family { grid-template-columns: 1fr; }
.pm-grid--family > div { align-items: flex-start; border-right: 0 !important; }
.pm-grid--family dd { max-width: 78%; white-space: pre-line; }
.pm-declaration__text { margin: 0; padding: 14px; border-bottom: 1px solid #edf2f7; color: #52647e; line-height: 1.7; }
.pm-grid--declaration { grid-template-columns: 1fr; }
.pm-grid--declaration > div { border-right: 0 !important; }
.pm-print-preview { display: none; }
.pm-print-preview h2 { margin: 0 0 14px; color: #172b4d; font-size: 1.3rem; }
.pm-print-preview h3 { margin: 22px 0 8px; color: #172b4d; font-size: 1rem; }
.pm-print-preview dl { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 24px; margin: 0; padding: 6px 18px; border: 1px solid #e2eaf3; border-radius: 12px; background: #f7f9fc; }
.pm-print-preview dl > div { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid #e2eaf3; }
.pm-print-preview dt { color: #70819d; }
.pm-print-preview dd { margin: 0; color: #172b4d; font-weight: 600; text-align: right; overflow-wrap: anywhere; }
.pm-print-preview p { margin: 0; padding: 16px; border: 1px solid #e2eaf3; border-radius: 12px; background: #f7f9fc; color: #52647e; line-height: 1.75; }
@media (max-width: 760px) { .pm-layout { grid-template-columns: 1fr; gap: 16px; padding: 16px; } .pm-sidebar { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: start; } .pm-person { grid-row: span 3; } .pm-details { gap: 14px; } }
@media (max-width: 520px) { .pm-head { padding: 16px; } .pm-layout { padding: 12px; } .pm-sidebar { grid-template-columns: 1fr; } .pm-person { grid-row: auto; } .pm-grid { grid-template-columns: 1fr; } .pm-grid > div:nth-child(odd) { border-right: 0; } .pm-grid > div:nth-last-child(-n+2) { border-bottom: 1px solid #f0f3f7; } .pm-grid > div:last-child { border-bottom: 0; } }
@media print { body * { visibility: hidden !important; } .pm-print-preview, .pm-print-preview * { visibility: visible !important; } .pm-summary { position: absolute; inset: 0; width: 100%; border: 0; box-shadow: none; } .pm-print-preview { position: absolute; inset: 0; display: block; width: 100%; padding: 20px; color: #172b4d; font: 14px/1.5 Inter, system-ui, sans-serif; } .pm-print-preview dl { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
