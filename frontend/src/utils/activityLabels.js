// Plain-language wording for the activity log. Action names match ActivityLog::record() calls in the backend.
import { roleLabel } from './staffRoles'

export const ACTION_GROUPS = [
  { value: 'account.', label: 'Accounts', tone: 'accounts' },
  { value: 'registrant.', label: 'Registrants', tone: 'events' },
  { value: 'check_in.', label: 'Check-ins', tone: 'events' },
  { value: 'gift.', label: 'Gifts', tone: 'events' },
  { value: 'event.', label: 'Events', tone: 'events' },
  { value: 'finance_voucher.', label: 'Finance vouchers', tone: 'finance' },
  { value: 'finance_budget.', label: 'Finance budgets', tone: 'finance' },
  { value: 'contract.', label: 'Contracts', tone: 'people' },
  { value: 'team.', label: 'Teams', tone: 'people' },
  { value: 'position.', label: 'Positions', tone: 'people' },
  { value: 'settings.', label: 'System settings', tone: 'system' },
  { value: 'activity.', label: 'Activity log', tone: 'system' },
]

const ACTIONS = {
  'account.created': 'Created an account',
  'account.updated': 'Edited an account',
  'account.role_changed': 'Changed a role',
  'account.password_reset': 'Reset a password',
  'account.password_changed': 'Changed their own password',
  'account.password_reset_by_email': 'Reset their password with an emailed code',
  'account.two_factor_enabled': 'Turned on two-step sign-in',
  'account.two_factor_reset': 'Reset two-step sign-in',
  'account.backup_code_used': 'Signed in with a backup code',
  'account.assignment_changed': 'Changed a position or team authority',
  'team.created': 'Added a team',
  'team.updated': 'Changed a team',
  'team.deleted': 'Deleted a team',
  'position.created': 'Added a position',
  'position.updated': 'Changed a position',
  'position.deleted': 'Deleted a position',
  'account.deleted': 'Deleted an account',
  'account.signed_out_elsewhere': 'Signed out their other devices',
  'registrant.updated': 'Edited a registrant',
  'registrant.deleted': 'Deleted a registrant',
  'check_in.created': 'Checked someone in',
  'check_in.offline_list_saved': 'Saved a guest list for offline check-in',
  'gift.given': 'Gave a gift',
  'gift.undone': 'Undid a gift',
  'event.closed': 'Closed an event',
  'event.cancelled': 'Cancelled an event',
  'event.deleted': 'Deleted an event',
  'finance_voucher.prepare': 'Prepared a voucher',
  'finance_voucher.check': 'Checked a voucher',
  'finance_voucher.verify': 'Verified a voucher',
  'finance_voucher.approve': 'Approved a voucher',
  'finance_budget.check': 'Checked a budget',
  'finance_budget.review': 'Reviewed a budget',
  'finance_budget.approve': 'Approved a budget',
  'finance_budget.return': 'Returned a budget',
  'contract.created': 'Added a contract',
  'contract.updated': 'Edited a contract',
  'contract.deleted': 'Deleted a contract',
  'settings.updated': 'Changed system settings',
  'activity.exported': 'Exported the activity log',
}

export const actionLabel = (action) => ACTIONS[action] || action
export const actionTone = (action) => ACTION_GROUPS.find((group) => action.startsWith(group.value))?.tone || 'system'

const FIELDS = {
  role: 'Role', name: 'Name', phone: 'Phone', email: 'Email', must_change_password: 'Must choose a new password', backup_codes_left: 'Backup codes left', teams: 'Teams and authority', archived_at: 'Archived',
  event: 'Event', day: 'Day', self_check_in: 'Self check-in', gift: 'Gift', given_at: 'Given at',
  status: 'Status', registration_code: 'Registration code', registrations: 'Registrations removed',
  contract_type: 'Contract type', position: 'Position', department: 'Department', start_date: 'Start', end_date: 'End',
  salary: 'Salary', currency: 'Currency', file_name: 'File',
  site_name: 'Site name', registration_notice: 'Registration notice', maintenance_mode: 'Maintenance mode',
  person: 'Person filter', action: 'Action filter', from: 'From', to: 'To', q: 'Search',
}

const value = (key, raw) => {
  if (raw === null || raw === undefined || raw === '') return '—'
  if (typeof raw === 'boolean') return raw ? 'Yes' : 'No'
  if (key === 'role') return roleLabel(raw)
  if (key === 'given_at' && !Number.isNaN(Date.parse(raw))) return new Date(raw).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
  return typeof raw === 'object' ? JSON.stringify(raw) : String(raw)
}

/** [{ label, from?, to?, value? }] — a change shows from → to, anything else a single value. */
export const detailLines = (details = {}) => Object.entries(details || {}).map(([key, raw]) => (
  raw && typeof raw === 'object' && 'to' in raw
    ? { key, label: FIELDS[key] || key, from: value(key, raw.from), to: value(key, raw.to) }
    : { key, label: FIELDS[key] || key, value: value(key, raw) }
))
