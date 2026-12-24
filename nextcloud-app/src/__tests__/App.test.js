// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import App from '../App.vue'
import { getConversation, listProjects } from '../api.js'

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => key === 'conversations' ? [{ id: 1, title: 'Old' }, { id: 2, title: 'Other' }] : fallback,
}))
vi.mock('../api.js', () => ({
	addProjectPath: vi.fn(),
	createConversation: vi.fn(),
	createProject: vi.fn(),
	createProjectFromTemplate: vi.fn(),
	deleteConversation: vi.fn(),
	deleteProject: vi.fn(),
	duplicateConversation: vi.fn(),
	getConversation: vi.fn(),
	getProject: vi.fn(),
	listProjects: vi.fn(),
	updateConversation: vi.fn(),
}))
vi.mock('../logger.js', () => ({ default: { warn: vi.fn(), error: vi.fn() } }))

const userMessage = { id: 10, role: 'user' }
const assistantMessage = { id: 11, role: 'assistant' }

/** The app with one conversation open. */
async function openConversation(id, messages = []) {
	getConversation.mockResolvedValue({ data: { id, title: 'Open', messages } })
	const wrapper = shallowMount(App, {
		global: {
			stubs: { RouterView: true },
			mocks: { $route: { name: 'chat', params: { conversationId: String(id) } }, $router: { push: vi.fn() } },
		},
	})
	await flushPromises()
	return wrapper.vm
}

beforeEach(() => {
	vi.mocked(getConversation).mockReset()
	vi.mocked(listProjects).mockReset().mockResolvedValue({ data: [] })
})

describe('a finished turn', () => {
	it('is added to its conversation, title included', async () => {
		const vm = await openConversation(1)
		vm.onMessageSent({ conversationId: 1, userMessage, assistantMessage, conversation: { id: 1, title: 'New' } })

		expect(vm.activeConversation.messages).toEqual([userMessage, assistantMessage])
		expect(vm.activeConversation.title).toBe('New')
		expect(vm.conversations[0].title).toBe('New')
	})

	it('does not land in another conversation opened meanwhile', async () => {
		const vm = await openConversation(2)
		vm.onMessageSent({ conversationId: 1, userMessage, assistantMessage, conversation: { id: 1, title: 'New' } })

		expect(vm.activeConversation.messages).toEqual([])
		expect(vm.activeConversation.title).toBe('Open')
		expect(vm.conversations[0].title).toBe('New')
	})

	it('does not repeat a message that was loaded already', async () => {
		const vm = await openConversation(1, [userMessage])
		vm.onMessageSent({ conversationId: 1, userMessage, assistantMessage, conversation: { id: 1 } })

		expect(vm.activeConversation.messages).toEqual([userMessage, assistantMessage])
	})

	it('keeps the user\'s message when the reply was cut off', async () => {
		const vm = await openConversation(1)
		vm.onMessageSent({ conversationId: 1, userMessage, assistantMessage: null, conversation: null })

		expect(vm.activeConversation.messages).toEqual([userMessage])
	})
})
