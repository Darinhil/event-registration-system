import { describe, expect, it } from 'vitest'
import { actionLabel, actionTone, detailLines } from '../../src/utils/activityLabels'

describe('activity log wording', () => {
  it('describes known actions in plain words and keeps unknown ones readable', () => {
    expect(actionLabel('account.role_changed')).toBe('Changed a role')
    expect(actionLabel('gift.given')).toBe('Gave a gift')
    expect(actionLabel('something.new')).toBe('something.new')
  })

  it('groups actions by area for their colour', () => {
    expect(actionTone('finance_voucher.approve')).toBe('finance')
    expect(actionTone('check_in.created')).toBe('events')
    expect(actionTone('unknown.thing')).toBe('system')
  })

  it('shows changes as before and after, with role names and yes/no', () => {
    expect(detailLines({ role: { from: 'officer_3', to: 'manager' }, must_change_password: true, phone: { from: null, to: '012 345 678' } })).toEqual([
      { key: 'role', label: 'Role', from: 'Officer Level 3', to: 'Manager' },
      { key: 'must_change_password', label: 'Must choose a new password', value: 'Yes' },
      { key: 'phone', label: 'Phone', from: '—', to: '012 345 678' },
    ])
    expect(detailLines(null)).toEqual([])
  })
})
