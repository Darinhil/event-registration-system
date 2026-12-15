import { expect, test } from '@playwright/test'
import { API_URL } from '../../playwright.config.js'

// The main flows, in a real browser against the real backend (data: backend/database/seeders/E2eSeeder.php).
const PASSWORD = 'Example-Pass-123'

const signIn = async (page, email) => {
  await page.goto('/login')
  await page.locator('#login-identifier').fill(email)
  await page.locator('#login-password').fill(PASSWORD)
  await page.locator('#login-password').press('Enter')
  await page.waitForURL((url) => !url.pathname.startsWith('/login'))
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

test('a Manager only reaches the Personnel Portal', async ({ page }) => {
  await signIn(page, 'manager@example.com')
  await page.goto('/admin/admin-accounts')
  await expect(page).toHaveURL(/\/admin$/)
  await expect(page.locator('#admin-sidebar')).not.toContainText('All Events')
  await expect(page.locator('#admin-sidebar')).toContainText('Profile Management')
})

test('the gift desk gives one gift, refuses a second, and the log records it', async ({ page }) => {
  await signIn(page, 'master.admin@example.com')
  await page.goto('/admin/check-ins')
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

test('an attendee sees their checked-in pass and answers the photo question @phone', async ({ page }) => {
  await signIn(page, 'checked.in@example.com')
  const id = await page.evaluate(async (api) => {
    const response = await fetch(`${api}/me`, { headers: { Authorization: `Bearer ${localStorage.getItem('event_token')}`, Accept: 'application/json' } })
    return (await response.json()).data.registrations[0].id
  }, API_URL)
  await page.goto(`/registration/success?id=${id}`)
  await expect(page.locator('.rp-status')).toContainText('Checked in')
  await expect(page.locator('.rp-days li')).toHaveCount(2)

  // The gift desk records gifts, so only the photo question is asked.
  await expect(page.locator('.rp-ask__q')).toHaveCount(1)
  await page.locator('.rp-ask__choice', { hasText: 'Yes' }).click()
  await page.getByRole('button', { name: /Save answers/ }).click()
  await expect(page.locator('.rp-ask--done')).toContainText('Photos on social media')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)
})
