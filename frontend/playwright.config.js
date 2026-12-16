import { defineConfig, devices } from '@playwright/test'
import { fileURLToPath } from 'node:url'
import { dirname, join } from 'node:path'

// Browser tests run against their own servers and a throwaway SQLite database, never the developer's.
const backend = join(dirname(fileURLToPath(import.meta.url)), '..', 'backend')
export const E2E_DATABASE = join(backend, 'database', 'e2e.sqlite').replaceAll('\\', '/')
export const API_URL = 'http://localhost:8010/api'
const serverEnv = { ...process.env, APP_ENV: 'local', APP_DEBUG: 'false', DB_CONNECTION: 'sqlite', DB_DATABASE: E2E_DATABASE, CACHE_STORE: 'array', MAIL_MAILER: 'array', TWO_FACTOR_ROLES: 'officer_0' }

export default defineConfig({
  testDir: 'tests/e2e',
  globalSetup: './tests/e2e/global-setup.js',
  // One worker: the tests share one database and the backend's sign-in rate limit.
  workers: 1,
  timeout: 90_000,
  expect: { timeout: 20_000 },
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: 'http://localhost:5180',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    // Locally the installed Chrome; in CI the browser Playwright installs.
    ...(process.env.CI ? {} : { channel: 'chrome' }),
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 900 } }, grepInvert: /@phone|@visual/ },
    { name: 'phone', use: { ...devices['Pixel 7'] }, grep: /@phone/ },
    // Screenshot comparisons for style work, run on request only (see tests/e2e/visual.spec.js).
    { name: 'visual', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 900 } }, grep: /@visual/ },
    { name: 'visual-phone', use: { ...devices['Pixel 7'] }, grep: /@visual/ },
  ],
  webServer: [
    { command: 'php artisan serve --port=8010', cwd: backend, url: 'http://127.0.0.1:8010/up', env: serverEnv, timeout: 120_000, reuseExistingServer: false },
    { command: 'npx vite --port 5180 --strictPort', url: 'http://localhost:5180', env: { ...process.env, VITE_API_URL: API_URL }, timeout: 120_000, reuseExistingServer: false },
  ],
})
