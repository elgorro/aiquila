// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test'
import { api, conversationEntries, newChat, unique } from './helpers.js'

/** The sidebar entry of the conversation with this title. */
function entry(page, title) {
	return conversationEntries(page).filter({ has: page.getByText(title, { exact: true }) })
}

/** The sidebar entry of the conversation with this id: its link goes there. */
function entryOf(page, id) {
	return conversationEntries(page).filter({ has: page.locator(`a[href$="#/chat/${id}"]`) })
}

/** Opens the "…" actions menu of a sidebar entry. */
async function openActions(item) {
	await item.hover()
	await item.getByRole('button', { name: 'Actions' }).click()
}

test('create, rename, switch and delete a conversation', async ({ page }) => {
	const otherTitle = unique('E2E other chat')
	const renamed = unique('E2E renamed chat')
	const other = await api('POST', '/conversations', {})
	await api('PUT', `/conversations/${other.id}`, { title: otherTitle })

	// Create
	const id = await newChat(page)
	await expect(page.getByText('Send a message to start the conversation')).toBeVisible()
	await expect(entryOf(page, id)).toContainText('Untitled')

	// Rename
	await openActions(entryOf(page, id))
	await page.getByRole('menuitem', { name: 'Rename' }).click()
	const nameInput = page.getByPlaceholder('Conversation name')
	await nameInput.fill(renamed)
	await nameInput.press('Enter')
	await expect(entry(page, renamed)).toHaveCount(1)
	expect((await api('GET', `/conversations/${id}`)).title).toBe(renamed)

	// Switch away and back
	await entry(page, otherTitle).click()
	await expect(page).toHaveURL(new RegExp(`#/chat/${other.id}$`))
	await expect(entry(page, otherTitle)).toHaveClass(/active/)
	await entry(page, renamed).click()
	await expect(page).toHaveURL(new RegExp(`#/chat/${id}$`))
	await expect(entry(page, renamed)).toHaveClass(/active/)

	// Delete, after confirming
	await openActions(entry(page, renamed))
	await page.getByRole('menuitem', { name: 'Delete' }).click()
	const dialog = page.getByRole('dialog', { name: 'Delete conversation' })
	await dialog.getByRole('button', { name: 'Delete' }).click()
	await expect(dialog).toBeHidden()
	await expect(entry(page, renamed)).toHaveCount(0)
	await expect(page).toHaveURL(/#\/chat\/?$/)
	const remaining = (await api('GET', '/conversations')).map((c) => c.id)
	expect(remaining).not.toContain(id)
	expect(remaining).toContain(other.id)

	// Survives a reload: the sidebar is rendered from the server's list.
	await page.reload()
	await expect(entry(page, otherTitle)).toHaveCount(1)
	await expect(entry(page, renamed)).toHaveCount(0)
})

test('switch between projects in the sidebar', async ({ page }) => {
	const one = unique('E2E project one')
	const two = unique('E2E project two')
	const first = await api('POST', '/projects', { title: one })
	const second = await api('POST', '/projects', { title: two })

	await page.goto(`/apps/aiquila/#/projects/${first.id}`)
	const sidebar = page.locator('.app-navigation')
	await sidebar.getByRole('link', { name: two }).click()
	await expect(page).toHaveURL(new RegExp(`#/projects/${second.id}$`))
	await expect(page.getByRole('main')).toContainText(two)
	await sidebar.getByRole('link', { name: one }).click()
	await expect(page).toHaveURL(new RegExp(`#/projects/${first.id}$`))
	await expect(page.getByRole('main')).toContainText(one)
})
