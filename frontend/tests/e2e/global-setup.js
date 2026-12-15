import { execFileSync } from 'node:child_process'
import { rmSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { E2E_DATABASE } from '../../playwright.config.js'

// A fresh database for every run: migrate it and load the test data (backend/database/seeders/E2eSeeder.php).
export default function globalSetup() {
  const backend = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..', 'backend')
  rmSync(E2E_DATABASE, { force: true })
  writeFileSync(E2E_DATABASE, '')
  const env = { ...process.env, APP_ENV: 'local', DB_CONNECTION: 'sqlite', DB_DATABASE: E2E_DATABASE }
  // Quiet unless it fails: errors still reach the console.
  execFileSync('php', ['artisan', 'migrate:fresh', '--seed', '--seeder=E2eSeeder', '--force'], { cwd: backend, env, stdio: ['ignore', 'ignore', 'inherit'] })
}
