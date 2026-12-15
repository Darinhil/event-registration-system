import { describe, expect, it } from 'vitest'
import { STAFF_ROLES, generatePassword, roleLabel, roleOf } from '../../src/utils/staffRoles'

describe('generatePassword', () => {
  it('makes 14 characters with an upper, a lower, a digit and a symbol', () => {
    for (let i = 0; i < 200; i++) {
      const password = generatePassword()
      expect(password).toHaveLength(14)
      expect(password).toMatch(/[A-Z]/)
      expect(password).toMatch(/[a-z]/)
      expect(password).toMatch(/[0-9]/)
      expect(password).toMatch(/[!@#$%*?]/)
    }
  })

  it('never uses characters people misread (0/O, 1/l/I)', () => {
    const all = Array.from({ length: 300 }, () => generatePassword()).join('')
    expect(all).not.toMatch(/[0O1lI]/)
  })

  it('does not repeat itself', () => {
    expect(new Set(Array.from({ length: 50 }, () => generatePassword())).size).toBe(50)
  })
})

describe('staff roles', () => {
  it('lists the seven roles the backend accepts, most access first', () => {
    expect(STAFF_ROLES.map((role) => role.value)).toEqual(['admin', 'event_admin', 'manager', 'officer_3', 'officer_2', 'officer_1', 'officer_0'])
  })

  it('names roles and falls back to the raw value', () => {
    expect(roleLabel('event_admin')).toBe('Event Admin')
    expect(roleLabel('something_new')).toBe('something_new')
    expect(roleOf('manager').access.approves).toBe(true)
  })
})
