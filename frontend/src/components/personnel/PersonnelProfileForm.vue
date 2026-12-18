<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import AppIcon from '../AppIcon.vue'
import ProfileField from './ProfileField.vue'
import { useAuthStore } from '../../stores/auth'
import { cancelRequest, deletePersonnelDocument, getMyRequests, getPersonnelProfile, savePersonnelProfile, submitRequest, uploadPersonnelDocument } from '../../services/staffRequestService'

const props = defineProps({ isUpdateProfile: { type: Boolean, default: false } })
const auth = useAuthStore()
const router = useRouter()

/* ---------- Record ---------- */
// The name on the sign-in account is locked; HR changes it through a request.
const nameParts = String(auth.user?.name || '').trim().split(/\s+/).filter(Boolean)
const record = { firstName: nameParts[0] || '', surname: nameParts.slice(1).join(' ') }
const isLocked = (key) => Boolean(record[key])
const staffId = auth.user?.id ? `ST-${String(auth.user.id).padStart(5, '0')}` : '—'

const emptyContact = () => ({ name: '', relationship: '', phone: '', email: '', address: '' })
const emptyAddress = () => ({ type: 'Permanent', houseNumber: '', streetNumber: '', village: '', commune: '', district: '', province: '', postalCode: '' })
const emptyBasicRecord = () => ({ staffId, firstName: '', surname: '', khmerName: '', gender: '', dob: '', birthPlace: '', citizenship: '', idNumber: '' })
const emptyEducation = () => ({ start_date: '', end_date: '', institution: '', degree: '', major: '', year: '' })
const emptyTraining = () => ({ course_title: '', start_date: '', end_date: '', provider: '' })
const emptyEmployment = () => ({ from: '', to: '', position: '', organisation: '', project_title: '', job_description: '' })
const emptyLanguage = () => ({ language: '', reading: '', writing: '', speaking: '', understanding: '' })
const emptyGeography = () => ({ country: '', province: '' })
const emptyMembership = () => ({ start_date: '', end_date: '', institution: '', role: '', description: '' })
const form = reactive({
  firstName: record.firstName, surname: record.surname, khmerName: '', gender: '', dob: '', birthPlace: '', citizenship: '', idNumber: '', basicRecords: [],
  phone: auth.user?.phone || '', altPhone: '', email: auth.user?.email || '', altEmail: '', address: '',
  houseNumber: '', streetNumber: '', village: '', commune: '', district: '', province: '', postalCode: '', addresses: [],
  education: [], trainingCourses: [], expertise: [], experience: [],
  motherTongue: '', otherMotherTongue: '', languages: [], geographicExperience: [], memberships: [],
  maritalStatus: '', spouse: '', children: [], contacts: [], contactDetails: [], beneficiaries: [], disability: { type: '', notes: '' },
  documents: {}, documentDetails: [],
  notes: '', declarations: { accurate: false, updates: false, consent: false }, signature: '',
})

const COUNTRY_CODES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW'
const regionNames = new Intl.DisplayNames(['en'], { type: 'region' })
const countryOptions = COUNTRY_CODES.split(' ').map((code) => regionNames.of(code)).sort((a, b) => a.localeCompare(b))
const languageOptions = [
  'Brau (Brao)', 'Bunong (Phnong/Mnong)', 'Cham', 'Chinese (Mandarin)', 'Chong', 'English', 'French',
  'Jarai', 'Kachok', 'Kavet', 'Khmer', 'Kreung', 'Kuy', 'Kraul', 'Lao', 'Lamam', 'Pear',
  'Samre', 'Sa’och', 'Somray', 'Stieng (Bulo)', 'Suoy', 'Tampuan (Tumpuon)', 'Thai', 'Vietnamese',
]

const basicFields = [
  { key: 'firstName', label: 'First name', required: true, autocomplete: 'given-name' },
  { key: 'surname', label: 'Surname', required: true, autocomplete: 'family-name' },
  { key: 'gender', label: 'Gender', required: true, type: 'select', options: ['Male', 'Female', 'Non-binary', 'Prefer not to say'] },
  { key: 'dob', label: 'Date of birth', required: true, type: 'date', autocomplete: 'bday' },
  { key: 'birthPlace', label: 'Place of birth', required: true },
  { key: 'citizenship', label: 'Citizenship (if foreigner)', type: 'select', options: countryOptions, hint: 'Only if you are not a Cambodian citizen' },
  { key: 'idNumber', label: 'National ID or passport number', required: true },
  { key: 'khmerName', label: 'Name in Khmer', hint: 'ឈ្មោះជាភាសាខ្មែរ', lang: 'km' },
]
const contactFields = [
  { key: 'phone', label: 'Primary phone', required: true, type: 'tel', autocomplete: 'tel' },
  { key: 'altPhone', label: 'Alternate phone', type: 'tel' },
  { key: 'email', label: 'Primary email address', required: true, type: 'email', autocomplete: 'email' },
  { key: 'altEmail', label: 'Alternate email address', type: 'email' },
]
const documentSlots = [
  { key: 'id', label: 'ID card, birth certificate or passport', hint: 'A clear copy of both sides', required: true },
  { key: 'cv', label: 'Employment book or CV', hint: 'Your employment book, if applicable, or your CV', required: true },
  { key: 'certificate', label: 'Certificates', hint: 'Education and training certificates' },
  { key: 'bank', label: 'Other supporting document', hint: 'Visa, work permit, family/residential book, or other relevant document' },
]
const declarationText = 'I confirm that all details and documents submitted in this Personnel Profile are complete, true, and correct to the best of my knowledge. I understand that any false, misleading, or suppressed information may result in immediate disciplinary action or termination of employment in accordance with the organization policy. I undertake to inform administration and HR team immediately of any changes to this information.'

/* ---------- Saving ---------- */
const loading = ref(true)
const loadError = ref('')
const saving = ref(false)
const saveError = ref('')
const savedAt = ref(null)
const submittedAt = ref(null)
const extraDocumentSlots = ref([])
// Everything but the locked name and the files, which are saved on their own.
const payload = () => {
  const { firstName: _first, surname: _last, documents: _documents, ...rest } = form
  rest.declarations = { ...rest.declarations, updates: rest.declarations.accurate, consent: rest.declarations.accurate }
  rest.extraDocuments = extraDocumentSlots.value.map(({ key, title, description, remark }) => ({ key, title, description, remark }))
  return JSON.parse(JSON.stringify(rest))
}
const apply = (data) => {
  submittedAt.value = data.submitted_at
  form.documents = { ...data.documents }
  const saved = data.profile || {}
  form.documentDetails = Array.isArray(saved.documentDetails) ? saved.documentDetails.map((item) => ({ ...item })) : []
  for (const slot of documentSlots) {
    const metadata = form.documentDetails.find((item) => item.key === slot.key)
    const uploaded = data.documents?.[slot.key]
    slot.title = metadata?.title || uploaded?.title || slot.label
    slot.description = metadata?.description || uploaded?.description || slot.hint
    slot.remark = metadata?.remark || uploaded?.remark || ''
    slot.uploaded_at = uploaded?.uploaded_at || ''
  }
  form.basicRecords = Array.isArray(saved.basicRecords) ? saved.basicRecords.map((row) => ({ ...emptyBasicRecord(), ...row })) : []
  if (!form.basicRecords.length && [form.firstName, form.surname, form.gender, form.dob, form.birthPlace, form.idNumber].some(Boolean)) {
    form.basicRecords = [{ ...emptyBasicRecord(), firstName: form.firstName, surname: form.surname, khmerName: form.khmerName, gender: form.gender, dob: form.dob, birthPlace: form.birthPlace, citizenship: form.citizenship, idNumber: form.idNumber }]
  }
  form.addresses = Array.isArray(saved.addresses) ? saved.addresses.map((row) => ({ ...emptyAddress(), ...row })) : []
  if (!form.addresses.length && [saved.houseNumber, saved.streetNumber, saved.village, saved.commune, saved.district, saved.province, saved.postalCode].some(Boolean)) {
    form.addresses = [{ ...emptyAddress(), houseNumber: saved.houseNumber || '', streetNumber: saved.streetNumber || '', village: saved.village || '', commune: saved.commune || '', district: saved.district || '', province: saved.province || '', postalCode: saved.postalCode || '' }]
  }
  form.contactDetails = Array.isArray(saved.contactDetails) ? saved.contactDetails.map((row) => ({ phone: row.phone || '', phoneType: row.phoneType || 'Primary', email: row.email || '', emailType: row.emailType || 'Primary' })) : []
  if (!form.contactDetails.length && (saved.phone || auth.user?.phone || saved.email || auth.user?.email)) form.contactDetails = [{ phone: saved.phone || auth.user?.phone || '', email: saved.email || auth.user?.email || '', phoneType: 'Primary', emailType: 'Primary' }]
  form.contactDetails = form.contactDetails.map((row) => ({ ...row, phoneType: row.phoneType || 'Primary', emailType: row.emailType || 'Primary' }))
  if (Array.isArray(saved.education)) {
    form.education = saved.education.map((row) => ({
      start_date: row.start_date || '',
      end_date: row.end_date || '',
      institution: row.institution || '',
      degree: row.degree || '',
      major: row.major || '',
      year: row.year || '',
    }))
  }
  if (Array.isArray(saved.experience)) {
    form.experience = saved.experience.map((row) => ({
      from: row.from ? (row.from.length === 7 ? `${row.from}-01` : row.from) : '',
      to: row.to ? (row.to.length === 7 ? `${row.to}-01` : row.to) : '',
      position: row.position || '',
      organisation: row.organisation || '',
      project_title: row.project_title || '',
      job_description: row.job_description || '',
    }))
  }
  const savedSlots = (saved.extraDocuments || []).map((slot) => ({ ...slot, label: slot.title, required: false }))
  const existingSlots = new Map([...savedSlots, ...extraDocumentSlots.value].map((slot) => [slot.key, slot]))
  const uploadedSlots = Object.entries(data.documents || {})
    .filter(([key]) => !documentSlots.some((slot) => slot.key === key))
    .map(([key, document]) => {
      const slot = existingSlots.get(key) || { key, required: false }
      return Object.assign(slot, {
        label: document.title || document.name || 'Supporting document',
        title: document.title || slot.title || document.name || '',
        description: document.description || slot.description || '',
        remark: document.remark || slot.remark || '',
        uploaded_at: document.uploaded_at || '',
      })
    })
  extraDocumentSlots.value = [...existingSlots.values()]
  for (const slot of uploadedSlots) if (!extraDocumentSlots.value.includes(slot)) extraDocumentSlots.value.push(slot)
}
const load = async () => {
  loading.value = true
  loadError.value = ''
  try {
    const [{ data: profile }, { data: requests }] = await Promise.all([getPersonnelProfile(), getMyRequests()])
    if (profile.data.profile) Object.assign(form, profile.data.profile)
    // Older profiles have no disability, or an empty list from an earlier save.
    if (!form.disability || Array.isArray(form.disability)) form.disability = { type: '', notes: '' }
    apply(profile.data)
    finished.value = Boolean(profile.data.submitted_at)
    changeRequests.value = requests.data.filter((item) => item.type === 'profile_change' && item.status !== 'cancelled')
  } catch {
    loadError.value = 'We couldn’t load your profile. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}
onMounted(load)
const save = async (submit = false) => {
  saving.value = true
  saveError.value = ''
  try {
    const { data } = await savePersonnelProfile(payload(), submit)
    submittedAt.value = data.data.submitted_at
    savedAt.value = new Date()
    return true
  } catch (error) {
    saveError.value = Object.values(error.response?.data?.errors || {}).flat()[0] || error.response?.data?.message || 'Your changes weren’t saved. Check your connection and try again.'
    return false
  } finally {
    saving.value = false
  }
}
const saveDraft = async () => {
  if (await save()) flash.value = 'Draft saved.'
}

const steps = [
  { section: 'personal', title: 'Personal Information', short: 'Professional Qualifications', icon: 'user', hint: 'Identity and contact details', description: 'Your legal name, identity and how we can reach you.' },
  { section: 'qualifications', title: 'Professional Qualifications', short: 'Family Information', icon: 'graduation', hint: 'Education, training and experience', description: 'Your education, training, expertise, language and work history.' },
  { section: 'family', title: 'Family Information', short: 'Supporting Documents', icon: 'users', hint: 'Family, emergency contacts', description: 'Your family situation, emergency contacts and beneficiaries.' },
  { section: 'documents', title: 'Supporting Documents', short: 'Declaration', icon: 'file-text', hint: 'Attachments and notes', description: 'Attach relevant records. PDF, JPG or PNG, up to 5 MB each.' },
  { section: 'declarations', title: 'Declaration', icon: 'shield-check', hint: 'Review and confirm', description: 'Review your profile, then confirm and submit it to HR.' },
]

/* ---------- Validation ---------- */
const PHONE_RE = /^[+]?[0-9][0-9\s().-]{7,24}$/
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const today = new Date().toISOString().slice(0, 10)
const filled = (value) => String(value ?? '').trim() !== ''
// Lower-case only the first letter so acronyms survive: "National ID" -> "national ID".
const lower = (text) => text.charAt(0).toLowerCase() + text.slice(1)

const errorsFor = (index) => {
  const e = {}
  const section = steps[index].section
  const need = (key, value, message) => { if (!filled(value)) e[key] = message }
  if (section === 'personal') {
    for (const field of [...basicFields, ...contactFields]) if (field.required) need(field.key, form[field.key], field.type === 'select' ? `Choose your ${lower(field.label)}.` : `Enter your ${lower(field.label)}.`)
    if (filled(form.dob) && form.dob > today) e.dob = 'Date of birth can’t be in the future.'
    if (filled(form.phone) && !PHONE_RE.test(form.phone)) e.phone = 'Enter a valid phone number, e.g. 012 345 678.'
    if (filled(form.altPhone) && !PHONE_RE.test(form.altPhone)) e.altPhone = 'Enter a valid phone number, e.g. 012 345 678.'
    if (filled(form.email) && !EMAIL_RE.test(form.email)) e.email = 'Enter a valid email address, e.g. name@example.com.'
    if (filled(form.altEmail) && !EMAIL_RE.test(form.altEmail)) e.altEmail = 'Enter a valid email address.'
    for (const key of ['village', 'commune', 'district', 'province']) need(key, form[key], `Enter the ${lower(key.replace(/[A-Z]/g, (letter) => ` ${letter}`))}.`)
  }
  if (section === 'documents') {
    for (const slot of [...documentSlots, ...extraDocumentSlots.value]) {
      if (slot.required && !form.documents[slot.key]) e[`doc.${slot.key}`] = `Upload your ${lower(slot.label)}.`
      if (extraDocumentSlots.value.includes(slot) && !filled(slot.title)) e[`doc-title.${slot.key}`] = 'Enter a document title.'
    }
    Object.assign(e, fileErrors)
  }
  if (section === 'qualifications') {
    form.education.forEach((row, i) => {
      need(`education.${i}.degree`, row.degree, 'Enter the qualification.')
      need(`education.${i}.institution`, row.institution, 'Enter the institution.')
      need(`education.${i}.start_date`, row.start_date, 'Enter the start date.')
      need(`education.${i}.end_date`, row.end_date, 'Enter the end date.')
      need(`education.${i}.major`, row.major, 'Enter the major.')
      if (row.start_date && row.end_date && row.end_date < row.start_date) e[`education.${i}.end_date`] = 'End date must be after the start date.'
    })
    form.trainingCourses.forEach((row, i) => {
      need(`trainingCourses.${i}.course_title`, row.course_title, 'Enter the course title.')
      need(`trainingCourses.${i}.start_date`, row.start_date, 'Enter the start date.')
      need(`trainingCourses.${i}.end_date`, row.end_date, 'Enter the end date.')
      need(`trainingCourses.${i}.provider`, row.provider, 'Enter the training provider.')
      if (row.start_date && row.end_date && row.end_date < row.start_date) e[`trainingCourses.${i}.end_date`] = 'End date must be after the start date.'
    })
    form.expertise.forEach((item, i) => need(`expertise.${i}`, item, 'Enter an area of expertise.'))
    form.experience.forEach((row, i) => {
      need(`experience.${i}.organisation`, row.organisation, 'Enter the organisation.')
      need(`experience.${i}.position`, row.position, 'Enter your position.')
      need(`experience.${i}.from`, row.from, 'Enter the start date.')
      if (filled(row.from) && filled(row.to) && row.to < row.from) e[`experience.${i}.to`] = 'End must be after the start.'
    })
    need('motherTongue', form.motherTongue, 'Choose your mother tongue.')
    if (form.motherTongue === 'Other') need('otherMotherTongue', form.otherMotherTongue, 'Enter your mother tongue language.')
    form.languages.forEach((row, i) => {
      for (const key of ['language', 'reading', 'writing', 'speaking', 'understanding']) need(`languages.${i}.${key}`, row[key], `Enter ${key === 'language' ? 'a language' : `${key} proficiency`}.`)
    })
    form.geographicExperience.forEach((row, i) => {
      need(`geographicExperience.${i}.country`, row.country, 'Choose a country.')
      need(`geographicExperience.${i}.province`, row.province, 'Enter a province or region.')
    })
    form.memberships.forEach((row, i) => {
      need(`memberships.${i}.start_date`, row.start_date, 'Enter the start date.')
      need(`memberships.${i}.institution`, row.institution, 'Enter the institution.')
      need(`memberships.${i}.role`, row.role, 'Enter the role or position.')
      if (row.start_date && row.end_date && row.end_date < row.start_date) e[`memberships.${i}.end_date`] = 'End date must be after the start date.'
    })
  }
  if (section === 'family') {
    need('maritalStatus', form.maritalStatus, 'Choose your marital status.')
    if (form.maritalStatus === 'Married') need('spouse', form.spouse, 'Enter your spouse or partner’s name.')
    form.children.forEach((row, i) => {
      need(`children.${i}.name`, row.name, 'Enter the child’s name.')
      if (filled(row.dob) && row.dob > today) e[`children.${i}.dob`] = 'Date can’t be in the future.'
    })
    form.contacts.forEach((row, i) => {
      need(`contacts.${i}.name`, row.name, 'Enter a name.')
      need(`contacts.${i}.relationship`, row.relationship, 'Enter the relationship.')
      need(`contacts.${i}.phone`, row.phone, 'Enter a phone number.')
      if (filled(row.phone) && !PHONE_RE.test(row.phone)) e[`contacts.${i}.phone`] = 'Enter a valid phone number.'
      if (filled(row.email) && !EMAIL_RE.test(row.email)) e[`contacts.${i}.email`] = 'Enter a valid email address.'
    })
    form.beneficiaries.forEach((row, i) => {
      need(`beneficiaries.${i}.name`, row.name, 'Enter a name.')
      need(`beneficiaries.${i}.share`, row.share, 'Enter a share.')
    })
    if (form.beneficiaries.length && shareTotal.value !== 100) e.shares = `Shares must add up to 100% (currently ${shareTotal.value}%).`
    if (form.disability.type && !['V', 'H', 'M', 'R', 'S', 'X', 'O'].includes(form.disability.type)) e['disability.type'] = 'Choose a valid disability type.'
    if (form.disability.notes && form.disability.notes.length > 1000) e['disability.notes'] = 'Notes cannot exceed 1000 characters.'
  }
  if (section === 'declarations') {
    if (!form.declarations.accurate) e['decl.accurate'] = 'Confirm the declaration before submitting.'
    need('signature', form.signature, 'Type your full name to sign.')
  }
  return e
}
const stepErrors = computed(() => steps.map((_, index) => errorsFor(index)))

/* ---------- Steps ---------- */
const step = ref(0)
const attempted = reactive(steps.map(() => false)) // errors show once the person tries to move on
const visited = reactive(steps.map((_, index) => index === 0))
const finished = ref(false)
const formEl = ref(null)
const current = computed(() => steps[step.value])
const errorCount = (index) => Object.keys(stepErrors.value[index]).length
const isDone = (index) => visited[index] && index !== step.value && errorCount(index) === 0
const hasProblem = (index) => attempted[index] && errorCount(index) > 0
const completedCount = computed(() => steps.filter((_, index) => (visited[index] || attempted[index]) && errorCount(index) === 0 && (attempted[index] || index !== step.value)).length)
const err = (key) => (attempted[step.value] ? stepErrors.value[step.value][key] || '' : '')
const bind = (key, id) => ({ id, 'aria-invalid': err(key) ? 'true' : undefined, 'aria-describedby': err(key) ? `${id}-error` : undefined })

const show = async (index) => {
  flash.value = ''
  visited[step.value] = true
  step.value = index
  visited[index] = true
  await nextTick()
  formEl.value?.querySelector('input:not([type="hidden"]), select, textarea')?.focus()
}
const focusFirstError = async () => { await nextTick(); formEl.value?.querySelector('[aria-invalid="true"]')?.focus() }
const next = async () => {
  attempted[step.value] = true
  if (errorCount(step.value)) return focusFirstError()
  if (step.value < steps.length - 1) {
    if (await save()) show(step.value + 1)
    return
  }
  // Finishing checks every section and sends the person to the first one that needs work.
  steps.forEach((_, index) => { attempted[index] = true })
  const firstIncomplete = steps.findIndex((_, index) => errorCount(index) > 0)
  if (firstIncomplete >= 0) { await show(firstIncomplete); return focusFirstError() }
  if (await save(true)) finished.value = true
}
const reviewAgain = () => { finished.value = false; show(0) }

/* ---------- Repeating rows ---------- */
const addRow = async (list, row, focusId) => { form[list].push(row); await nextTick(); document.getElementById(focusId(form[list].length - 1))?.focus() }
const addExpertise = () => form.expertise.push('')
const removeRow = (list, index) => form[list].splice(index, 1)
const entryEditor = reactive({ section: '', index: null, draft: {} })
const openEntryEditor = (section, defaults = {}, index = null) => {
  entryEditor.section = section
  entryEditor.index = index
  entryEditor.draft = { ...defaults }
}
const closeEntryEditor = () => { entryEditor.section = ''; entryEditor.index = null; entryEditor.draft = {} }
const editEntry = (section, index) => {
  if (section === 'motherTongue') return openEntryEditor(section, { value: form.motherTongue }, index)
  if (section === 'familySituation') return openEntryEditor(section, { maritalStatus: form.maritalStatus, spouse: form.spouse }, index)
  const row = form[section][index]
  openEntryEditor(section, section === 'expertise' ? { value: row } : row, index)
}
const saveEntry = async (section) => {
  if (entryEditor.section !== section) return
  if (section === 'motherTongue') {
    form.motherTongue = entryEditor.draft.value
    closeEntryEditor()
    await save()
    return
  }
  if (section === 'familySituation') {
    form.maritalStatus = entryEditor.draft.maritalStatus
    form.spouse = entryEditor.draft.spouse
    closeEntryEditor()
    await save()
    return
  }
  const value = section === 'expertise' ? entryEditor.draft.value.trim() : { ...entryEditor.draft }
  if (section === 'expertise' && !value) return
  if (entryEditor.index === null) form[section].push(value)
  else form[section].splice(entryEditor.index, 1, value)
  closeEntryEditor()
  await save()
}
const removeEntry = async (section, index, label) => {
  if (!window.confirm(`Are you sure you want to remove this ${label}?`)) return
  if (section === 'motherTongue') { form.motherTongue = ''; form.otherMotherTongue = ''; await save(); return }
  if (section === 'familySituation') { form.maritalStatus = ''; form.spouse = ''; await save(); return }
  form[section].splice(index, 1)
  await save()
}
const showContactEntry = ref(false)
const emptyContactDetail = () => ({ phone: '', phoneType: 'Alternate', email: '', emailType: 'Alternate' })
const newContactDetail = reactive(emptyContactDetail())
const editingContactIndex = ref(null)
const addContactDetail = async () => {
  if (!newContactDetail.phone.trim() || !newContactDetail.email.trim()) return
  const contact = { phone: newContactDetail.phone.trim(), phoneType: newContactDetail.phoneType, email: newContactDetail.email.trim(), emailType: newContactDetail.emailType }
  if (editingContactIndex.value === null) form.contactDetails.push(contact)
  else {
    const index = editingContactIndex.value
    form.contactDetails[index] = contact
    if (index === 0) { form.phone = contact.phone; form.email = contact.email }
  }
  newContactDetail.phone = ''
  newContactDetail.email = ''
  newContactDetail.phoneType = 'Alternate'
  newContactDetail.emailType = 'Alternate'
  editingContactIndex.value = null
  showContactEntry.value = false
  await save()
}
const editContactDetail = (index) => {
  newContactDetail.phone = form.contactDetails[index].phone
  newContactDetail.email = form.contactDetails[index].email
  newContactDetail.phoneType = form.contactDetails[index].phoneType || 'Primary'
  newContactDetail.emailType = form.contactDetails[index].emailType || 'Primary'
  editingContactIndex.value = index
  showContactEntry.value = true
}
const removeContactDetail = (index) => {
  if (!window.confirm('Are you sure you want to remove this contact?')) return
  form.contactDetails.splice(index, 1)
  if (index === 0) {
    form.phone = form.contactDetails[0]?.phone || ''
    form.email = form.contactDetails[0]?.email || ''
  }
}
const showAddressEntry = ref(false)
const addressEntry = reactive(emptyAddress())
const editingAddressIndex = ref(null)
const cambodiaPlaces = reactive({ provinces: [], districts: [], communes: [], villages: [] })
const loadingAddressPlaces = ref(false)
const addressPlacesError = ref('')
const fetchAddressPlaces = async (path) => {
  const response = await fetch(`https://opengeo-cambodia.pphat.me/api/admin/${path}`)
  if (!response.ok) throw new Error('Could not load Cambodia address options.')
  const result = await response.json()
  if (!result.success || !Array.isArray(result.data)) throw new Error('Could not load Cambodia address options.')
  return result.data
}
const loadProvinces = async () => {
  if (cambodiaPlaces.provinces.length) return
  loadingAddressPlaces.value = true
  addressPlacesError.value = ''
  try { cambodiaPlaces.provinces = await fetchAddressPlaces('provinces') }
  catch { addressPlacesError.value = 'Cambodia locations could not load. Check your connection and try again.' }
  finally { loadingAddressPlaces.value = false }
}
const toggleAddressEntry = async () => {
  showAddressEntry.value = !showAddressEntry.value
  if (showAddressEntry.value) await loadProvinces()
}
const loadAddressChildren = async (level, id) => {
  const path = level === 'districts' ? `provinces/${id}/districts` : level === 'communes' ? `districts/${id}/communes` : `communes/${id}/villages`
  loadingAddressPlaces.value = true
  addressPlacesError.value = ''
  try { cambodiaPlaces[level] = await fetchAddressPlaces(path) }
  catch { cambodiaPlaces[level] = []; addressPlacesError.value = 'Cambodia locations could not load. Check your connection and try again.' }
  finally { loadingAddressPlaces.value = false }
}
const handleAddressProvinceChange = async () => {
  addressEntry.district = ''; addressEntry.commune = ''; addressEntry.village = ''
  cambodiaPlaces.districts = []; cambodiaPlaces.communes = []; cambodiaPlaces.villages = []
  const province = cambodiaPlaces.provinces.find((place) => place.name_en === addressEntry.province)
  if (province) await loadAddressChildren('districts', province.id)
}
const handleAddressDistrictChange = async () => {
  addressEntry.commune = ''; addressEntry.village = ''
  cambodiaPlaces.communes = []; cambodiaPlaces.villages = []
  const district = cambodiaPlaces.districts.find((place) => place.name_en === addressEntry.district)
  if (district) await loadAddressChildren('communes', district.id)
}
const handleAddressCommuneChange = async () => {
  addressEntry.village = ''
  cambodiaPlaces.villages = []
  const commune = cambodiaPlaces.communes.find((place) => place.name_en === addressEntry.commune)
  if (commune) await loadAddressChildren('villages', commune.id)
}
const syncPrimaryAddress = (address = form.addresses[0]) => {
  for (const key of ['houseNumber', 'streetNumber', 'village', 'commune', 'district', 'province', 'postalCode']) form[key] = address?.[key] || ''
}
const addAddress = async () => {
  if (!addressEntry.village.trim() || !addressEntry.commune.trim() || !addressEntry.district.trim() || !addressEntry.province.trim()) return
  const address = { ...addressEntry }
  if (editingAddressIndex.value === null) form.addresses.push(address)
  else form.addresses[editingAddressIndex.value] = address
  syncPrimaryAddress()
  Object.assign(addressEntry, emptyAddress())
  editingAddressIndex.value = null
  showAddressEntry.value = false
  await save()
}
const editAddress = (index) => {
  const address = { ...emptyAddress(), ...form.addresses[index] }
  Object.assign(addressEntry, address)
  editingAddressIndex.value = index
  showAddressEntry.value = true
  addressPlacesError.value = ''
  loadProvinces().then(async () => {
    const province = cambodiaPlaces.provinces.find((place) => place.name_en === address.province)
    if (!province) return
    await loadAddressChildren('districts', province.id)
    const district = cambodiaPlaces.districts.find((place) => place.name_en === address.district)
    if (!district) return
    await loadAddressChildren('communes', district.id)
    const commune = cambodiaPlaces.communes.find((place) => place.name_en === address.commune)
    if (commune) await loadAddressChildren('villages', commune.id)
  })
}
const removeAddress = (index) => {
  if (!window.confirm('Are you sure you want to remove this address?')) return
  form.addresses.splice(index, 1)
  if (index === 0) syncPrimaryAddress()
  save()
}
const showBasicEntry = ref(true)
const editingBasicIndex = ref(null)
const addBasicRecord = async () => {
  const item = { staffId, firstName: form.firstName, surname: form.surname, khmerName: form.khmerName, gender: form.gender, dob: form.dob, birthPlace: form.birthPlace, citizenship: form.citizenship, idNumber: form.idNumber }
  if (editingBasicIndex.value === null) form.basicRecords.push(item)
  else form.basicRecords[editingBasicIndex.value] = item
  editingBasicIndex.value = null
  showBasicEntry.value = false
  await save()
}
const editBasicRecord = (index) => {
  const item = form.basicRecords[index]
  for (const key of ['firstName', 'surname', 'khmerName', 'gender', 'dob', 'birthPlace', 'citizenship', 'idNumber']) form[key] = item[key] || ''
  editingBasicIndex.value = index
  showBasicEntry.value = true
}
const removeBasicRecord = (index) => {
  if (!window.confirm('Are you sure you want to remove this record?')) return
  form.basicRecords.splice(index, 1)
  save()
}
const addressSummary = (address) => [address.houseNumber, address.streetNumber, address.village, address.commune, address.district, address.province, address.postalCode].filter(Boolean).join(', ')
const ageOf = (dob) => {
  if (!dob) return ''
  const birth = new Date(`${dob}T00:00:00`); const now = new Date()
  let years = now.getFullYear() - birth.getFullYear()
  if (now < new Date(now.getFullYear(), birth.getMonth(), birth.getDate())) years -= 1
  return years < 0 ? '' : years < 1 ? 'Under 1 year' : `${years} year${years === 1 ? '' : 's'}`
}
const shareTotal = computed(() => form.beneficiaries.reduce((sum, row) => sum + (Number(row.share) || 0), 0))
const childCount = computed(() => form.children.filter((row) => row.name || row.dob || row.sex).length)

/* ---------- Documents ---------- */
const fileErrors = reactive({})
const uploading = ref('')
const ALLOWED = ['pdf', 'jpg', 'jpeg', 'png']
const fileSize = (bytes) => (bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`)
const showDocumentEntry = ref(false)
const editingDocumentKey = ref('')
const documentDraft = reactive({ title: '', description: '', remark: '' })
const addDocument = () => {
  editingDocumentKey.value = ''
  Object.assign(documentDraft, { title: '', description: '', remark: '' })
  showDocumentEntry.value = true
}
const editDocument = (slot) => {
  editingDocumentKey.value = slot.key
  Object.assign(documentDraft, { title: slot.title || slot.label || '', description: slot.description || '', remark: slot.remark || '' })
  showDocumentEntry.value = true
}
const saveDocumentDetails = async () => {
  if (!filled(documentDraft.title)) return
  if (!editingDocumentKey.value) {
    extraDocumentSlots.value.push({ key: `attachment-${crypto.randomUUID()}`, title: documentDraft.title.trim(), description: documentDraft.description.trim(), remark: documentDraft.remark.trim(), uploaded_at: '', required: false })
  } else {
    const key = editingDocumentKey.value
    const slot = [...documentSlots, ...extraDocumentSlots.value].find((item) => item.key === key)
    if (slot) Object.assign(slot, { title: documentDraft.title.trim(), description: documentDraft.description.trim(), remark: documentDraft.remark.trim() })
    if (!key.startsWith('attachment-')) {
      const metadata = { key, title: documentDraft.title.trim(), description: documentDraft.description.trim(), remark: documentDraft.remark.trim() }
      const index = form.documentDetails.findIndex((item) => item.key === key)
      if (index < 0) form.documentDetails.push(metadata)
      else form.documentDetails.splice(index, 1, metadata)
    }
  }
  showDocumentEntry.value = false
  editingDocumentKey.value = ''
  await save()
}
const pickFile = (slot, event) => {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return
  delete fileErrors[`doc.${slot.key}`]
  const extension = file.name.split('.').pop().toLowerCase()
  if (!ALLOWED.includes(extension)) { fileErrors[`doc.${slot.key}`] = 'Use a PDF, JPG or PNG file.'; return }
  if (file.size > 5 * 1024 * 1024) { fileErrors[`doc.${slot.key}`] = `This file is ${fileSize(file.size)}. The limit is 5 MB.`; return }
  if (!filled(slot.title || slot.label)) { fileErrors[`doc.${slot.key}`] = 'Enter a document title before uploading.'; return }
  uploading.value = slot.key
  uploadPersonnelDocument(slot.key, file, { title: slot.title || slot.label, description: slot.description, remark: slot.remark })
    .then(({ data }) => apply(data.data))
    .catch((error) => { fileErrors[`doc.${slot.key}`] = Object.values(error.response?.data?.errors || {}).flat()[0] || 'The upload didn’t finish. Try again.' })
    .finally(() => { uploading.value = '' })
}
const removeFile = async (key) => {
  delete fileErrors[`doc.${key}`]
  try {
    const { data } = await deletePersonnelDocument(key)
    apply(data.data)
    return true
  } catch {
    fileErrors[`doc.${key}`] = 'We couldn’t remove this file. Try again.'
    return false
  }
}
const removeDocument = async (slot) => {
  if (!window.confirm(`Are you sure you want to remove ${slot.title || slot.label || 'this document'}?`)) return
  if (form.documents[slot.key] && !(await removeFile(slot.key))) return
  if (slot.key.startsWith('attachment-')) {
    extraDocumentSlots.value = extraDocumentSlots.value.filter((item) => item.key !== slot.key)
    form.documentDetails = form.documentDetails.filter((item) => item.key !== slot.key)
    await save()
  } else {
    form.documentDetails = form.documentDetails.filter((item) => item.key !== slot.key)
    slot.title = slot.label
    slot.description = slot.hint
    slot.remark = ''
    await save()
  }
}
const uploadedCount = computed(() => Object.keys(form.documents).length)

/* ---------- Change requests for locked fields ---------- */
const changeRequests = ref([])
const draft = reactive({ key: '', value: '', reason: '', tried: false })
const flash = ref('')
const draftErrors = computed(() => ({
  value: !filled(draft.value) ? 'Enter the corrected value.' : draft.value.trim() === form[draft.key] ? 'This is the same as the current value.' : '',
  reason: !filled(draft.reason) ? 'Tell HR why this needs to change.' : '',
}))
const openRequest = async (key) => {
  Object.assign(draft, { key, value: '', reason: '', tried: false })
  flash.value = ''
  await nextTick()
  document.getElementById('pp-request-value')?.focus()
}
const closeRequest = () => { const key = draft.key; draft.key = ''; nextTick(() => document.getElementById(`pp-${key}`)?.focus()) }
const sendChangeRequest = async () => {
  draft.tried = true
  if (draftErrors.value.value || draftErrors.value.reason) return
  const field = basicFields.find((item) => item.key === draft.key)
  try {
    const { data } = await submitRequest({ type: 'profile_change', details: { field: field.label, value: draft.value.trim(), reason: draft.reason.trim() } })
    changeRequests.value.unshift(data.data)
    flash.value = `Change request for “${field.label}” sent to HR.`
    closeRequest()
  } catch (error) {
    flash.value = ''
    saveError.value = error.response?.data?.message || 'Your request wasn’t sent. Check your connection and try again.'
  }
}
const withdrawRequest = async (id) => {
  try {
    await cancelRequest(id)
    changeRequests.value = changeRequests.value.filter((item) => item.id !== id)
  } catch (error) {
    saveError.value = Object.values(error.response?.data?.errors || {}).flat()[0] || 'We couldn’t withdraw this request.'
  }
}

const reviewItems = computed(() => [
  ['Name', [form.firstName, form.surname].filter(Boolean).join(' ') || '—'],
  ['Staff ID', staffId],
  ['Date of birth', form.dob ? new Date(`${form.dob}T00:00:00`).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'],
  ['Gender', form.gender || '—'],
  ['Place of birth', form.birthPlace || '—'],
  ['Citizenship', form.citizenship || '—'],
  ['ID/Passport number', form.idNumber || '—'],
  ['Primary phone', form.phone || '—'],
  ['Alternate phone', form.altPhone || '—'],
  ['Primary email', form.email || '—'],
  ['Alternate email', form.altEmail || '—'],
  ['Current address', [form.houseNumber, form.streetNumber, form.village, form.commune, form.district, form.province, form.postalCode].filter(Boolean).join(', ') || '—'],
  ['Education history', String(form.education.filter((row) => row.institution || row.degree || row.major).length)],
  ['Training courses', String(form.trainingCourses.filter((row) => row.course_title).length)],
  ['Expertise', String(form.expertise.filter(filled).length)],
  ['Employment history', String(form.experience.filter((row) => row.position || row.organisation).length)],
  ['Mother tongue', form.motherTongue === 'Other' ? form.otherMotherTongue : form.motherTongue || '—'],
  ['Other languages', String(form.languages.filter((row) => row.language).length)],
  ['Geographic experience', String(form.geographicExperience.filter((row) => row.country).length)],
  ['Memberships', String(form.memberships.filter((row) => row.institution).length)],
  ['Emergency contacts', String(form.contacts.filter((row) => filled(row.name)).length)],
  ['Documents uploaded', `${uploadedCount.value} of ${documentSlots.length + extraDocumentSlots.value.length}`],
])
const fmtDate = (iso) => new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
const previewOpen = ref(false)
const preview = () => { previewOpen.value = true }
const printPreview = async () => {
  previewOpen.value = true
  await nextTick()
  window.print()
}
</script>

<template>
  <div class="pp" :class="{ 'pp--update-profile': props.isUpdateProfile, 'pp--step-qualifications': current.section === 'qualifications', 'pp--step-family': current.section === 'family' }">
    <header class="pp-head">
      <div>
        <h1>{{ props.isUpdateProfile ? 'Update Profile' : 'Personnel Profile' }}</h1>
        <p v-if="savedAt && !finished">Saved at {{ savedAt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }) }}</p>
      </div>
      <div class="pp-progress" role="group" aria-label="Profile progress">
        <div class="pp-progress__text"><strong>{{ finished ? steps.length : completedCount }} of {{ steps.length }}</strong> sections complete</div>
        <div class="pp-progress__track"><i :style="{ width: `${((finished ? steps.length : completedCount) / steps.length) * 100}%` }"></i></div>
      </div>
    </header>

    <p v-if="saveError" class="pp-alert" role="alert"><AppIcon name="alert-circle" :size="18" />{{ saveError }}</p>

    <div v-if="loading" class="pp-card pp-done" role="status">Loading your profile…</div>
    <section v-else-if="loadError" class="pp-card pp-done" role="alert">
      <p>{{ loadError }}</p>
      <button type="button" class="pp-btn pp-btn--ghost" @click="load"><AppIcon name="refresh" :size="16" />Try again</button>
    </section>

    <section v-else-if="finished" class="pp-card pp-done" aria-labelledby="pp-done-title">
      <span class="pp-done__icon"><AppIcon name="check" :size="30" /></span>
      <h2 id="pp-done-title">Your profile was submitted to HR</h2>
      <p v-if="submittedAt">Submitted on {{ fmtDate(submittedAt) }}. If you change anything, submit it again.</p>
      <div class="pp-done__actions">
        <button type="button" class="pp-btn pp-btn--ghost" @click="reviewAgain"><AppIcon name="pen" :size="16" />Review my answers</button>
        <RouterLink to="/admin" class="pp-btn pp-btn--primary">Go to dashboard<AppIcon name="arrow-right" :size="16" /></RouterLink>
      </div>
    </section>

    <div v-else class="pp-layout">
      <nav class="pp-steps" aria-label="Profile sections">
        <ol>
          <li v-for="(item, index) in steps" :key="item.title">
            <button type="button" class="pp-steps__item" :class="{ 'is-current': index === step, 'is-done': isDone(index), 'is-problem': hasProblem(index) && index !== step }" :aria-current="index === step ? 'step' : undefined" @click="show(index)">
              <span class="pp-steps__dot">
                <AppIcon v-if="hasProblem(index) && index !== step" name="alert-circle" :size="15" />
                <AppIcon v-else-if="isDone(index)" name="check" :size="15" />
                <template v-else>{{ index + 1 }}</template>
              </span>
              <span class="pp-steps__text"><strong>{{ item.title }}</strong><small>{{ hasProblem(index) && index !== step ? 'Needs attention' : item.hint }}</small></span>
            </button>
          </li>
        </ol>
      </nav>

      <form ref="formEl" class="pp-card pp-form" novalidate @submit.prevent="next">
        <p v-if="attempted[step] && errorCount(step)" class="pp-alert" role="alert"><AppIcon name="alert-circle" :size="18" />Please fix {{ errorCount(step) === 1 ? 'the field' : `the ${errorCount(step)} fields` }} marked below.</p>
        <p v-if="flash" class="pp-alert pp-alert--success" role="status"><AppIcon name="check-circle" :size="18" />{{ flash }}</p>

        <!-- 1. Personal information -->
        <template v-if="current.section === 'personal'">
          <section class="pp-section pp-section--card pp-section--basic" aria-labelledby="pp-basic-heading">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="user" :size="18" /></span><span class="pp-section__heading"><strong id="pp-basic-heading">Basic Information</strong><small>Official identity and demographic records</small></span></div>
            <div class="pp-grid pp-grid--identity">
              <ProfileField label="Staff ID" field-id="pp-staff-id" hint="Assigned automatically">
                <div class="pp-input-wrap"><input id="pp-staff-id" :value="staffId" readonly class="is-locked" /><AppIcon name="lock" :size="16" /></div>
              </ProfileField>
              <template v-for="field in basicFields" :key="field.key">
                <ProfileField :label="field.label" :field-id="`pp-${field.key}`" :hint="field.hint">
                  <template v-if="['firstName', 'surname', 'khmerName', 'idNumber'].includes(field.key)" #action>
                    <button type="button" class="pp-link" :aria-expanded="draft.key === field.key" aria-controls="pp-request-panel" @click="draft.key === field.key ? closeRequest() : openRequest(field.key)">Request</button>
                  </template>
                  <div class="pp-input-wrap"><input :id="`pp-${field.key}`" :value="form[field.key] || ''" readonly class="is-locked" /><AppIcon name="lock" :size="16" /></div>
                </ProfileField>
                <div v-if="draft.key === field.key" id="pp-request-panel" class="pp-request-panel" role="region" :aria-label="`Request a change to ${field.label}`">
                  <p class="pp-request-panel__title">Request a change to <strong>{{ lower(field.label) }}</strong></p>
                  <p class="pp-request-panel__current">Currently on record: <strong>{{ form[field.key] }}</strong></p>
                  <div class="pp-grid">
                    <ProfileField label="Correct value" field-id="pp-request-value" required :error="draft.tried ? draftErrors.value : ''">
                      <input id="pp-request-value" v-model="draft.value" :aria-invalid="draft.tried && draftErrors.value ? 'true' : undefined" @keydown.enter.prevent="sendChangeRequest" />
                    </ProfileField>
                    <ProfileField label="Reason" field-id="pp-request-reason" required :error="draft.tried ? draftErrors.reason : ''">
                      <input id="pp-request-reason" v-model="draft.reason" placeholder="e.g. Spelling on my ID card" :aria-invalid="draft.tried && draftErrors.reason ? 'true' : undefined" @keydown.enter.prevent="sendChangeRequest" />
                    </ProfileField>
                  </div>
                  <div class="pp-request-panel__actions">
                    <button type="button" class="pp-btn pp-btn--ghost pp-btn--sm" @click="closeRequest">Cancel</button>
                    <button type="button" class="pp-btn pp-btn--primary pp-btn--sm" @click="sendChangeRequest"><AppIcon name="send" :size="15" />Send request</button>
                  </div>
                </div>
              </template>
            </div>
          </section>

          <section class="pp-section pp-section--card" aria-labelledby="pp-contact-heading">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="mail" :size="18" /></span><span class="pp-section__heading"><strong id="pp-contact-heading">Contact Information</strong><small>Manage phone numbers and email addresses for notices and correspondence</small></span></div>
            <div class="pp-contact-entry">
              <button type="button" class="pp-add" @click="showContactEntry = !showContactEntry"><AppIcon name="plus" :size="16" />Add new contact</button>
              <div v-if="showContactEntry" class="pp-contact-entry__fields">
                <input v-model.trim="newContactDetail.phone" type="tel" inputmode="tel" aria-label="Input phone number" placeholder="Input phone number" />
                <select v-model="newContactDetail.phoneType" aria-label="Phone type"><option>Primary</option><option>Alternate</option></select>
                <input v-model.trim="newContactDetail.email" type="email" aria-label="Input email" placeholder="Input email" />
                <select v-model="newContactDetail.emailType" aria-label="Email type"><option>Primary</option><option>Alternate</option></select>
                <button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !newContactDetail.phone || !newContactDetail.email" @click="addContactDetail"><AppIcon :name="editingContactIndex === null ? 'plus' : 'check'" :size="15" />{{ saving ? 'Saving…' : editingContactIndex === null ? 'Add' : 'Save' }}</button>
              </div>
            </div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Phone Number</th><th>Phone Type</th><th>Email</th><th>Email Type</th><th>Actions</th></tr></thead><tbody>
              <tr v-for="(contact, index) in form.contactDetails" :key="index"><td>{{ index + 1 }}</td><td>{{ contact.phone || '—' }}</td><td>{{ contact.phoneType || 'Primary' }}</td><td>{{ contact.email || '—' }}</td><td>{{ contact.emailType || 'Primary' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" :aria-label="`Edit contact ${index + 1}`" @click="editContactDetail(index)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" :aria-label="`Remove contact ${index + 1}`" @click="removeContactDetail(index)"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr>
            </tbody></table></div>
          </section>

          <section class="pp-section pp-section--card" aria-labelledby="pp-address-heading">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="pin" :size="18" /></span><span class="pp-section__heading"><strong id="pp-address-heading">Permanent &amp; Current Residential Address</strong><small>Add and manage your residential addresses</small></span></div>
            <div class="pp-contact-entry"><button type="button" class="pp-add" @click="toggleAddressEntry"><AppIcon name="plus" :size="16" />Add new address</button></div>
            <div v-if="showAddressEntry" class="pp-address-entry">
              <select v-model="addressEntry.type" aria-label="Address type"><option>Permanent</option><option>Current</option></select>
              <input v-model.trim="addressEntry.houseNumber" aria-label="House number (optional)" placeholder="House number (optional)" />
              <input v-model.trim="addressEntry.streetNumber" aria-label="Street number (optional)" placeholder="Street number (optional)" />
              <select v-model="addressEntry.province" aria-label="Province" :disabled="loadingAddressPlaces || !cambodiaPlaces.provinces.length" @change="handleAddressProvinceChange"><option value="">{{ loadingAddressPlaces && !cambodiaPlaces.provinces.length ? 'Loading provinces…' : 'Select province *' }}</option><option v-for="place in cambodiaPlaces.provinces" :key="place.id" :value="place.name_en">{{ place.name_en }}</option></select>
              <select v-model="addressEntry.district" aria-label="District" :disabled="!cambodiaPlaces.districts.length" @change="handleAddressDistrictChange"><option value="">Select district *</option><option v-for="place in cambodiaPlaces.districts" :key="place.id" :value="place.name_en">{{ place.name_en }}</option></select>
              <select v-model="addressEntry.commune" aria-label="Commune" :disabled="!cambodiaPlaces.communes.length" @change="handleAddressCommuneChange"><option value="">Select commune *</option><option v-for="place in cambodiaPlaces.communes" :key="place.id" :value="place.name_en">{{ place.name_en }}</option></select>
              <select v-model="addressEntry.village" aria-label="Village" :disabled="!cambodiaPlaces.villages.length"><option value="">Select village *</option><option v-for="place in cambodiaPlaces.villages" :key="place.id" :value="place.name_en">{{ place.name_en }}</option></select>
              <input v-model.trim="addressEntry.postalCode" aria-label="Postal code" placeholder="Postal code" />
              <p v-if="addressPlacesError" class="pp-address-entry__error" role="alert">{{ addressPlacesError }}</p>
              <button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || loadingAddressPlaces || !addressEntry.village || !addressEntry.commune || !addressEntry.district || !addressEntry.province" @click="addAddress"><AppIcon :name="editingAddressIndex === null ? 'plus' : 'check'" :size="15" />{{ saving ? 'Saving…' : editingAddressIndex === null ? 'Add' : 'Save' }}</button>
            </div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Type</th><th>Home</th><th>Street</th><th>Village</th><th>Commune</th><th>District</th><th>Province</th><th>Postal code</th><th>Actions</th></tr></thead><tbody>
              <tr v-for="(address, index) in form.addresses" :key="index"><td>{{ index + 1 }}</td><td>{{ address.type }}</td><td>{{ address.houseNumber || '—' }}</td><td>{{ address.streetNumber || '—' }}</td><td>{{ address.village || '—' }}</td><td>{{ address.commune || '—' }}</td><td>{{ address.district || '—' }}</td><td>{{ address.province || '—' }}</td><td>{{ address.postalCode || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" :aria-label="`Edit address ${index + 1}`" @click="editAddress(index)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" :aria-label="`Remove address ${index + 1}`" @click="removeAddress(index)"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr>
            </tbody></table></div>
          </section>
        </template>

        <!-- 4. Supporting documents -->
        <template v-else-if="current.section === 'documents'">
          <section class="pp-section pp-section--card pp-documents" aria-labelledby="pp-documents-title">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="file-text" :size="18" /></span><span class="pp-section__heading"><strong id="pp-documents-title">Supporting documents</strong><small>PDF, JPG or PNG files, such as an ID card, passport, visa, work permit, or certificate.</small></span></div>
            <div class="pp-record-entry pp-document-entry"><button type="button" class="pp-add" @click="addDocument"><AppIcon name="plus" :size="16" />Add new document</button><div v-if="showDocumentEntry" class="pp-record-entry__fields pp-record-entry__fields--documents"><input v-model.trim="documentDraft.title" aria-label="Document title" placeholder="Document title *" /><input v-model.trim="documentDraft.description" aria-label="Description" placeholder="Description" /><input v-model.trim="documentDraft.remark" aria-label="Remark" placeholder="Remark" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !documentDraft.title" @click="saveDocumentDetails"><AppIcon :name="editingDocumentKey ? 'check' : 'plus'" :size="15" />{{ saving ? 'Saving…' : editingDocumentKey ? 'Save' : 'Add' }}</button></div></div></div>
            <div class="pp-doc-table-wrap"><table class="pp-doc-table"><thead><tr><th>No</th><th>Document title</th><th>Description</th><th>Remark</th><th>File</th><th>Actions</th></tr></thead><tbody>
              <tr v-for="(slot, index) in [...documentSlots, ...extraDocumentSlots]" :key="slot.key" :class="{ 'is-uploaded': form.documents[slot.key], 'has-error': err(`doc.${slot.key}`) || fileErrors[`doc.${slot.key}`] }">
                <td>{{ index + 1 }}</td><td><strong>{{ slot.title || slot.label || 'Supporting document' }}</strong><span v-if="slot.required" class="pp-doc__requirement">Required</span><p v-if="err(`doc-title.${slot.key}`)" class="pp-field__error">{{ err(`doc-title.${slot.key}`) }}</p></td><td>{{ slot.description || slot.hint || '—' }}</td><td>{{ slot.remark || '—' }}</td>
                <td><div class="pp-doc-table__file"><span v-if="form.documents[slot.key]" class="pp-doc__meta"><AppIcon name="check" :size="14" />{{ form.documents[slot.key].name }}</span><span v-else class="pp-doc-table__missing">No file uploaded</span><small v-if="form.documents[slot.key]?.size">{{ fileSize(form.documents[slot.key].size) }}</small><label class="pp-btn pp-btn--primary pp-btn--sm pp-upload"><AppIcon name="upload" :size="14" />{{ uploading === slot.key ? 'Uploading…' : form.documents[slot.key] ? 'Replace file' : 'Upload file' }}<input :id="`pp-doc-${slot.key}`" type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" :aria-label="`Upload ${slot.title || slot.label || 'document'}`" :aria-invalid="err(`doc.${slot.key}`) ? 'true' : undefined" :aria-describedby="err(`doc.${slot.key}`) ? `pp-doc-${slot.key}-error` : undefined" @change="pickFile(slot, $event)" /></label><p v-if="fileErrors[`doc.${slot.key}`] || err(`doc.${slot.key}`)" :id="`pp-doc-${slot.key}-error`" class="pp-field__error"><AppIcon name="alert-circle" :size="14" />{{ fileErrors[`doc.${slot.key}`] || err(`doc.${slot.key}`) }}</p></div></td>
                <td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" :aria-label="`Edit ${slot.title || slot.label || 'document'}`" @click="editDocument(slot)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" :aria-label="`Remove ${slot.title || slot.label || 'document'}`" @click="removeDocument(slot)"><AppIcon name="trash" :size="14" />Remove</button></div></td>
              </tr>
            </tbody></table></div>
          </section>
          <section class="pp-section pp-section--card">
            <h3 class="pp-section__title">Your notes to the organization <span class="pp-optional">Optional</span></h3>
            <ProfileField label="Notes" field-id="pp-notes"><textarea id="pp-notes" v-model.trim="form.notes" rows="5" maxlength="5000" placeholder="Add any information you would like HR to know." /></ProfileField>
          </section>
        </template>

        <!-- 2. Professional qualifications -->
        <template v-else-if="current.section === 'qualifications'">
          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="graduation" :size="18" /></span><span class="pp-section__heading"><strong>Education history</strong><small>Record your education background, qualifications and dates</small></span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('education', emptyEducation())"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'education'" class="pp-record-entry__fields pp-record-entry__fields--education"><input v-model="entryEditor.draft.start_date" type="date" aria-label="Start date" /><input v-model="entryEditor.draft.end_date" type="date" aria-label="End date" /><input v-model.trim="entryEditor.draft.institution" aria-label="Educational institution" placeholder="Educational institution" /><input v-model.trim="entryEditor.draft.degree" aria-label="Certificate or diploma" placeholder="Certificate/Diploma" /><input v-model.trim="entryEditor.draft.major" aria-label="Major" placeholder="Major" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving" @click="saveEntry('education')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Institution</th><th>Certificate/Diploma</th><th>Major</th><th>Dates</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.education" :key="i"><td>{{ i + 1 }}</td><td>{{ row.institution || '—' }}</td><td>{{ row.degree || '—' }}</td><td>{{ row.major || '—' }}</td><td>{{ row.start_date || '—' }} – {{ row.end_date || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('education', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('education', i, 'education record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.education.length"><td colspan="6" class="pp-basic-table__empty">No education records added yet.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="file-text" :size="18" /></span><span class="pp-section__heading"><strong>Training courses</strong><small>Add professional courses and training you have completed</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('trainingCourses', emptyTraining())"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'trainingCourses'" class="pp-record-entry__fields"><input v-model.trim="entryEditor.draft.course_title" aria-label="Course title" placeholder="Course title" /><input v-model.trim="entryEditor.draft.provider" aria-label="Training provider" placeholder="Training provider" /><input v-model="entryEditor.draft.start_date" type="date" aria-label="Start date" /><input v-model="entryEditor.draft.end_date" type="date" aria-label="End date" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving" @click="saveEntry('trainingCourses')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Course</th><th>Provider</th><th>Dates</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.trainingCourses" :key="i"><td>{{ i + 1 }}</td><td>{{ row.course_title || '—' }}</td><td>{{ row.provider || '—' }}</td><td>{{ row.start_date || '—' }} – {{ row.end_date || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('trainingCourses', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('trainingCourses', i, 'training course')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.trainingCourses.length"><td colspan="5" class="pp-basic-table__empty">No training courses added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="shield-check" :size="18" /></span><span class="pp-section__heading"><strong>Expertise</strong><small>List your professional skills and areas of expertise</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('expertise', { value: '' })"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'expertise'" class="pp-record-entry__fields"><input v-model.trim="entryEditor.draft.value" aria-label="Expertise" placeholder="Input expertise" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !entryEditor.draft.value" @click="saveEntry('expertise')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Expertise</th><th>Actions</th></tr></thead><tbody><tr v-for="(item, i) in form.expertise" :key="i"><td>{{ i + 1 }}</td><td>{{ item }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('expertise', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('expertise', i, 'expertise record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.expertise.length"><td colspan="3" class="pp-basic-table__empty">No expertise records added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="file-text" :size="18" /></span><span class="pp-section__heading"><strong>Employment history</strong><small>Provide your previous roles and work experience</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('experience', emptyEmployment())"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'experience'" class="pp-record-entry__fields"><input v-model="entryEditor.draft.from" type="date" aria-label="Start date" /><input v-model="entryEditor.draft.to" type="date" aria-label="End date" /><input v-model.trim="entryEditor.draft.position" aria-label="Position" placeholder="Position" /><input v-model.trim="entryEditor.draft.organisation" aria-label="Employer" placeholder="Employer" /><input v-model.trim="entryEditor.draft.project_title" aria-label="Project title" placeholder="Project title" /><textarea v-model.trim="entryEditor.draft.job_description" aria-label="Job description" placeholder="Job description" rows="2" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving" @click="saveEntry('experience')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Position</th><th>Employer</th><th>Project</th><th>Dates</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.experience" :key="i"><td>{{ i + 1 }}</td><td>{{ row.position || '—' }}</td><td>{{ row.organisation || '—' }}</td><td>{{ row.project_title || '—' }}</td><td>{{ row.from || '—' }} – {{ row.to || 'Present' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('experience', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('experience', i, 'employment record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.experience.length"><td colspan="6" class="pp-basic-table__empty">No previous roles added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="users" :size="18" /></span><span class="pp-section__heading"><strong>Mother tongue language</strong><small>Select your first or native language</small></span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('motherTongue', { value: form.motherTongue || '' })"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'motherTongue'" class="pp-record-entry__fields"><select v-model="entryEditor.draft.value" aria-label="Mother tongue language"><option value="">Select language</option><option v-for="language in languageOptions" :key="language">{{ language }}</option><option>Other</option></select><input v-if="entryEditor.draft.value === 'Other'" v-model.trim="form.otherMotherTongue" aria-label="Specify language" placeholder="Specify language" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !entryEditor.draft.value" @click="saveEntry('motherTongue')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : 'Add' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Language</th><th>Actions</th></tr></thead><tbody><tr v-if="form.motherTongue"><td>1</td><td>{{ form.motherTongue === 'Other' ? form.otherMotherTongue || 'Other' : form.motherTongue }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('motherTongue', 0)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('motherTongue', 0, 'language record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-else><td colspan="3" class="pp-basic-table__empty">No mother tongue added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="activity" :size="18" /></span><span class="pp-section__heading"><strong>Foreign/second language proficiency</strong><small>Add languages and rate your skills in each area</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('languages', emptyLanguage())"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'languages'" class="pp-record-entry__fields pp-record-entry__fields--language"><input v-model.trim="entryEditor.draft.language" aria-label="Language" placeholder="Language" /><select v-for="skill in ['reading', 'writing', 'speaking', 'understanding']" :key="skill" v-model="entryEditor.draft[skill]" :aria-label="skill"><option value="">{{ skill.charAt(0).toUpperCase() + skill.slice(1) }}</option><option>Fluent</option><option>Good</option><option>Fair</option><option>Basic</option></select><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving" @click="saveEntry('languages')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Language</th><th>Reading</th><th>Writing</th><th>Speaking</th><th>Understanding</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.languages" :key="i"><td>{{ i + 1 }}</td><td>{{ row.language || '—' }}</td><td>{{ row.reading || '—' }}</td><td>{{ row.writing || '—' }}</td><td>{{ row.speaking || '—' }}</td><td>{{ row.understanding || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('languages', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('languages', i, 'language record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.languages.length"><td colspan="7" class="pp-basic-table__empty">No additional languages added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="pin" :size="18" /></span><span class="pp-section__heading"><strong>Geographic experience</strong><small>List the countries and regions where you have worked</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('geographicExperience', emptyGeography())"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'geographicExperience'" class="pp-record-entry__fields"><select v-model="entryEditor.draft.country" aria-label="Country"><option value="">Select country</option><option v-for="country in countryOptions" :key="country">{{ country }}</option></select><input v-model.trim="entryEditor.draft.province" aria-label="Province or region" placeholder="Province/Region" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving" @click="saveEntry('geographicExperience')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Country</th><th>Province/Region</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.geographicExperience" :key="i"><td>{{ i + 1 }}</td><td>{{ row.country || '—' }}</td><td>{{ row.province || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('geographicExperience', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('geographicExperience', i, 'geographic experience')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.geographicExperience.length"><td colspan="4" class="pp-basic-table__empty">No geographic experience added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="users-group" :size="18" /></span><span class="pp-section__heading"><strong>Membership, association or affiliation</strong><small>Add professional organizations and your role in each</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('memberships', emptyMembership())"><AppIcon name="plus" :size="16" />Add new record</button><span aria-hidden="true">→</span><div v-if="entryEditor.section === 'memberships'" class="pp-record-entry__fields"><input v-model="entryEditor.draft.start_date" type="date" aria-label="Start date" /><input v-model="entryEditor.draft.end_date" type="date" aria-label="End date" /><input v-model.trim="entryEditor.draft.institution" aria-label="Institution" placeholder="Institution" /><input v-model.trim="entryEditor.draft.role" aria-label="Role or position" placeholder="Role/Position" /><textarea v-model.trim="entryEditor.draft.description" aria-label="Description of work" placeholder="Description of work" rows="2" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving" @click="saveEntry('memberships')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Institution</th><th>Role/Position</th><th>Dates</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.memberships" :key="i"><td>{{ i + 1 }}</td><td>{{ row.institution || '—' }}</td><td>{{ row.role || '—' }}</td><td>{{ row.start_date || '—' }} – {{ row.end_date || 'Present' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('memberships', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('memberships', i, 'membership record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.memberships.length"><td colspan="5" class="pp-basic-table__empty">No memberships added.</td></tr></tbody></table></div>
          </section>
        </template>

        <!-- 3. Family information -->
        <template v-else-if="current.section === 'family'">
          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="users" :size="18" /></span><span class="pp-section__heading"><strong>Family situation</strong><small>Add your marital status and spouse information</small></span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('familySituation', { maritalStatus: form.maritalStatus, spouse: form.spouse })"><AppIcon name="plus" :size="16" />Add new record</button><div v-if="entryEditor.section === 'familySituation'" class="pp-record-entry__fields"><select v-model="entryEditor.draft.maritalStatus" aria-label="Marital status"><option value="">Select marital status</option><option>Married</option><option>Single</option></select><input v-if="entryEditor.draft.maritalStatus === 'Married'" v-model.trim="entryEditor.draft.spouse" aria-label="Spouse or partner name" placeholder="Spouse or partner’s name" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !entryEditor.draft.maritalStatus || (entryEditor.draft.maritalStatus === 'Married' && !entryEditor.draft.spouse)" @click="saveEntry('familySituation')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : form.maritalStatus ? 'Save' : 'Add' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Marital status</th><th>Spouse/partner</th><th>Children under 18</th><th>Actions</th></tr></thead><tbody><tr v-if="form.maritalStatus"><td>1</td><td>{{ form.maritalStatus }}</td><td>{{ form.maritalStatus === 'Married' ? form.spouse || '—' : '—' }}</td><td>{{ childCount }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('familySituation', 0)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('familySituation', 0, 'family record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-else><td colspan="5" class="pp-basic-table__empty">No family information added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="users-group" :size="18" /></span><span class="pp-section__heading"><strong>Children under 18</strong><small>Add and manage your children’s information</small></span><span class="pp-count">{{ form.children.length }}</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('children', { name: '', dob: '', sex: '' })"><AppIcon name="plus" :size="16" />Add new record</button><div v-if="entryEditor.section === 'children'" class="pp-record-entry__fields"><input v-model.trim="entryEditor.draft.name" aria-label="Child name" placeholder="Child’s name" /><input v-model="entryEditor.draft.dob" type="date" aria-label="Date of birth" :max="today" /><select v-model="entryEditor.draft.sex" aria-label="Sex"><option value="">Select sex</option><option>Female</option><option>Male</option></select><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !entryEditor.draft.name" @click="saveEntry('children')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Name</th><th>Date of birth</th><th>Sex</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.children" :key="i"><td>{{ i + 1 }}</td><td>{{ row.name || '—' }}</td><td>{{ row.dob || '—' }}</td><td>{{ row.sex || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('children', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('children', i, 'child record')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.children.length"><td colspan="5" class="pp-basic-table__empty">No children added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="phone" :size="18" /></span><span class="pp-section__heading"><strong>Emergency contacts</strong><small>People HR can contact if something happens at work</small></span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('contacts', emptyContact())"><AppIcon name="plus" :size="16" />Add new contact</button><div v-if="entryEditor.section === 'contacts'" class="pp-record-entry__fields pp-record-entry__fields--education"><input v-model.trim="entryEditor.draft.name" aria-label="Name" placeholder="Full name" /><input v-model.trim="entryEditor.draft.relationship" aria-label="Relationship" placeholder="Relationship" /><input v-model.trim="entryEditor.draft.phone" type="tel" aria-label="Phone number" placeholder="Phone number" /><input v-model.trim="entryEditor.draft.email" type="email" aria-label="Email" placeholder="Email" /><input v-model.trim="entryEditor.draft.address" aria-label="Address" placeholder="Address" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !entryEditor.draft.name || !entryEditor.draft.relationship || !entryEditor.draft.phone" @click="saveEntry('contacts')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Name</th><th>Relationship</th><th>Phone</th><th>Email</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.contacts" :key="i"><td>{{ i + 1 }}</td><td>{{ row.name || '—' }}</td><td>{{ row.relationship || '—' }}</td><td>{{ row.phone || '—' }}</td><td>{{ row.email || '—' }}</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('contacts', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('contacts', i, 'emergency contact')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.contacts.length"><td colspan="6" class="pp-basic-table__empty">No emergency contacts added.</td></tr></tbody></table></div>
          </section>

          <section class="pp-section pp-section--card">
            <div class="pp-section__head"><span class="pp-section__icon"><AppIcon name="users-group" :size="18" /></span><span class="pp-section__heading"><strong>Beneficiaries</strong><small>People who would receive your entitlements; shares must total 100%</small></span><span class="pp-optional">Optional</span></div>
            <div class="pp-record-entry"><button type="button" class="pp-add" @click="openEntryEditor('beneficiaries', { name: '', dob: '', id_number: '', relationship: '', phone: '', address: '', share: form.beneficiaries.length ? '' : 100 })"><AppIcon name="plus" :size="16" />Add new beneficiary</button><div v-if="entryEditor.section === 'beneficiaries'" class="pp-record-entry__fields pp-record-entry__fields--education"><input v-model.trim="entryEditor.draft.name" aria-label="Full name" placeholder="Full name" /><input v-model="entryEditor.draft.dob" type="date" aria-label="Date of birth" :max="today" /><input v-model.trim="entryEditor.draft.id_number" aria-label="ID or passport number" placeholder="ID or passport number" /><input v-model.trim="entryEditor.draft.relationship" aria-label="Relationship" placeholder="Relationship" /><input v-model.trim="entryEditor.draft.phone" type="tel" aria-label="Contact number" placeholder="Contact number" /><input v-model.trim="entryEditor.draft.address" aria-label="Address" placeholder="Address" /><input v-model="entryEditor.draft.share" type="number" min="1" max="100" aria-label="Share percentage" placeholder="Share (%)" /><div class="pp-record-entry__submit"><button type="button" class="pp-btn pp-btn--primary pp-btn--sm" :disabled="saving || !entryEditor.draft.name || !entryEditor.draft.share" @click="saveEntry('beneficiaries')"><AppIcon name="plus" :size="15" />{{ saving ? 'Saving…' : entryEditor.index === null ? 'Add' : 'Save' }}</button></div></div></div>
            <div class="pp-contact-table-wrap"><table class="pp-contact-table"><thead><tr><th>No</th><th>Full name</th><th>Relationship</th><th>Contact</th><th>Share</th><th>Actions</th></tr></thead><tbody><tr v-for="(row, i) in form.beneficiaries" :key="i"><td>{{ i + 1 }}</td><td>{{ row.name || '—' }}</td><td>{{ row.relationship || '—' }}</td><td>{{ row.phone || '—' }}</td><td>{{ row.share || 0 }}%</td><td><div class="pp-contact-actions"><button type="button" class="pp-contact-action" @click="editEntry('beneficiaries', i)"><AppIcon name="pen" :size="14" />Edit</button><button type="button" class="pp-contact-remove" @click="removeEntry('beneficiaries', i, 'beneficiary')"><AppIcon name="trash" :size="14" />Remove</button></div></td></tr><tr v-if="!form.beneficiaries.length"><td colspan="6" class="pp-basic-table__empty">No beneficiaries added.</td></tr></tbody></table></div>
            <p v-if="form.beneficiaries.length" class="pp-total" :class="{ 'is-off': shareTotal !== 100, 'has-error': err('shares') }"><span>Total shares</span><strong>{{ shareTotal }}%</strong></p>
            <p v-if="err('shares')" class="pp-field__error"><AppIcon name="alert-circle" :size="14" />{{ err('shares') }}</p>
          </section>

        </template>

        <!-- 5. Declarations -->
        <template v-else>
          <section class="pp-section pp-section--card">
            <h3 class="pp-section__title">Declaration</h3>
            <p class="pp-declaration">{{ declarationText }}</p>
            <label class="pp-check" :class="{ 'has-error': err('decl.accurate') }">
              <input id="pp-decl-confirm" v-model="form.declarations.accurate" type="checkbox" :aria-invalid="err('decl.accurate') ? 'true' : undefined" />
              <span>I confirm the declaration above.<span class="pp-req" aria-hidden="true"> *</span></span>
            </label>
            <div class="pp-grid pp-sign">
              <ProfileField label="Signature" field-id="pp-signature" required :error="err('signature')" hint="Type your full name"><input v-bind="bind('signature', 'pp-signature')" v-model.trim="form.signature" autocomplete="name" /></ProfileField>
              <ProfileField label="Date" field-id="pp-sign-date"><input id="pp-sign-date" :value="new Date().toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })" readonly class="is-locked" /></ProfileField>
            </div>
          </section>
          <section v-if="previewOpen" class="pp-section pp-section--card pp-preview" aria-labelledby="pp-preview-title">
            <div class="pp-row__head"><h3 id="pp-preview-title" class="pp-section__title">Profile preview</h3><button type="button" class="pp-icon-btn" aria-label="Close preview" @click="previewOpen = false"><AppIcon name="x" :size="16" /></button></div>
            <dl class="pp-review"><div v-for="[label, value] in reviewItems" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
            <p>{{ declarationText }}</p>
            <p><strong>Signature:</strong> {{ form.signature || '—' }} · <strong>Date:</strong> {{ new Date().toLocaleDateString('en-GB') }}</p>
          </section>
          <div class="pp-declaration-actions">
            <button type="button" class="pp-btn pp-btn--ghost" @click="preview"><AppIcon name="eye" :size="16" />Preview</button>
            <button type="button" class="pp-btn pp-btn--ghost" @click="printPreview"><AppIcon name="printer" :size="16" />Print</button>
          </div>
        </template>

        <footer class="pp-form__foot">
          <RouterLink to="/admin" class="pp-btn pp-btn--ghost pp-exit"><AppIcon name="arrow-left" :size="17" />Exit</RouterLink>
          <button v-if="step > 0" type="button" class="pp-btn pp-btn--ghost" @click="show(step - 1)"><AppIcon name="arrow-left" :size="16" />Previous</button>
          <span class="pp-spacer"></span>
          <button type="button" class="pp-btn pp-btn--ghost" :disabled="saving" @click="saveDraft"><AppIcon name="save" :size="16" />{{ saving ? 'Saving…' : 'Save' }}</button>
          <button type="submit" class="pp-btn pp-btn--primary" :disabled="saving">{{ saving ? 'Saving…' : step === steps.length - 1 ? 'Submit' : 'Next' }}<AppIcon :name="step === steps.length - 1 ? 'check' : 'arrow-right'" :size="16" /></button>
        </footer>
      </form>
    </div>

    <section v-if="changeRequests.length" class="pp-card pp-requests" aria-labelledby="pp-requests-title">
      <h2 id="pp-requests-title">My change requests</h2>
      <ul>
        <li v-for="item in changeRequests" :key="item.id">
          <div class="pp-requests__main"><strong>{{ item.details.field }}</strong><span>→ {{ item.details.value }}</span><small>{{ item.details.reason }} · {{ fmtDate(item.submitted_at) }}</small></div>
          <span class="pp-badge">{{ item.status }}</span>
          <button v-if="item.can_cancel" type="button" class="pp-link pp-link--muted" @click="withdrawRequest(item.id)">Withdraw</button>
        </li>
      </ul>
    </section>
  </div>
</template>

<style>
.pp { --pp-ink: #17365f; --pp-text: #3d5470; --pp-muted: #6b8099; --pp-line: #dfe7ef; --pp-soft: #f6f9fc; --pp-brand: #0b7f62; --pp-brand-dark: #086a51; --pp-brand-soft: #e8f5f0; --pp-danger: #c0392b; --pp-danger-soft: #fdf1f0; width: min(100%, 1180px); margin: 0 auto; padding: 24px 0 48px; color: var(--pp-text); font-size: 14px; line-height: 1.5; }
.pp h1, .pp h2, .pp h3 { color: var(--pp-ink); letter-spacing: -.01em; }
.pp-req { color: var(--pp-danger); }
/* Older global stylesheets give every button a 28px top margin and every label a grid layout. */
.pp button { margin: 0; }
.pp .pp-field__label label { display: inline; }

/* Header + progress */
.pp-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; margin-bottom: 16px; }
.pp-head h1 { margin: 0 0 4px; font-size: 1.6rem; font-weight: 700; }
.pp-head p { margin: 0; color: var(--pp-muted); }
.pp-home { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 8px; color: var(--pp-brand-dark); font-size: .88rem; font-weight: 600; text-decoration: none; }
.pp-home:hover { text-decoration: underline; }
.pp-progress { width: 240px; flex: none; }
.pp-progress__text { margin-bottom: 6px; color: var(--pp-muted); font-size: .85rem; text-align: right; }
.pp-progress__text strong { color: var(--pp-ink); }
.pp-progress__track { height: 8px; overflow: hidden; border-radius: 99px; background: #e6edf3; }
.pp-progress__track i { display: block; height: 100%; border-radius: inherit; background: var(--pp-brand); transition: width .3s ease; }


/* Layout */
.pp-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; }
.pp-layout > * { min-width: 0; } /* lets the step strip scroll instead of widening the page on small screens */
.pp-card { border: 1px solid var(--pp-line); border-radius: 14px; background: #fff; box-shadow: 0 6px 20px rgba(23, 54, 95, .05); }

/* Step navigation */
.pp-steps li { min-width: 0; }
.pp-steps ol { display: grid; grid-template-columns: 1fr 1.3fr 1.05fr 1.15fr .85fr; gap: 4px; margin: 0; padding: 8px; list-style: none; border: 1px solid var(--pp-line); border-radius: 16px; background: #fff; box-shadow: 0 4px 16px rgba(23, 54, 95, .035); }
.pp-steps li { min-width: 0; }
.pp-steps__item { display: flex; box-sizing: border-box; width: 100%; min-height: 68px; align-items: center; gap: 8px; padding: 8px; border: 1px solid transparent; border-radius: 12px; background: transparent; color: var(--pp-text); text-align: left; cursor: pointer; transition: background-color .16s ease, border-color .16s ease, box-shadow .16s ease; }
.pp-steps__item:hover { background: var(--pp-soft); transform: none !important; }
.pp-steps__item:focus-visible { outline: 3px solid rgba(11, 127, 98, .25); outline-offset: 2px; }
.pp-steps__dot { display: grid; width: 34px; height: 34px; flex: none; place-items: center; border: 1.5px solid #cdd9e5; border-radius: 50%; background: #fff; color: var(--pp-muted); font-size: .9rem; font-weight: 700; }
.pp-steps__text { display: grid; min-width: 0; gap: 2px; }
.pp-steps__text strong { overflow: hidden; color: var(--pp-ink); font-size: .84rem; font-weight: 600; line-height: 1.35; text-overflow: ellipsis; white-space: nowrap; }
.pp-steps__text small { overflow: hidden; color: var(--pp-muted); font-size: .8rem; line-height: 1.4; text-overflow: ellipsis; white-space: nowrap; }
.pp-steps__item.is-current { border-color: #dcefe8; background: var(--pp-brand-soft); box-shadow: inset 0 0 0 1px rgba(11, 127, 98, .025); }
.pp-steps__item.is-current .pp-steps__dot { border-color: var(--pp-brand); background: var(--pp-brand); color: #fff; }
.pp-steps__item.is-current strong { color: var(--pp-brand-dark); font-weight: 700; }
.pp-steps__item.is-done .pp-steps__dot { border-color: #bfe3d6; background: var(--pp-brand-soft); color: var(--pp-brand); }
.pp-steps__item.is-problem .pp-steps__dot { border-color: #f2c4bf; background: var(--pp-danger-soft); color: var(--pp-danger); }
.pp-steps__item.is-problem small { color: var(--pp-danger); }

/* Form card */
.pp-form { padding: 0; border: 0; border-radius: 0; background: transparent; box-shadow: none; }
.pp-form__head { display: flex; gap: 14px; margin-bottom: 24px; padding-bottom: 20px; border-bottom: 1px solid var(--pp-line); }
.pp-form__icon { display: grid; width: 44px; height: 44px; flex: none; place-items: center; border-radius: 12px; background: var(--pp-brand-soft); color: var(--pp-brand); }
.pp-eyebrow { margin: 0 0 2px; color: var(--pp-brand); font-size: .75rem; font-weight: 700; letter-spacing: .04em; text-transform: none; }
.pp-form__head h2 { margin: 0 0 2px; font-size: 1.3rem; font-weight: 700; outline: 0; }
.pp-form__head p:last-child { margin: 0; color: var(--pp-muted); }

.pp-alert { display: flex; align-items: center; gap: 9px; margin: 0 0 20px; padding: 11px 14px; border: 1px solid #f2c4bf; border-radius: 10px; background: var(--pp-danger-soft); color: #9b2c22; font-size: .9rem; font-weight: 600; }
.pp-alert--success { border-color: #bfe3d6; background: var(--pp-brand-soft); color: var(--pp-brand-dark); }

.pp-section { min-width: 0; margin: 0 0 28px; padding: 0; border: 0; }
.pp-section legend, .pp-section__title { display: flex; align-items: center; gap: 8px; margin: 0 0 14px; padding: 0; color: var(--pp-ink); font-size: 1rem; font-weight: 700; }
.pp-section--card { margin: 0 0 18px; padding: 18px 20px; border: 1px solid #e5eaf2; border-radius: 9px; background: #fff; box-shadow: 0 2px 8px rgba(25, 50, 90, .035); }
.pp--update-profile .pp-section--card { border-color: #e2eaf3; border-radius: 12px; box-shadow: 0 2px 10px rgba(25, 50, 90, .04); }
.pp--update-profile .pp-section__head { padding-bottom: 16px; border-bottom-color: #edf2f7; }
.pp--update-profile .pp-section__icon { width: 40px; height: 40px; border: 1px solid #dbe9ff; border-radius: 10px; background: #eef5ff; color: #2864ec; }
.pp--update-profile .pp-section--card input:not([type="checkbox"]):not([type="file"]), .pp--update-profile .pp-section--card select { border-radius: 9px; background: #f4f7fa; }
.pp--update-profile .pp-section--basic { overflow: hidden; padding: 0 20px 18px; }
.pp--update-profile .pp-section--basic .pp-section__head { margin: 0 -20px 18px; padding: 16px 20px; background: #fff; }
.pp--update-profile .pp-section--basic .pp-grid--identity { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.pp--update-profile .pp-section--basic .pp-field { gap: 7px; }
.pp--update-profile .pp-section--basic .pp-field__label { align-items: center; min-height: 20px; }
.pp--update-profile .pp-section--basic .pp-field__label label { color: #34445c; font-size: .86rem; font-weight: 650; }
.pp--update-profile .pp-section--basic .pp-field__label .pp-link { flex: none; color: #2864ec; font-size: .78rem; white-space: nowrap; }
.pp--update-profile .pp-section--basic input:not([type="checkbox"]):not([type="file"]), .pp--update-profile .pp-section--basic select { height: 44px; min-height: 44px; padding-right: 13px; padding-left: 13px; border-color: #e2eaf3; border-radius: 9px; background: #f5f8fb; font-size: .92rem; }
.pp--update-profile .pp-section--basic input:focus, .pp--update-profile .pp-section--basic select:focus { border-color: #8bb2ff; background: #fff; box-shadow: 0 0 0 3px rgba(40, 100, 236, .11); outline: none; }
.pp--update-profile .pp-section--basic .pp-field__hint { font-size: .75rem; line-height: 1.35; }
.pp--update-profile .pp-basic-table th, .pp--update-profile .pp-basic-table td { padding-right: 12px; padding-left: 12px; }
.pp--update-profile .pp-basic-table td small { color: #70819d; }
.pp--update-profile .pp-basic-table { min-width: 780px; }
.pp-basic__record-action { display: flex; justify-content: flex-end; margin: 14px 0 22px; }
.pp--update-profile.pp--step-family .pp-section--card > .pp-section__title { display: flex; align-items: center; min-height: 52px; margin: -18px -20px 18px; padding: 14px 20px; border-bottom: 1px solid #d9eee6; background: linear-gradient(100deg, #edf8f4 0%, #f8fcfa 72%); color: #086a51; font-size: 1rem; font-weight: 700; }
.pp--update-profile.pp--step-family .pp-section--card > .pp-section__title::before { width: 28px; height: 28px; flex: none; margin-right: 11px; border: 1px solid #cce8dd; border-radius: 8px; background: #fff; box-shadow: inset 0 0 0 5px #eef8f4; content: ''; }
.pp-section--card > .pp-section__title { width: 100%; margin: 0 0 18px; padding: 0 0 12px; border-bottom: 1px solid #edf1f7; font-size: 1.1rem; line-height: 1.3; }
.pp-section__head { display: flex; align-items: center; gap: 10px; margin: 0 0 16px; padding: 0 0 14px; border-bottom: 1px solid #edf1f7; }
.pp-section__icon { display: grid; width: 32px; height: 32px; flex: none; place-items: center; border-radius: 5px; background: #eaf0ff; color: #244b9a; }
.pp-section__heading { display: grid; gap: 2px; min-width: 0; }
.pp-section__heading strong { color: #172b4d; font-size: 1.1rem; line-height: 1.25; font-weight: 650; }
.pp-section__heading small { color: #70819d; font-size: .9rem; line-height: 1.35; font-weight: 400; }
.pp-section__status { display: inline-flex; align-items: center; gap: 5px; margin-left: auto; padding: 4px 9px; border-radius: 99px; background: #eaf8f2; color: #14805e; font-size: .68rem; font-weight: 600; white-space: nowrap; }
.pp-section__status i { width: 5px; height: 5px; border-radius: 50%; background: #18a875; }
.pp-section__record { margin-left: auto; color: #71809a; font-size: .68rem; font-weight: 500; white-space: nowrap; }
.pp-section__help { margin: -8px 0 14px; color: var(--pp-muted); font-size: .88rem; }
.pp-optional { padding: 2px 8px; border-radius: 99px; background: #eef2f6; color: var(--pp-muted); font-size: .72rem; font-weight: 600; }
.pp-count { min-width: 22px; padding: 1px 7px; border-radius: 99px; background: var(--pp-brand-soft); color: var(--pp-brand); font-size: .78rem; text-align: center; }
.pp-empty { margin: 0 0 10px; padding: 14px; border: 1px dashed #d6e0ea; border-radius: 10px; color: var(--pp-muted); font-size: .9rem; text-align: center; }

/* Fields */
.pp-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px 20px; }
.pp-grid--identity { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px 16px; }
.pp-grid--address { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px 16px; }
.pp-grid--education { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px 18px; }
.pp-grid--documents { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px 16px; }
.pp-grid--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.pp-grid--child { grid-template-columns: 2fr 1.4fr 1fr; }
.pp-grid--beneficiary { grid-template-columns: 2fr 1.5fr 1fr; }
.pp-field { display: flex; min-width: 0; flex-direction: column; gap: 6px; }
.pp-field--wide { grid-column: 1 / -1; }
.pp-field__label { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; }
.pp-field__label label { color: var(--pp-ink); font-size: .88rem; font-weight: 600; }
.pp-field__hint { margin: 0; color: var(--pp-muted); font-size: .8rem; }
.pp-field__error { display: flex; align-items: center; gap: 5px; margin: 0; color: var(--pp-danger); font-size: .8rem; font-weight: 500; }
.pp-field__error svg { flex: none; }
.pp input:not([type="checkbox"]):not([type="file"]), .pp select, .pp textarea { box-sizing: border-box; width: 100%; min-height: 44px; padding: 10px 13px; border: 1px solid #cfdbe7; border-radius: 10px; background: #fff; color: var(--pp-ink); font: inherit; font-size: .95rem; transition: border-color .15s, box-shadow .15s; }
.pp input:not([type="checkbox"]):not([type="file"]), .pp select { height: 44px; padding-top: 0; padding-bottom: 0; }
.pp-section--card .pp-field { gap: 6px; }
.pp-section--card .pp-field__label label { font-size: .95rem; }
.pp-section--card .pp-field__hint { font-size: .82rem; }
.pp-section--card input:not([type="checkbox"]):not([type="file"]), .pp-section--card select { min-height: 44px; height: 44px; padding-right: 12px; padding-left: 12px; border-color: #e8edf5; border-radius: 5px; background: #f6f8fd; font-size: 1rem; }
.pp-section--card .pp-input-wrap input { padding-right: 34px !important; }
.pp-section--card .pp-input-wrap svg { right: 10px; width: 13px; height: 13px; }
.pp textarea { resize: vertical; }
.pp input::placeholder { color: #9aabbd; }
.pp input:hover:not([readonly]), .pp select:hover { border-color: #aebfd1; }
.pp input:focus, .pp select:focus, .pp textarea:focus { border-color: var(--pp-brand); outline: 0; box-shadow: 0 0 0 3px rgba(11, 127, 98, .14); }
.pp input[aria-invalid="true"], .pp select[aria-invalid="true"], .pp textarea[aria-invalid="true"] { border-color: var(--pp-danger); background: #fffdfc; }
.pp input[aria-invalid="true"]:focus, .pp textarea[aria-invalid="true"]:focus { box-shadow: 0 0 0 3px rgba(192, 57, 43, .14); }
.pp input.is-locked { border-color: var(--pp-line); background: var(--pp-soft); color: var(--pp-text); cursor: default; }
.pp-input-wrap { position: relative; }
.pp-input-wrap input { padding-right: 40px !important; }
.pp-input-wrap svg { position: absolute; top: 50%; right: 13px; color: #9aabbd; transform: translateY(-50%); pointer-events: none; }

/* Change-request panel */
.pp-request-panel { grid-column: 1 / -1; padding: 18px; border: 1px solid #bfe3d6; border-radius: 12px; background: #f6fbf9; }
.pp-request-panel__title { margin: 0 0 2px; color: var(--pp-ink); font-weight: 600; }
.pp-request-panel__current { margin: 0 0 14px; color: var(--pp-muted); font-size: .88rem; }
.pp-request-panel__actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; }

/* Repeating rows */
.pp-row { margin-bottom: 12px; padding: 16px 18px; border: 1px solid #e5eaf2; border-radius: 9px; background: #fbfcfe; }
.pp-row__head { display: flex; align-items: center; justify-content: space-between; min-height: 0; margin: 0 0 14px; padding: 0 0 10px; border-bottom: 1px solid #edf1f7; color: var(--pp-ink); font-size: .96rem; font-weight: 650; letter-spacing: 0; text-transform: none; }
.pp-row--inline { display: flex; align-items: flex-start; gap: 10px; }
.pp-row--inline > .pp-grid { flex: 1; }
.pp-row__remove { margin-top: 28px; }
.pp-row input:not([type="checkbox"]), .pp-row select { background: #fff; }
.pp-add { display: inline-flex; align-items: center; gap: 7px; min-height: 40px; padding: 0 14px; border: 1px dashed #b9c9d9; border-radius: 10px; background: #fff; color: var(--pp-brand-dark); font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; }
.pp-add:hover { border-color: var(--pp-brand); background: var(--pp-brand-soft); }
.pp-contact-entry { display: flex; align-items: flex-start; gap: 16px; margin: 20px 0 16px; }
.pp-contact-entry__fields { display: grid; flex: 1; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.pp-contact-entry__fields input, .pp-contact-entry__fields select { min-width: 0; height: 44px; padding: 0 14px; border: 1px solid #dce5ef; border-radius: 9px; background: #f4f7fa; color: #172b4d; font: inherit; }
.pp-address-entry { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 0 0 16px; }
.pp-address-entry input, .pp-address-entry select { min-width: 0; height: 44px; padding: 0 14px; border: 1px solid #dce5ef; border-radius: 9px; background: #f4f7fa; color: #172b4d; font: inherit; }
.pp-address-entry__error { grid-column: 1 / -1; margin: 0; color: #b42318; font-size: .85rem; }
.pp-address-entry .pp-btn { justify-self: end; }
.pp-contact-entry__fields input::placeholder { color: #91a1b8; }
.pp-contact-entry__fields .pp-btn { grid-column: 2; justify-self: end; }
.pp-record-entry { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: start; gap: 12px; margin: 18px 0 16px; }
.pp-record-entry > span { display: none; }
.pp-record-entry__fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 12px; }
.pp-record-entry__fields--education { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.pp-record-entry__fields--language { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.pp-record-entry__fields input, .pp-record-entry__fields select, .pp-record-entry__fields textarea { min-width: 0; min-height: 42px; padding: 0 13px; border: 1px solid #dce5ef; border-radius: 9px; background: #f4f7fa; color: #172b4d; font: inherit; }
.pp-record-entry__fields textarea { padding-top: 10px; }
.pp-record-entry__fields input::placeholder, .pp-record-entry__fields textarea::placeholder { color: #91a1b8; }
.pp-record-entry__submit { display: flex; grid-column: 1 / -1; justify-content: flex-end; }
.pp-basic-table__empty { color: #70819d !important; text-align: center; }
.pp-contact-table-wrap { overflow-x: auto; border: 1px solid #dce5ef; border-radius: 10px; }
.pp-contact-table { width: 100%; border-collapse: collapse; text-align: left; }
.pp-contact-table th { padding: 13px 18px; background: #f7f9fb; color: #53647b; font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
.pp-contact-table td { padding: 14px 18px; border-top: 1px solid #e6edf4; color: #34445c; }
.pp-contact-table td:last-child, .pp-contact-table th:last-child { text-align: right; }
.pp-contact-actions { display: flex; justify-content: flex-end; gap: 14px; }
.pp-contact-action, .pp-contact-remove { display: inline-flex; align-items: center; gap: 5px; border: 0; background: transparent; color: #53647b; font: inherit; cursor: pointer; }
.pp-contact-action:hover, .pp-contact-remove:hover { color: var(--pp-brand-dark); }
@media (max-width: 700px) { .pp-contact-entry { flex-direction: column; } .pp-contact-entry__fields, .pp-address-entry, .pp-record-entry__fields, .pp-record-entry__fields--education, .pp-record-entry__fields--language { width: 100%; grid-template-columns: 1fr; } .pp-contact-entry__fields .pp-btn { grid-column: 1; } .pp-address-entry .pp-btn { justify-self: start; } .pp-record-entry { grid-template-columns: 1fr; } .pp-record-entry > span { display: none; } }
.pp-total { display: flex; align-items: center; justify-content: space-between; margin: 0 0 8px; padding: 10px 14px; border-radius: 10px; background: var(--pp-brand-soft); color: var(--pp-brand-dark); font-size: .9rem; }
.pp-total.is-off { background: #fff6e6; color: #8a5a00; }
.pp-total.has-error { background: var(--pp-danger-soft); color: var(--pp-danger); }

/* Documents */
.pp-documents { padding-bottom: 20px; }
.pp-docs { display: grid; gap: 14px; margin: 0 0 16px; padding: 0; list-style: none; }
.pp-doc { display: grid; gap: 16px; padding: 0 18px 18px; overflow: hidden; border: 1px solid #e2eaf3; border-radius: 13px; background: #fff; box-shadow: 0 2px 10px rgba(25, 50, 90, .035); transition: border-color .16s, box-shadow .16s; }
.pp-doc:hover { border-color: #cbd9e9; box-shadow: 0 5px 16px rgba(25, 50, 90, .07); }
.pp-doc.is-uploaded { border-color: #cce8dd; background: #fff; }
.pp-doc.has-error { border-color: #efc8c3; background: #fff; }
.pp-doc__head { display: flex; min-width: 0; min-height: 68px; align-items: center; gap: 12px; margin: 0 -18px; padding: 12px 18px; border-bottom: 1px solid #edf2f7; background: #fbfcfe; }
.pp-doc.is-uploaded .pp-doc__head { background: #f7fbf9; }
.pp-doc.has-error .pp-doc__head { background: #fff9f8; }
.pp-doc__icon { display: grid; width: 40px; height: 40px; flex: none; place-items: center; border: 1px solid #dbe9ff; border-radius: 10px; background: #eef5ff; color: #2864ec; }
.pp-doc.is-uploaded .pp-doc__icon { border-color: #cce8dd; background: #eaf7f1; color: #14805e; }
.pp-doc__heading { display: flex; min-width: 0; flex-wrap: wrap; align-items: center; gap: 8px; }
.pp-doc__heading strong { color: var(--pp-ink); font-size: 1rem; font-weight: 650; }
.pp-doc__requirement { padding: 3px 8px; border-radius: 99px; background: #fff3dc; color: #8a5a00; font-size: .76rem; font-weight: 600; }
.pp-doc__body { display: grid; min-width: 0; gap: 10px; }
.pp-doc__body small { color: var(--pp-muted); font-size: .86rem; line-height: 1.4; }
.pp-doc__meta { display: inline-flex; width: fit-content; max-width: 100%; overflow-wrap: anywhere; padding: 7px 10px; border: 1px solid #d6eee3; border-radius: 8px; background: #f0faf5; color: #237454 !important; }
.pp-doc__actions { display: flex; align-items: center; gap: 8px; margin-left: auto; }
.pp-upload { position: relative; cursor: pointer; }
.pp--update-profile .pp-doc__actions .pp-upload { border-color: #2864ec; background: #2864ec; color: #fff; }
.pp--update-profile .pp-doc__actions .pp-upload:hover { border-color: #1f54d2; background: #1f54d2; }
.pp--update-profile .pp-doc__actions .pp-icon-btn:hover { border-color: #f2c4bf; background: #fdf1f0; color: #c0392b; }
.pp-upload:focus-within { outline: 3px solid rgba(11, 127, 98, .22); outline-offset: 2px; }
.pp-document-entry { grid-template-columns: auto minmax(0, 1fr); margin-top: 18px; }
.pp-record-entry__fields--documents { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.pp-doc-table-wrap { overflow-x: auto; border: 1px solid #e2eaf3; border-radius: 10px; }
.pp-doc-table { width: 100%; min-width: 900px; border-collapse: collapse; text-align: left; }
.pp-doc-table th { padding: 11px 12px; border-bottom: 1px solid #e5ecf4; background: #f7f9fb; color: #53647b; font-size: .7rem; font-weight: 700; letter-spacing: .035em; text-transform: uppercase; }
.pp-doc-table td { padding: 12px; border-bottom: 1px solid #edf1f6; color: #45566f; font-size: .8rem; vertical-align: middle; }
.pp-doc-table tr:last-child td { border-bottom: 0; }
.pp-doc-table td:first-child { width: 42px; color: #71819a; }
.pp-doc-table td:nth-child(2) { min-width: 150px; color: #172b4d; }
.pp-doc-table td:nth-child(3) { min-width: 175px; }
.pp-doc-table td:nth-child(4) { min-width: 90px; }
.pp-doc-table td:last-child { min-width: 135px; }
.pp-doc-table tr.is-uploaded td:nth-child(2)::before { display: inline-block; width: 6px; height: 6px; margin: 0 7px 1px 0; border-radius: 50%; background: #18a875; content: ''; }
.pp-doc-table tr.has-error { background: #fffafa; }
.pp-doc-table .pp-doc__requirement { display: table; margin-top: 5px; padding: 2px 7px; font-size: .65rem; }
.pp-doc-table__file { display: flex; min-width: 130px; flex-direction: column; align-items: flex-start; gap: 5px; }
.pp-doc-table__file .pp-doc__meta { gap: 4px; padding: 4px 7px; font-size: .7rem; }
.pp-doc-table__file small { color: #71819a; }
.pp-doc-table__missing { color: #91a1b8; font-size: .72rem; }
.pp-doc-table__file .pp-btn { min-height: 28px; padding: 0 9px; font-size: .72rem; }
.pp-doc-table__file .pp-field__error { font-size: .72rem; }
@media (max-width: 760px) { .pp-document-entry { grid-template-columns: 1fr; } .pp-record-entry__fields--documents { grid-template-columns: 1fr; } }

/* Declarations */
.pp-review { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 24px; margin: 0 0 10px; padding: 6px 18px; border: 1px solid var(--pp-line); border-radius: 12px; background: var(--pp-soft); }
.pp-review > div { display: flex; justify-content: space-between; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--pp-line); }
.pp-review > div:nth-last-child(-n + 1) { border-bottom: 0; }
.pp-review dt { color: var(--pp-muted); font-size: .88rem; }
.pp-review dd { min-width: 0; margin: 0; overflow: hidden; color: var(--pp-ink); font-weight: 600; text-align: right; text-overflow: ellipsis; white-space: nowrap; }
.pp-check { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 10px; padding: 14px 16px; border: 1px solid var(--pp-line); border-radius: 12px; color: var(--pp-ink); cursor: pointer; }
.pp-check:hover { border-color: #aebfd1; }
.pp-check:has(input:checked) { border-color: #bfe3d6; background: #f6fbf9; }
.pp-check.has-error { border-color: #f2c4bf; background: #fffbfa; }
.pp-declaration { margin: 0 0 16px; padding: 16px; border: 1px solid var(--pp-line); border-radius: 12px; background: var(--pp-soft); color: var(--pp-text); line-height: 1.75; }
.pp-declaration-actions { display: flex; justify-content: flex-end; gap: 8px; margin: -12px 0 22px; }
.pp-preview { padding: 18px; border: 1px solid var(--pp-line); border-radius: 12px; background: #fff; }
.pp-check input { width: 20px; height: 20px; flex: none; margin: 1px 0 0; accent-color: var(--pp-brand); cursor: pointer; }
.pp-sign { margin-top: 18px; }

/* Buttons */
.pp-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 46px; padding: 0 20px; border: 1px solid transparent; border-radius: 9px; font: inherit; font-size: .95rem; font-weight: 600; text-decoration: none; white-space: nowrap; cursor: pointer; }
.pp-btn--sm { min-height: 36px; padding: 0 14px; font-size: .86rem; }
.pp-btn--primary { background: var(--pp-brand); color: #fff; box-shadow: 0 3px 10px rgba(11, 127, 98, .16); }
.pp-btn--primary:hover { background: var(--pp-brand-dark); }
.pp-btn--ghost { border-color: #cfdbe7; background: #fff; color: var(--pp-ink); }
.pp-btn--ghost:hover { border-color: #aebfd1; background: var(--pp-soft); }
.pp-icon-btn { display: grid; width: 34px; height: 34px; flex: none; place-items: center; padding: 0; border: 1px solid transparent; border-radius: 9px; background: transparent; color: var(--pp-muted); cursor: pointer; }
.pp-icon-btn:hover { border-color: #f2c4bf; background: var(--pp-danger-soft); color: var(--pp-danger); transform: none !important; }
.pp-link { padding: 0; border: 0; background: none; color: var(--pp-brand); font: inherit; font-size: .84rem; font-weight: 600; cursor: pointer; }
.pp-link:hover { color: var(--pp-brand-dark); text-decoration: underline; transform: none !important; }
.pp-link--muted { color: var(--pp-muted); }
.pp-form__foot { position: sticky; bottom: 12px; z-index: 2; display: flex; align-items: center; gap: 12px; margin: 18px 0 0; padding: 12px; border: 1px solid #e3eaf3; border-radius: 12px; background: rgba(255, 255, 255, .97); box-shadow: 0 5px 18px rgba(23, 54, 95, .08); backdrop-filter: blur(8px); }
.pp-exit { text-decoration: none; }
.pp-spacer { flex: 1; }

/* Finished */
.pp-done { max-width: 620px; margin: 24px auto 0; padding: 40px 32px; text-align: center; }
.pp-done__icon { display: inline-grid; width: 64px; height: 64px; place-items: center; margin-bottom: 14px; border-radius: 50%; background: var(--pp-brand-soft); color: var(--pp-brand); }
.pp-done h2 { margin: 0 0 8px; font-size: 1.4rem; }
.pp-done p { margin: 0 auto 24px; max-width: 460px; color: var(--pp-muted); }
.pp-done__actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; }

/* Change requests */
.pp-requests { margin-top: 24px; padding: 22px 26px; }
.pp-requests h2 { margin: 0 0 12px; font-size: 1.05rem; }
.pp-requests ul { margin: 0; padding: 0; list-style: none; }
.pp-requests li { display: flex; align-items: center; gap: 14px; padding: 12px 0; border-top: 1px solid var(--pp-line); }
.pp-requests__main { display: flex; min-width: 0; flex: 1; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; }
.pp-requests__main strong { color: var(--pp-ink); }
.pp-requests__main small { flex-basis: 100%; color: var(--pp-muted); }
.pp-badge { padding: 3px 10px; border-radius: 99px; background: #fff3d6; color: #8a5a00; font-size: .78rem; font-weight: 700; }

/* Keep all five steps on one line without horizontal scrolling. */
@media (max-width: 1080px) {
  .pp--update-profile .pp-section--basic .pp-grid--identity { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .pp-steps__item { gap: 6px; padding: 6px; }
  .pp-steps__dot { width: 30px; height: 30px; }
  .pp-steps__text strong { font-size: .76rem; }
  .pp-steps__text small { display: none; }
  .pp-grid--identity { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .pp-grid--address { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .pp-grid--education { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .pp-grid--documents { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 760px) {
  .pp--update-profile .pp-section--basic .pp-grid--identity { grid-template-columns: 1fr; }
  .pp--update-profile.pp--step-family .pp-section--card > .pp-section__title { margin: -15px -15px 15px; padding: 12px 15px; }
  .pp { padding-top: 16px; }
  .pp-head { flex-direction: column; align-items: stretch; gap: 14px; }
  .pp-head h1 { font-size: 1.35rem; }
  .pp-progress { width: 100%; }
  .pp-progress__text { text-align: left; }
  .pp-steps__item { min-height: 48px; justify-content: center; gap: 4px; padding: 4px; }
  .pp-steps__item.is-current { min-height: 48px; }
  .pp-steps__text { display: none; }
  .pp-steps__item.is-current .pp-steps__text { display: grid; }
  .pp-steps__text strong { font-size: .66rem; }
  .pp-form { padding: 0; }
  .pp-form__head { margin-bottom: 18px; padding-bottom: 16px; }
  .pp-form__icon { display: none; }
  .pp-grid, .pp-grid--3, .pp-grid--child, .pp-grid--beneficiary, .pp-review { grid-template-columns: 1fr; }
  .pp-section--card { padding: 15px; }
  .pp-section__head { align-items: flex-start; }
  .pp-section__heading small { max-width: 270px; line-height: 1.4; }
  .pp-section__status, .pp-section__record { display: none; }
  .pp-row { padding: 14px; }
  .pp-row--inline { flex-direction: column; gap: 0; }
  .pp-row--inline > .pp-grid { width: 100%; }
  .pp-row__remove { align-self: flex-end; margin-top: 8px; }
  .pp-review > div:nth-last-child(-n + 1) { border-bottom: 0; }
  .pp-grid--documents { grid-template-columns: 1fr; }
  .pp-doc { gap: 12px; padding: 14px; }
  .pp-doc__head { flex-wrap: wrap; }
  .pp-doc__icon { width: 34px; height: 34px; }
  .pp-doc__heading { flex: 1; }
  .pp-doc__heading strong { font-size: .95rem; }
  .pp-doc__actions { width: 100%; justify-content: flex-end; margin-left: 0; }
  .pp-form__foot { bottom: 8px; gap: 8px; margin: 14px 0 0; padding: 9px; }
  .pp-form__foot .pp-btn { min-height: 42px; padding: 0 13px; }
  .pp-form__foot .pp-btn--primary { flex: 1; }
  .pp-requests { padding: 18px 16px; }
  .pp-requests li { flex-wrap: wrap; }
}
@media print {
  body * { visibility: hidden !important; }
  .pp-preview, .pp-preview * { visibility: visible !important; }
  .pp-preview { position: absolute; inset: 0 auto auto 0; display: block !important; width: 100%; border: 0; }
}
</style>
