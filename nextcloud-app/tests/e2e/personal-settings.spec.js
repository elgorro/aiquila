// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test'
import { api } from './helpers.js'

test('pick a personal provider, then follow the instance default again', async ({ page }) => {
	await page.goto('/settings/user/aiquila')
	await expect(page.getByRole('heading', { name: 'AIquila', level: 2 })).toBeVisible()
	const note = page.getByRole('note').filter({ hasText: /instance default|your own provider/ })
	await expect(note).toContainText('You are following the instance default (Local model)')

	await page.getByRole('radio', { name: 'Mistral', exact: true }).check({ force: true })
	await expect(note).toContainText('You have picked your own provider')
	await page.reload()
	await expect(page.getByRole('radio', { name: 'Mistral', exact: true })).toBeChecked()

	// A new conversation follows the personal choice.
	const conv = await api('POST', '/conversations', {})
	await page.goto(`/apps/aiquila/#/chat/${conv.id}`)
	await expect(page.getByText('Follow my default (Mistral)')).toBeVisible()

	await page.goto('/settings/user/aiquila')
	await page.getByRole('button', { name: 'Follow the instance default again' }).click()
	await expect(note).toContainText('You are following the instance default (Local model)')
	await page.reload()
	await expect(page.getByRole('radio', { name: 'Local model', exact: true })).toBeChecked()
})
