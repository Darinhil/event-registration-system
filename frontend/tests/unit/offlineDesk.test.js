import { createHash } from 'node:crypto'
import { describe, expect, it } from 'vitest'
import { sha256 } from '../../src/utils/sha256'
import { findGuest, searchGuests } from '../../src/utils/offlineDesk'

const php = (text) => createHash('sha256').update(text, 'utf8').digest('hex')

describe('sha256', () => {
  it('matches the server’s hash for passes, empty text, Khmer and long input', () => {
    for (const text of ['', 'abc', '7a70c53c-d9a5-4c38-9694-468e39dc3f9d', 'សុខា លេង', 'x'.repeat(1000)]) {
      expect(sha256(text)).toBe(php(text))
    }
  })
})

describe('finding a guest offline', () => {
  const token = '7a70c53c-d9a5-4c38-9694-468e39dc3f9d'
  const list = { guests: [
    { id: 1, code: 'GD-001', token_hash: php(token), name: 'Sokha Leng', phone: '012 345 678' },
    { id: 2, code: 'GD-002', token_hash: php('11111111-2222-3333-4444-555555555555'), name: 'Dara Chan', phone: '+855 98 765 432' },
  ] }

  it('recognises the pass QR, its JSON payload and the printed code', () => {
    expect(findGuest(list, token).id).toBe(1)
    expect(findGuest(list, token.toUpperCase()).id).toBe(1)
    expect(findGuest(list, JSON.stringify({ registration_id: 1, qr_token: token })).id).toBe(1)
    expect(findGuest(list, ' gd-002 ').id).toBe(2)
    expect(findGuest(list, 'GD-999')).toBeNull()
  })

  it('searches by name, code or phone however the phone is written', () => {
    expect(searchGuests(list, 'sokha').map((g) => g.id)).toEqual([1])
    expect(searchGuests(list, '098765432').map((g) => g.id)).toEqual([2])
    expect(searchGuests(list, '012345678').map((g) => g.id)).toEqual([1])
    expect(searchGuests(list, '')).toEqual([])
  })
})
