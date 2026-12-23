// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request } from '@playwright/test'
import { BASE_URL, userApiHeaders } from './env.js'

/**
 * A title unique to one test run. The E2E user keeps what earlier tests made
 * until the next run's setup, so a fixed title can match twice.
 *
 * @param {string} title readable prefix
 */
export function unique(title) {
	return `${title} ${Math.random().toString(36).slice(2, 8)}`
}

/** The conversation entries in the chat sidebar. */
export function conversationEntries(page) {
	return page.locator('.app-navigation li.app-navigation-entry-wrapper')
}

/**
 * Opens the app and starts a new chat with the sidebar's "New chat" button.
 * Returns the new conversation's id.
 *
 * @param {import('@playwright/test').Page} page the page
 */
export async function newChat(page) {
	await page.goto('/apps/aiquila/')
	await page.getByRole('button', { name: 'New chat' }).first().click()
	await page.waitForURL(/#\/chat\/\d+$/)
	await expect(page.getByPlaceholder(/Ask Claude anything/)).toBeEditable()
	return Number(page.url().match(/#\/chat\/(\d+)$/)[1])
}

/**
 * Calls the app's API as the E2E user, for arranging data a test needs but
 * does not test.
 *
 * @param {string} method HTTP method
 * @param {string} path path under /apps/aiquila/api
 * @param {object} [data] JSON body
 * @param {Record<string, string>} [headers] another account's headers
 */
export async function api(method, path, data, headers = userApiHeaders()) {
	const ctx = await request.newContext({ baseURL: BASE_URL, extraHTTPHeaders: headers })
	try {
		const res = await ctx.fetch(`/apps/aiquila/api${path}`, { method, data })
		if (!res.ok()) {
			throw new Error(`${method} ${path}: HTTP ${res.status()} ${await res.text()}`)
		}
		const text = await res.text()
		return text ? JSON.parse(text) : null
	} finally {
		await ctx.dispose()
	}
}
