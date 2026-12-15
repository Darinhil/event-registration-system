// Staff roles as the app enforces them. Keep in sync with User::STAFF_ROLES (backend) and stores/auth.js.
// Event pages are for Master Admins and Event Admins only; every staff role gets the Personnel Portal.
const PORTAL_ONLY = 'Personnel Portal only: their own profile, leave, timesheets and requests. The level is kept on the account for your records.'

// `access` feeds the role guide: what each role reaches, as enforced by the API's gates and approval rules.
const OFFICER_ACCESS = { events: 'No event pages', approves: false, finance: 'Prepares their own', settings: false }
export const STAFF_ROLES = [
  { value: 'admin', label: 'Master Admin', group: 'full', description: 'Everything: every event, every admin account and the system settings. Acts as HR in the Personnel Portal and gives final approval on finance vouchers.', access: { events: 'Every event', approves: true, finance: 'Final approval', settings: true } },
  { value: 'event_admin', label: 'Event Admin', group: 'events', description: 'Creates and runs their own events — registration forms, attendees, check-in and reports — and uses the Personnel Portal.', access: { events: 'Their own events', approves: false, finance: 'Verifies', settings: false } },
  { value: 'manager', label: 'Manager', group: 'portal', description: 'Personnel Portal, and approves leave, overtime and other requests sent to them. No event pages.', access: { events: 'No event pages', approves: true, finance: 'Checks', settings: false } },
  { value: 'officer_3', label: 'Officer Level 3', group: 'portal', description: PORTAL_ONLY, access: OFFICER_ACCESS },
  { value: 'officer_2', label: 'Officer Level 2', group: 'portal', description: PORTAL_ONLY, access: OFFICER_ACCESS },
  { value: 'officer_1', label: 'Officer Level 1', group: 'portal', description: PORTAL_ONLY, access: OFFICER_ACCESS },
  { value: 'officer_0', label: 'Officer Level 0', group: 'portal', description: PORTAL_ONLY, access: OFFICER_ACCESS },
]

export const ROLE_GROUPS = [
  { value: 'full', label: 'Full access' },
  { value: 'events', label: 'Their own events' },
  { value: 'portal', label: 'Personnel Portal only' },
]

export const roleOf = (value) => STAFF_ROLES.find((role) => role.value === value)
export const roleLabel = (value) => roleOf(value)?.label || value

export const MASTER_ADMIN_WARNING = 'Master Admins can change every event, every account and the system settings. Only choose this if your manager agreed.'

// A password people can read out or type: no look-alike characters (0/O, 1/l/I), one of each kind.
const SETS = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%*?']
export const generatePassword = (length = 14) => {
  const random = (max) => crypto.getRandomValues(new Uint32Array(1))[0] % max
  const pick = (set) => set[random(set.length)]
  const all = SETS.join('')
  const chars = [...SETS.map(pick), ...Array.from({ length: length - SETS.length }, () => pick(all))]
  for (let i = chars.length - 1; i > 0; i--) { const j = random(i + 1); [chars[i], chars[j]] = [chars[j], chars[i]] }
  return chars.join('')
}
