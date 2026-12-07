// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request, test } from '@playwright/test'
import { BASE_URL, MOCK_REPLY, USER, userApiHeaders } from './env.js'

const FILE = 'e2e-notes.txt'

test.beforeAll(async () => {
	const dav = await request.newContext({ baseURL: BASE_URL, extraHTTPHeaders: userApiHeaders() })
	const res = await dav.put(`/remote.php/dav/files/${USER}/${FILE}`, {
		data: 'Meeting notes: ship the E2E suite on Friday.\n',
		headers: { 'Content-Type': 'text/plain' },
	})
	expect(res.ok(), `upload of ${FILE}: HTTP ${res.status()}`).toBeTruthy()
	await dav.dispose()
})

/** Opens the "…" menu of the file's row in the Files list. */
async function openRowActions(page) {
	await page.goto('/apps/files/')
	const row = page.locator(`[data-cy-files-list-row-name="${FILE}"]`)
	await expect(row).toBeVisible()
	await row.getByRole('button', { name: 'Actions' }).click()
}

test('"Ask AIquila" answers a question about a file', async ({ page }) => {
	await openRowActions(page)
	await page.getByRole('menuitem', { name: 'Ask AIquila' }).click()

	const dialog = page.getByRole('dialog', { name: `Ask AIquila about ${FILE}` })
	await expect(dialog).toBeVisible()
	await dialog.getByRole('button', { name: 'Summarize' }).click()
	await expect(dialog.locator('.message-assistant')).toContainText(MOCK_REPLY, { timeout: 30_000 })
	// The exchange is kept as a conversation, which the dialog links to.
	await expect(dialog.getByRole('link', { name: 'Open in AIquila' })).toHaveAttribute('href', /\/apps\/aiquila\/#\/chat\/\d+/)
})

// Starting a run is left out: the run is a background job, which the dev
// stack's cron only picks up every five minutes.
test('"Process with AIquila…" offers its operations for the file', async ({ page }) => {
	await openRowActions(page)
	await page.getByRole('menuitem', { name: 'Process with AIquila…' }).click()
	const dialog = page.getByRole('dialog', { name: 'Process with AIquila' })
	await expect(dialog).toContainText('1 file selected.')
	await expect(dialog.getByRole('radio', { name: 'Summarize' })).toBeChecked()
	await expect(dialog.getByRole('button', { name: 'Start' })).toBeEnabled()
	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await expect(dialog).toBeHidden()
})
