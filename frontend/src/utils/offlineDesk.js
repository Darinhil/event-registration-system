// Offline check-in: the event's guest list and the scans made without a connection, kept on this device
// (IndexedDB) until they are uploaded. A list is deleted once its event is over and nothing is waiting.
import { sha256 } from './sha256'

const DB_NAME = 'llc-checkin-desk'
let opening

const open = () => {
  opening ??= new Promise((resolve, reject) => {
    const request = indexedDB.open(DB_NAME, 1)
    request.onupgradeneeded = () => {
      const db = request.result
      db.createObjectStore('lists', { keyPath: 'eventId' })
      db.createObjectStore('queue', { keyPath: 'client_id' }).createIndex('eventId', 'eventId')
    }
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => { opening = null; reject(request.error) }
  })
  return opening
}
const run = async (store, mode, work) => {
  const db = await open()
  return new Promise((resolve, reject) => {
    const tx = db.transaction(store, mode)
    const result = work(tx.objectStore(store))
    tx.oncomplete = () => resolve(result?.result)
    tx.onerror = () => reject(tx.error)
  })
}

export const saveGuestList = (eventId, payload) => run('lists', 'readwrite', (store) => store.put({ eventId: String(eventId), ...payload }))
export const getGuestList = (eventId) => run('lists', 'readonly', (store) => store.get(String(eventId)))
export const savedGuestLists = () => run('lists', 'readonly', (store) => store.getAll())
export const queueScan = (scan) => run('queue', 'readwrite', (store) => store.put({ ...scan, eventId: String(scan.eventId) }))
export const queuedScans = (eventId) => run('queue', 'readonly', (store) => (eventId ? store.index('eventId').getAll(String(eventId)) : store.getAll()))
export const removeScans = (clientIds) => run('queue', 'readwrite', (store) => clientIds.forEach((id) => store.delete(id)))

/** Guest lists of events that are over and have nothing left to upload. */
export const forgetFinishedLists = async () => {
  const lists = await run('lists', 'readonly', (store) => store.getAll())
  const waiting = new Set((await queuedScans()).map((scan) => scan.eventId))
  const finished = lists.filter((list) => list.event?.ends_at && new Date(list.event.ends_at) < new Date() && !waiting.has(list.eventId))
  if (finished.length) await run('lists', 'readwrite', (store) => finished.forEach((list) => store.delete(list.eventId)))
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

/** The guest a scanned QR or typed code belongs to: the pass QR (its token), the JSON payload, or the printed code. */
export const findGuest = (list, credential) => {
  let value = String(credential || '').trim()
  if (!value || !list) return null
  try {
    const payload = JSON.parse(value)
    if (payload && typeof payload === 'object') value = String(payload.qr_token || payload.registration_code || '')
  } catch { /* a plain code */ }
  if (UUID.test(value)) {
    const hashes = new Set([sha256(value), sha256(value.toLowerCase())])
    return list.guests.find((guest) => hashes.has(guest.token_hash)) || null
  }
  const code = value.toUpperCase()
  return list.guests.find((guest) => String(guest.code || '').toUpperCase() === code) || null
}

/** Guests whose name, code or phone matches, as the online desk search does. */
export const searchGuests = (list, query) => {
  const text = String(query || '').trim().toLowerCase()
  const digits = text.replace(/\D/g, '').replace(/^855/, '0').replace(/^(?!0)/, '0')
  if (!text || !list) return []
  return list.guests.filter((guest) => String(guest.name || '').toLowerCase().includes(text)
    || String(guest.code || '').toLowerCase() === text
    || (digits.length >= 6 && String(guest.phone || '').replace(/\D/g, '').replace(/^855/, '0').endsWith(digits.slice(-8)))).slice(0, 20)
}

export const newScanId = () => (globalThis.crypto?.randomUUID?.() || `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`)
