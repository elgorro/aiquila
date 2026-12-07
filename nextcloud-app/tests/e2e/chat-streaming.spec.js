// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test'
import { MOCK_REPLY } from './env.js'
import { newChat } from './helpers.js'

/**
 * The reply has to appear word by word while it streams, not in one block at
 * the end. The mock model sends one word every 250 ms; the page records every
 * text the streaming bubble shows, and the test asks for several partial ones.
 *
 * A reply that only arrives in one piece still looks right once it is done,
 * whether the stream was buffered somewhere on the way or the chat fell back
 * to the plain endpoint, so only the recorded partial texts tell them apart.
 */
test('a reply streams in word by word', async ({ page }) => {
	const plainRequests = []
	page.on('request', (req) => {
		if (req.method() === 'POST' && /\/api\/conversations\/\d+\/messages$/.test(new URL(req.url()).pathname)) {
			plainRequests.push(req.url())
		}
	})

	await newChat(page)

	// Record each text the draft bubble (the reply while it streams) shows.
	await page.evaluate(() => {
		window.__draftTexts = []
		new MutationObserver(() => {
			const el = document.querySelector('.chat-messages .draft-assistant .message-content')
			const text = el?.textContent.trim()
			if (text && window.__draftTexts.at(-1) !== text) {
				window.__draftTexts.push(text)
			}
		}).observe(document.body, { subtree: true, childList: true, characterData: true })
	})

	await page.getByPlaceholder(/Ask Claude anything/).fill('Say the NATO alphabet')
	await page.getByRole('button', { name: 'Send', exact: true }).click()

	// The persisted reply replaces the draft once the stream is done.
	const reply = page.locator('.chat-messages .message-assistant:not(.draft-assistant)').filter({ hasText: 'juliett' })
	await expect(reply).toHaveCount(1, { timeout: 30_000 })
	await expect(reply).toContainText(MOCK_REPLY)
	await expect(page.locator('.chat-messages .draft-assistant')).toHaveCount(0)

	const texts = await page.evaluate(() => window.__draftTexts)
	const partial = texts.filter((t) => t.length < MOCK_REPLY.length && MOCK_REPLY.startsWith(t))
	expect(partial.length, `partial texts seen while streaming: ${JSON.stringify(texts)}`).toBeGreaterThanOrEqual(3)
	expect(plainRequests, 'the chat fell back to the non-streaming endpoint').toEqual([])

	// Stored, not only shown: the reply is still there after a reload.
	await page.reload()
	await expect(page.locator('.chat-messages .message-assistant:not(.draft-assistant)').filter({ hasText: MOCK_REPLY })).toHaveCount(1)
})
