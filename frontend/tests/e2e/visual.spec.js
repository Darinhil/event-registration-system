import { expect, test } from '@playwright/test'
import { API_URL } from '../../playwright.config.js'

// Before/after screenshots of the main pages, for style changes: take the baseline with
// `npx playwright test --project=visual --update-snapshots`, change the CSS, then run
// `npx playwright test --project=visual` to see every page that moved. The pages show today's
// dates, so baselines are for one working session and are not committed.
const PAGES = {
  guest: ['/', '/login', '/account/register'],
  'master.admin@example.com': [
    '/admin', '/admin/events', '/admin/events/1', '/admin/events/1/form-builder', '/admin/users?event=1', '/admin/check-ins?event=2',
    '/admin/reports', '/admin/admin-accounts', '/admin/activity', '/admin/settings', '/admin/profile', '/admin/personnel-profile',
    '/admin/personnel-profile?section=time-management', '/admin/personnel-profile?section=finance-management',
  ],
  'manager@example.com': ['/admin'],
  'checked.in@example.com': ['/me', '/registration/success?id=1', '/profile'],
}

const tokens = {}
const signInAs = async (page, request, email) => {
  if (email === 'guest') return
  if (!tokens[email]) {
    const response = await request.post(`${API_URL}/auth/login`, { data: { identifier: email, password: 'Example-Pass-123' }, headers: { Accept: 'application/json' } })
    tokens[email] = await response.json()
  }
  const { token, data } = tokens[email]
  // One signed-in device on every run, so the profile page's device list is the same each time.
  await request.delete(`${API_URL}/me/sessions/others`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } })
  await page.addInitScript(([t, u]) => { localStorage.setItem('event_token', t); localStorage.setItem('event_user', u) }, [token, JSON.stringify(data)])
}

for (const [who, paths] of Object.entries(PAGES)) {
  for (const path of paths) {
    test(`${who} ${path} @visual`, async ({ page, request }) => {
      await signInAs(page, request, who)
      await page.goto(path)
      await page.waitForLoadState('networkidle')
      // Spinners and skeletons gone, fonts loaded.
      await expect(page.locator('[aria-busy="true"], .aa-skeleton, .al-spinner')).toHaveCount(0, { timeout: 30_000 })
      await page.evaluate(() => document.fonts.ready)
      // QR codes are new random passes on every run, and sign-in times change: covered, not compared.
      const mask = [page.locator('canvas'), page.locator('.pf-devices__list')]
      await expect(page).toHaveScreenshot({ fullPage: true, maxDiffPixelRatio: 0.002, timeout: 30_000, mask })
    })
  }
}
