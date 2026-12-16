import { createHmac } from 'node:crypto'

// The code an authenticator app shows for a base32 key (RFC 6238, as backend/app/Support/Totp.php).
const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'

const base32Decode = (text) => {
  const bits = text.replace(/[\s=]/g, '').toUpperCase().split('').map((char) => ALPHABET.indexOf(char).toString(2).padStart(5, '0')).join('')
  return Buffer.from(bits.match(/.{8}/g).map((byte) => parseInt(byte, 2)))
}

export const totp = (secret, time = Date.now()) => {
  const counter = Buffer.alloc(8)
  counter.writeBigUInt64BE(BigInt(Math.floor(time / 1000 / 30)))
  const hash = createHmac('sha1', base32Decode(secret)).update(counter).digest()
  const offset = hash[19] & 0x0f
  return String((hash.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, '0')
}
