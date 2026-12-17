import { expect, test } from '@playwright/test'
import { API_URL } from '../../playwright.config.js'
import { totp } from './totp.js'

// The main flows, in a real browser against the real backend (data: backend/database/seeders/E2eSeeder.php).
const PASSWORD = 'Example-Pass-123'
const TWO_STEP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' // E2eSeeder::TWO_STEP_SECRET

const signIn = async (page, email) => {
  await page.goto('/login')
  await page.locator('#login-identifier').fill(email)
  await page.locator('#login-password').fill(PASSWORD)
  await page.locator('#login-password').press('Enter')
  await page.waitForURL((url) => !url.pathname.startsWith('/login'))
  // The test server answers one request at a time: let the landing page finish its requests, or the next
  // page's requests wait behind them and can pass the app's 15-second limit on a slow machine.
  await page.waitForLoadState('networkidle')
}

test('a Master Admin sees every account, sorted by role, with the role guide', async ({ page }) => {
  await signIn(page, 'master.admin@example.com')
  await page.goto('/admin/admin-accounts')
  const roles = page.locator('.aa-table tbody .aa-role')
  await expect(roles.first()).toHaveText('Master Admin')
  await expect(roles.last()).toHaveText('Officer Level 0')
  await page.getByRole('button', { name: 'What can each role do?' }).click()
  await expect(page.locator('dialog[open] .aa-guide-role')).toHaveCount(7)
})

test('forgot password: the email carries over, a code is asked for, and a wrong one is refused @phone', async ({ page }) => {
  await page.goto('/login')
  await page.waitForLoadState('networkidle') // see signIn
  await page.locator('#login-identifier').fill('attendee@example.com')
  await page.getByRole('button', { name: 'Forgot password?' }).click()
  await expect(page.locator('#fp-email')).toHaveValue('attendee@example.com')
  await page.getByRole('button', { name: 'Send code' }).click()

  // The test server keeps emails to itself, so try a wrong code.
  await expect(page.locator('#fp-title')).toHaveText('Check your email')
  await expect(page.getByRole('button', { name: /Send a new code in \d+s/ })).toBeDisabled()
  await page.locator('#fp-code').fill('000000')
  await page.locator('#fp-password').fill('A-brand-new-pass-1')
  await page.locator('#fp-password-confirm').fill('A-brand-new-pass-1')
  await page.getByRole('button', { name: 'Change password and sign in' }).click()
  await expect(page.locator('#fp-code-error')).toContainText('You have 4 tries left')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)
})

test('two-step sign-in: setting up the app shows backup codes once, then the code is asked at every sign-in', async ({ page }) => {
  // The test server asks two-step sign-in of Officer Level 0 (E2eSeeder explains why).
  await page.goto('/login')
  await page.locator('#login-identifier').fill('officer0@example.com')
  await page.locator('#login-password').fill(PASSWORD)
  await page.locator('#login-password').press('Enter')
  await expect(page.locator('#au-title')).toHaveText('Set up two-step sign-in')
  await expect(page.locator('.tf-qr svg')).toBeVisible()

  await page.getByText('Can’t scan it? Type this key instead').click()
  const secret = (await page.locator('.tf-secret').textContent()).replace(/\s/g, '')
  await page.locator('#tf-code').fill(totp(secret))
  await page.getByRole('button', { name: 'Turn on and sign in' }).click()
  await expect(page.locator('#au-title')).toHaveText('Save your backup codes')
  await expect(page.locator('.tf-codes li')).toHaveCount(8)
  await page.getByRole('button', { name: /I’ve saved them/ }).click()
  await expect(page).toHaveURL(/\/admin/)
})

test('two-step sign-in: a Master Admin with the app on needs the current code', async ({ page }) => {
  await page.goto('/login')
  await page.locator('#login-identifier').fill('two.step@example.com')
  await page.locator('#login-password').fill(PASSWORD)
  await page.locator('#login-password').press('Enter')
  await expect(page.locator('#au-title')).toHaveText('Two-step sign-in')

  const right = totp(TWO_STEP_SECRET)
  await page.locator('#tf-code').fill(right === '000000' ? '111111' : '000000')
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await expect(page.locator('.tf .au-alert')).toContainText('That code isn’t right')
  await page.locator('#tf-code').fill(totp(TWO_STEP_SECRET))
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await expect(page).toHaveURL(/\/admin/)
  await expect(page.locator('#admin-sidebar')).toContainText('All Events')
})

test('a Master Admin assigns a position and team authority, and the team chain shows it', async ({ page }) => {
  await signIn(page, 'master.admin@example.com')
  await page.goto('/admin/admin-accounts')
  const row = page.locator('.aa-table tbody tr', { hasText: 'Officer Level 1 Example' })
  await expect(row.locator('.aa-col-org')).toContainText('Not in a team')
  await row.getByRole('button', { name: /Assign Officer Level 1/ }).click()

  const dialog = page.locator('dialog.as[open]')
  await dialog.locator('#as-position').selectOption({ label: 'Officer' })
  await dialog.getByRole('button', { name: 'Add a team' }).click()
  await dialog.locator('.as-row select').selectOption({ label: 'CREFA' })
  await dialog.locator('.as-check', { hasText: 'Verifier' }).click()
  await dialog.getByRole('button', { name: 'Save' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(row.locator('.aa-col-org')).toContainText('Officer')
  await expect(row.locator('.aa-team-chip')).toHaveText('CREFAVerifier')

  await page.getByRole('button', { name: 'Teams & approvals' }).click()
  const crefa = page.locator('.og-team', { has: page.locator('h3', { hasText: /^CREFA$/ }) })
  await expect(crefa.locator('.og-chain li').nth(3)).toContainText('Officer Level 1 Example')
  await expect(crefa.locator('.og-chain li.is-empty')).toHaveCount(4)
})

test('a budget goes to its team’s Checker, not to the person who sent it', async ({ page, request }) => {
  // A Master Admin puts Officer 3 in AWR as Maker and Officer 2 as Checker.
  const master = await (await request.post(`${API_URL}/auth/login`, { data: { identifier: 'master.admin@example.com', password: PASSWORD }, headers: { Accept: 'application/json' } })).json()
  const headers = { Authorization: `Bearer ${master.token}`, Accept: 'application/json' }
  const accounts = (await (await request.get(`${API_URL}/admin/admin-accounts`, { headers })).json()).data
  const teams = (await (await request.get(`${API_URL}/admin/organisation`, { headers })).json()).data.teams
  const awr = teams.find((team) => team.name === 'AWR').id
  for (const [email, authority] of [['officer3@example.com', 'maker'], ['officer2@example.com', 'checker']]) {
    const id = accounts.find((account) => account.email === email).id
    expect((await request.put(`${API_URL}/admin/admin-accounts/${id}/assignment`, { data: { position_id: null, teams: [{ team_id: awr, authorities: [authority] }] }, headers })).status()).toBe(200)
  }

  await signIn(page, 'officer3@example.com')
  await page.goto('/admin/personnel-profile?section=finance-management')
  await page.locator('.finance-budget-fields select').nth(1).selectOption({ label: 'AWR' })
  await page.locator('.finance-budget-line input').first().fill('Workshop venue')
  await page.locator('.finance-budget-line input[type="number"]').first().fill('300')
  await page.getByRole('button', { name: /Submit for checking/ }).click()
  await expect(page.locator('.finance-feedback')).toContainText('Waiting for a Checker in AWR')
  await expect(page.getByRole('button', { name: /Mark checked/ })).toHaveCount(0)

  await page.evaluate(() => localStorage.clear())
  await signIn(page, 'officer2@example.com')
  await page.goto('/admin/personnel-profile?section=finance-management')
  const record = page.locator('.finance-budget-record', { hasText: 'AWR' })
  await expect(record).toContainText('Your turn to sign')
  await record.click()
  await page.getByRole('button', { name: /Mark checked/ }).click()
  await expect(page.locator('.finance-feedback')).toContainText('Budget checked')
})

test('a staff member sends a travel application for two people and their manager can read it', async ({ page }) => {
  await signIn(page, 'officer1@example.com')
  await page.goto('/admin/personnel-profile?section=travel-application')
  await page.locator('#tr-purpose').fill('Climate workshop')
  await page.locator('#tr-project').fill('CREFA')
  for (const [index, name] of [[1, 'Dara Sok'], [2, 'Sophea Chan']]) {
    await page.getByLabel(`Staff member ${index} full name`).fill(name)
    await page.getByLabel(`Staff member ${index} destination`).fill('Siem Reap')
    await page.getByLabel(`Staff member ${index} departure date`).fill('01/02/2030')
    await page.getByLabel(`Staff member ${index} departure date`).blur()
    await page.getByLabel(`Staff member ${index} return date`).fill('03/02/2030')
    await page.getByLabel(`Staff member ${index} return date`).blur()
  }
  await page.locator('label', { hasText: 'Office Car' }).locator('input').check()
  const manager = await page.locator('#rq-approver option', { hasText: 'Manager Example' }).getAttribute('value')
  await page.locator('#rq-approver').selectOption(manager)
  await page.getByRole('button', { name: 'Submit application' }).click()
  // Accepted by the server (it used to expect the older form's fields).
  await expect(page.getByText('Siem Reap · 1 Feb 2030 · 2 people')).toBeVisible()

  await page.evaluate(() => localStorage.clear())
  await signIn(page, 'manager@example.com')
  await page.goto('/admin/personnel-profile?section=my-requests')
  await page.getByRole('button', { name: /To approve/ }).click()
  await page.locator('tr', { hasText: 'Siem Reap · 1 Feb 2030 · 2 people' }).getByRole('button', { name: 'Review' }).click()
  await expect(page.locator('.mr-lines')).toContainText('Sophea Chan → Siem Reap, 1 Feb 2030 – 3 Feb 2030')
})

test('a Manager only reaches the Personnel Portal', async ({ page }) => {
  await signIn(page, 'manager@example.com')
  await page.goto('/admin/admin-accounts')
  await expect(page).toHaveURL(/\/admin$/)
  await expect(page.locator('#admin-sidebar')).not.toContainText('All Events')
  await expect(page.locator('#admin-sidebar')).toContainText('Profile Management')
})

test('the gift desk gives one gift, refuses a second, and the log records it', async ({ page }) => {
  await signIn(page, 'master.admin@example.com')
  // The finished forum (event 1 in the fresh test database) has the gift desk.
  await page.goto('/admin/check-ins?event=1')
  await page.getByRole('button', { name: /Gift desk/ }).click()
  await page.locator('.ck-modes').getByRole('button', { name: 'Enter ID' }).click()

  const lookUp = async () => {
    await page.locator('#ck-code').fill('EXAMPLE-CHECKED-IN-1')
    await page.getByRole('button', { name: 'Look up' }).click()
  }
  await lookUp()
  await page.getByRole('button', { name: 'Give gift' }).click()
  await expect(page.locator('.ck-success')).toContainText('Tote bag given to Checked-in Example')

  await page.getByRole('button', { name: /Next attendee|Scan next/ }).click()
  await lookUp()
  await expect(page.locator('.ck-person')).toContainText('Already received at')
  await expect(page.getByRole('button', { name: 'Give gift' })).toHaveCount(0)

  await page.goto('/admin/activity')
  await expect(page.locator('.al-table')).toContainText('Gave a gift')
})

test('after an event, organisers see who didn’t come and who keeps missing events', async ({ page }) => {
  await signIn(page, 'master.admin@example.com')
  // The finished forum (event 1): Checked-in Example came, Often Away also missed an older workshop.
  await page.goto('/admin/users?event=1')
  const tabs = page.locator('.at-attendance__tab')
  await expect(tabs).toHaveText([/Everyone\s*2/, /Checked in\s*1/, /No-shows\s*1/])
  await expect(page.locator('.at-attendance__rate')).toContainText('50%')

  await tabs.filter({ hasText: 'No-shows' }).click()
  const rows = page.locator('.at-table--reference tbody tr')
  await expect(rows).toHaveCount(1)
  await expect(rows.first()).toContainText('Often Away')
  await expect(rows.first().locator('.at-flag--no-show')).toHaveText('No-show')
  await expect(rows.first().locator('.at-flag--repeat')).toHaveText('Missed 2 of last 2')

  await rows.first().getByRole('button', { name: 'View Often Away' }).click()
  await expect(page.locator('.at-repeat-note')).toContainText('Missed all of their last 2 events')
})

test('an attendee sees their checked-in pass and answers the photo question @phone', async ({ page }) => {
  await signIn(page, 'checked.in@example.com')
  const id = await page.evaluate(async (api) => {
    const response = await fetch(`${api}/me`, { headers: { Authorization: `Bearer ${localStorage.getItem('event_token')}`, Accept: 'application/json' } })
    return (await response.json()).data.registrations[0].id
  }, API_URL)
  await page.goto(`/registration/success?id=${id}`)
  await expect(page.locator('.rp-status')).toContainText('Checked in')
  await expect(page.locator('.rp-days li')).toHaveCount(2)
  // Waiting for their tote bag, or already given it if the gift desk test ran first.
  await expect(page.locator('.rp-gift')).toContainText(/tote bag at the gift desk|Tote bag received/)

  // The gift desk records gifts, so only the photo question is asked.
  await expect(page.locator('.rp-ask__q')).toHaveCount(1)
  await page.locator('.rp-ask__choice', { hasText: 'Yes' }).click()
  await page.getByRole('button', { name: /Save answers/ }).click()
  await expect(page.locator('.rp-ask--done')).toContainText('Can photos of you at this event be posted on our social media?')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)
})

test('the desk keeps checking people in without internet and uploads when it is back', async ({ page, context }) => {
  await signIn(page, 'master.admin@example.com')
  // The event happening today (event 2 in the fresh test database).
  await page.goto('/admin/check-ins?event=2')
  await page.getByRole('button', { name: 'Prepare for offline' }).click()
  await expect(page.locator('.ck-offline-card__ready')).toContainText('3 guests')

  await context.setOffline(true)
  await expect(page.locator('.ck-offline')).toContainText('You’re offline')
  await page.locator('.ck-modes').getByRole('button', { name: 'Enter ID' }).click()
  await page.locator('#ck-code').fill('live-2')
  await page.getByRole('button', { name: 'Look up' }).click()
  await expect(page.locator('#ck-person-name')).toHaveText('Live Guest Two')
  await page.locator('.ck-consent__choice', { hasText: 'Yes, I agree' }).click()
  await page.getByRole('button', { name: 'Confirm check-in' }).click()
  await expect(page.locator('.ck-success')).toContainText('Saved on this device')
  await expect(page.locator('.ck-offline-card__queue')).toContainText('1 scan waiting')

  await context.setOffline(false)
  await expect(page.locator('.ck-offline-card__done')).toContainText('1 offline check-in uploaded', { timeout: 30_000 })
  await expect(page.locator('.ck-log')).toContainText('Live Guest Two', { timeout: 15_000 })
  await expect(page.locator('.ck-offline-card__queue')).toHaveCount(0)
})

test('an organiser writes their own question after check-in and the attendee answers it', async ({ page, request }) => {
  await signIn(page, 'master.admin@example.com')
  // Today's event (event 2): switch the questions on, start from the standard pair, add a multiple-choice one.
  await page.goto('/admin/events/2/form-builder')
  await page.getByRole('button', { name: /^Settings/ }).click()
  await page.getByText('Ask questions after check-in').click()
  await page.getByRole('button', { name: 'Write your own questions' }).click()
  await page.getByRole('button', { name: 'Add a question' }).click()
  const added = page.locator('.fb-q').last()
  await added.locator('select').selectOption('choice')
  await added.locator('input.fb-input').first().fill('Which session was most useful?')
  await added.locator('textarea').fill(['Morning', 'Afternoon'].join(String.fromCharCode(10)))
  await added.locator('textarea').blur()
  await page.getByRole('button', { name: 'Save changes' }).click()
  await expect(page.getByRole('button', { name: 'Save changes' })).toBeDisabled()

  // Saved for real: reload and it is still there (the Settings tab used to lose every change).
  await page.reload()
  await page.getByRole('button', { name: /^Settings/ }).click()
  await expect(page.locator('.fb-q')).toHaveCount(3)

  // Staff check Live Guest Three in; then they answer on their pass.
  const staff = await (await request.post(`${API_URL}/auth/login`, { data: { identifier: 'master.admin@example.com', password: PASSWORD }, headers: { Accept: 'application/json' } })).json()
  expect((await request.post(`${API_URL}/check-ins`, { data: { credential: 'LIVE-3' }, headers: { Authorization: `Bearer ${staff.token}`, Accept: 'application/json' } })).status()).toBe(201)
  await page.evaluate(() => localStorage.clear())
  await signIn(page, 'live3@example.com')
  const id = await page.evaluate(async (api) => {
    const response = await fetch(`${api}/me`, { headers: { Authorization: `Bearer ${localStorage.getItem('event_token')}`, Accept: 'application/json' } })
    return (await response.json()).data.registrations[0].id
  }, API_URL)
  await page.goto(`/registration/success?id=${id}`)
  await expect(page.locator('.rp-ask__q')).toHaveCount(3)
  const [photo, gift, session] = [page.locator('.rp-ask__q').nth(0), page.locator('.rp-ask__q').nth(1), page.locator('.rp-ask__q').nth(2)]
  await photo.locator('.rp-ask__choice', { hasText: 'Yes' }).click()
  await gift.locator('.rp-ask__choice', { hasText: 'No' }).click()
  // The choices sit under the question, inside its card (they once slid beside the question title).
  const [card, choice] = await Promise.all([session.boundingBox(), session.locator('.rp-ask__choice').first().boundingBox()])
  expect(choice.x + choice.width).toBeLessThanOrEqual(card.x + card.width)
  await session.locator('.rp-ask__choice', { hasText: 'Afternoon' }).click()
  await page.getByRole('button', { name: /Save answers/ }).click()
  await expect(page.locator('.rp-ask--done')).toContainText('Which session was most useful?')
  await expect(page.locator('.rp-ask--done')).toContainText('Afternoon')
})
