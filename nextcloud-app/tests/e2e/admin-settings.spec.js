// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test'
import { ADMIN_STATE, MOCK_MODEL, MOCK_REPLY } from './env.js'

test.use({ storageState: ADMIN_STATE })

/** A provider card on the admin page, by the provider's label. */
function card(page, label) {
	return page.locator('.provider-card').filter({ has: page.getByRole('radio', { name: label, exact: true }) })
}

test.describe('admin settings', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto('/settings/admin/aiquila')
		await expect(page.getByRole('heading', { name: 'AIquila', level: 2 })).toBeVisible()
	})

	test('the configured provider is the default, reachable, and passes the connection test', async ({ page }) => {
		const local = card(page, 'Local model')
		await expect(local.getByRole('radio', { name: 'Local model' })).toBeChecked()
		await expect(local).toContainText(MOCK_MODEL)
		// The health probe asks the mock for its models.
		await expect(local.getByRole('img', { name: 'Reachable, and the configured model is available.' })).toBeVisible()

		await local.getByRole('button', { name: 'Configure' }).click()
		await local.getByRole('button', { name: 'Test connection' }).click()
		const result = local.locator('.notecard')
		await expect(result).toContainText('Connection works')
		await expect(result).toContainText(MOCK_REPLY)
	})

	test('an unsaved endpoint has to be saved before the connection test', async ({ page }) => {
		const local = card(page, 'Local model')
		await local.getByRole('button', { name: 'Configure' }).click()
		const url = local.getByLabel('Endpoint URL', { exact: true })
		const button = local.getByRole('button', { name: 'Test connection' })
		const saved = await url.inputValue()

		await url.fill('http://127.0.0.1:9')
		await expect(button).toBeDisabled()
		await expect(local).toContainText('Save first, then test.')

		await url.fill(saved)
		await expect(button).toBeEnabled()
	})

	test('unsaved edits survive a reload of the provider list', async ({ page }) => {
		const local = card(page, 'Local model')
		await local.getByRole('button', { name: 'Configure' }).click()
		const url = local.getByLabel('Endpoint URL', { exact: true })
		await url.fill('http://127.0.0.1:9')

		const reloaded = page.waitForResponse((res) => res.url().includes('/api/admin/providers?refresh=1'))
		await local.getByRole('button', { name: 'Refresh models' }).click()
		await reloaded
		await expect(local.getByRole('button', { name: 'Refresh models' })).toBeEnabled()

		await expect(url).toHaveValue('http://127.0.0.1:9')
		await expect(local.getByRole('button', { name: 'Save', exact: true })).toBeEnabled()
	})

	test('a bad API key fails the connection test, and nothing is saved', async ({ page }) => {
		const deepseek = card(page, 'DeepSeek')
		const statusBefore = await deepseek.locator('.provider-card__status').textContent()
		await deepseek.getByRole('button', { name: 'Configure' }).click()
		await deepseek.getByLabel('API key', { exact: true }).fill('sk-e2e-not-a-real-key')
		await deepseek.getByRole('button', { name: 'Test connection' }).click()
		// Rejected, or unreachable without internet access: an error either way,
		// never "Connection works".
		const result = deepseek.locator('.notecard')
		await expect(result).toBeVisible({ timeout: 45_000 })
		await expect(result).not.toContainText('Connection works')
		await expect(deepseek.locator('.notecard--error')).toBeVisible()

		// Testing a key does not store it.
		await page.reload()
		await expect(card(page, 'DeepSeek').locator('.provider-card__status')).toHaveText(statusBefore)
	})

	test('a link to another tab switches to it while the page is open', async ({ page }) => {
		const tab = (name) => page.getByRole('group', { name: 'Settings sections' }).getByRole('radio', { name, exact: true })
		await expect(tab('Providers')).toBeChecked()

		// Only the hash differs, so the browser does not load the page again.
		await page.goto('/settings/admin/aiquila#prompts')
		await expect(tab('Prompts')).toBeChecked()

		// Selecting a tab updates the hash, and a link still works after it.
		await tab('MCP servers').check({ force: true })
		await expect(page).toHaveURL(/#mcp$/)
		await page.goto('/settings/admin/aiquila#usage')
		await expect(tab('Usage')).toBeChecked()
	})
})

test('the setup checks run, and AIquila reports no buffered streaming', async ({ page }) => {
	await page.goto('/settings/admin/overview')
	await expect(page.getByRole('heading', { name: /Security & setup warnings/ })).toBeVisible()
	// The checks run after the page loads; results replace the spinner when they are done.
	await expect(page.getByRole('list', { name: /^Setup (errors|warnings|recommendations)$/ })
		.or(page.getByText(/All checks passed/))
		.first()).toBeVisible({ timeout: 60_000 })

	// A failed probe is an "info": the stack cannot always reach itself. A
	// warning means the probe got through and saw the reply buffered or compressed.
	const problems = page.getByRole('list', { name: /Setup (errors|warnings)/ })
	await expect(problems.getByRole('listitem').filter({ hasText: 'AIquila streaming responses' })).toHaveCount(0)
})
