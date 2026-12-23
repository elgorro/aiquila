// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test'
import { ADMIN, ADMIN_PASSWORD, ADMIN_STATE, MOCK_URL, userApiHeaders } from './env.js'
import { api, unique } from './helpers.js'

test.use({ storageState: ADMIN_STATE })

const adminHeaders = userApiHeaders(ADMIN, ADMIN_PASSWORD)

let server

test.beforeEach(async () => {
	server = await api('POST', '/admin/mcp-servers', {
		displayName: unique('E2E OAuth server'),
		url: `${MOCK_URL}/mcp`,
		authType: 'oauth2',
	}, adminHeaders)
})

test.afterEach(async () => {
	await api('DELETE', `/admin/mcp-servers/${server.id}`, undefined, adminHeaders)
})

/**
 * Clicks Authenticate. The authorize page is on the Docker network, out of the
 * browser's reach, so this answers for it: straight back to the redirect URI,
 * from another origin, as a real authorization server does.
 */
async function signIn(page, response) {
	await page.route(`${MOCK_URL}/authorize?**`, async (route) => {
		const request = new URL(route.request().url()).searchParams
		const back = new URL(request.get('redirect_uri'))
		for (const [key, value] of Object.entries({ ...response, state: request.get('state') })) {
			back.searchParams.set(key, value)
		}
		await route.fulfill({
			contentType: 'text/html',
			body: `<!DOCTYPE html><script>location.replace(${JSON.stringify(back.href)})</script>`,
		})
	})
	await page.goto('/settings/admin/aiquila#mcp')
	await entry(page).getByRole('button', { name: 'Edit' }).click()
	await page.getByRole('dialog').getByRole('button', { name: 'Authenticate' }).click()
}

function entry(page) {
	return page.locator('.mcp-server').filter({ hasText: server.display_name })
}

test('signing in to an MCP server returns to the settings page', async ({ page }) => {
	await signIn(page, { code: 'e2e-code' })

	await expect(page.getByText('Signed in to the MCP server.')).toBeVisible()
	await expect(entry(page)).toContainText('OAuth: OK')
	// The result is shown once: it is gone from the URL and after a reload.
	await expect(page).toHaveURL(/\/settings\/admin\/aiquila#mcp$/)
	await page.reload()
	await expect(entry(page)).toContainText('OAuth: OK')
	await expect(page.getByText('Signed in to the MCP server.')).toHaveCount(0)
})

test('a refused sign-in returns to the settings page with a log reference', async ({ page }) => {
	await signIn(page, { error: 'access_denied' })

	await expect(page.getByText(/Signing in to the MCP server failed\..*reference [0-9a-f]{8}/)).toBeVisible()
	await expect(entry(page)).toContainText('OAuth: not authenticated')
})
