// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test'
import { api, unique } from './helpers.js'

test('the dashboard widgets show the usage and the conversations', async ({ page }) => {
	const title = unique('E2E dashboard chat')
	const conv = await api('POST', '/conversations', {})
	await api('PUT', `/conversations/${conv.id}`, { title })
	// One reply from the mock model writes one usage row.
	await api('POST', `/conversations/${conv.id}/messages`, { prompt: 'Hello' })

	await page.goto('/apps/dashboard/')
	const usage = page.locator('.panel').filter({ has: page.getByRole('heading', { name: 'AIquila token usage' }) })
	const today = usage.getByRole('link', { name: /^Today/ })
	await expect(today).toBeVisible()
	expect(Number((await today.textContent()).match(/([\d,]+) tokens/)[1].replace(/,/g, ''))).toBeGreaterThan(0)

	const conversations = page.locator('.panel').filter({ has: page.getByRole('heading', { name: 'AIquila conversations' }) })
	const item = conversations.getByRole('link', { name: title })
	await expect(item).toBeVisible()
	await expect(item).toHaveAttribute('href', new RegExp(`/apps/aiquila/#/chat/${conv.id}$`))
})
