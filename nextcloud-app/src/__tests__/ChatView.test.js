// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ChatView from '../components/ChatView.vue'
import { getConversationThinking, sendMessage, sendMessageStream, updateConversation } from '../api.js'

vi.mock('../api.js', () => ({
	getConversationThinking: vi.fn(),
	sendMessage: vi.fn(),
	sendMessageStream: vi.fn(),
	updateConversation: vi.fn(),
}))
vi.mock('../logger.js', () => ({ default: { warn: vi.fn(), error: vi.fn() } }))

const stubs = {
	NcButton: true,
	NcEmptyContent: { props: ['name'], template: '<div class="empty">{{ name }}</div>' },
	NcLoadingIcon: true,
	NcSelect: true,
	ChatInput: { name: 'ChatInput', props: ['disabled'], emits: ['send', 'command'], template: '<div />' },
	ConversationModelPicker: true,
	ConversationStatsDialog: true,
	MessageBubble: { props: ['message'], template: '<div class="bubble">{{ message.content }}</div>' },
}

const conversation = (overrides = {}) => ({ id: 1, model: 'm', projectId: null, messages: [], ...overrides })
const userMessage = { id: 10, role: 'user', content: 'question' }
const assistantMessage = { id: 11, role: 'assistant', content: 'answer' }

async function mountChat(props = {}) {
	const wrapper = mount(ChatView, { props: { conversation: conversation(), ...props }, global: { stubs } })
	await flushPromises()
	return wrapper
}

/** Send a prompt and hand control of the open stream to the test. */
async function openStream(wrapper) {
	const stream = {}
	sendMessageStream.mockImplementation((id, prompt, files, onEvent) => new Promise((resolve, reject) => {
		Object.assign(stream, { resolve, reject, event: async (e) => {
			onEvent(e)
			await flushPromises()
		} })
	}))
	wrapper.findComponent({ name: 'ChatInput' }).vm.$emit('send', { prompt: 'question', files: [{ path: '/a.txt' }] })
	await flushPromises()
	return stream
}

async function command(wrapper, type, args) {
	wrapper.findComponent({ name: 'ChatInput' }).vm.$emit('command', { type, args })
	await flushPromises()
}

beforeEach(() => {
	for (const fn of [getConversationThinking, sendMessage, sendMessageStream, updateConversation]) {
		vi.mocked(fn).mockReset()
	}
	getConversationThinking.mockResolvedValue({ data: { state: 'none' } })
})

it('offers a new chat without a conversation', async () => {
	expect((await mountChat({ conversation: null })).find('.empty').text()).toBe('Ask Claude')
})

describe('streaming a reply', () => {
	it('shows the reply as it arrives and hands over the stored one', async () => {
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)
		expect(sendMessageStream.mock.calls[0].slice(0, 3)).toEqual([1, 'question', ['/a.txt']])
		expect(wrapper.findComponent({ name: 'ChatInput' }).props('disabled')).toBe(true)
		expect(wrapper.find('.chat-loading-inline').exists()).toBe(true)

		await stream.event({ type: 'user_message', userMessage })
		expect(wrapper.find('.bubble').text()).toBe('question')
		await stream.event({ type: 'text_delta', text: 'ans' })
		await stream.event({ type: 'text_delta', text: 'wer' })
		expect(wrapper.find('.draft-assistant .message-content').text()).toBe('answer')

		const updated = { id: 1, title: 'T' }
		await stream.event({ type: 'persisted', assistantMessage, conversation: updated })
		stream.resolve()
		await flushPromises()

		expect(wrapper.emitted('messageSent')).toEqual([[{ conversationId: 1, userMessage, assistantMessage, conversation: updated }]])
		expect(wrapper.emitted('conversationUpdated')).toEqual([[updated]])
		expect(wrapper.find('.draft-assistant').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'ChatInput' }).props('disabled')).toBe(false)
		expect(sendMessage).not.toHaveBeenCalled()
	})

	it('shows thinking, tools and errors', async () => {
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)

		await stream.event({ type: 'thinking_start' })
		expect(wrapper.find('.draft-thinking summary').text()).toBe('Thinking…')
		await stream.event({ type: 'thinking_delta', text: 'hmm' })
		await stream.event({ type: 'thinking_stop', duration_ms: 1500 })
		expect(wrapper.find('.draft-thinking summary').text()).toBe('Thought for 1.5 s')
		expect(wrapper.find('.draft-thinking__text').text()).toBe('hmm')

		await stream.event({ type: 'tool_use', name: 'list_files' })
		await stream.event({ type: 'tool_result', tool_use_id: 'x' })
		expect(wrapper.findAll('.draft-tool-line').map((l) => l.text())).toEqual(['↪ Using tool: list_files', '← Tool result received'])

		await stream.event({ type: 'error', error: 'overloaded' })
		expect(wrapper.find('.draft-error').text()).toBe('overloaded')
	})

	it('falls back to the plain endpoint when the stream cannot be opened', async () => {
		const data = { userMessage, assistantMessage, conversation: { id: 1 } }
		sendMessage.mockResolvedValue({ data })
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)
		stream.reject(new Error('HTTP 502'))
		await flushPromises()

		expect(sendMessage.mock.calls).toEqual([[1, 'question', ['/a.txt']]])
		expect(wrapper.emitted('messageSent')).toEqual([[{ ...data, conversationId: 1 }]])
	})

	it('falls back when the stream ends without any message', async () => {
		sendMessage.mockResolvedValue({ data: { userMessage, assistantMessage, conversation: { id: 1 } } })
		const stream = await openStream(await mountChat())
		stream.resolve()
		await flushPromises()

		expect(sendMessage).toHaveBeenCalledTimes(1)
	})

	it.each([
		['breaks off', (stream) => stream.reject(new TypeError('network error'))],
		['ends early', (stream) => stream.resolve()],
	])('does not send a stored message again when the stream %s', async (name, end) => {
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)
		await stream.event({ type: 'user_message', userMessage })
		await stream.event({ type: 'text_delta', text: 'ans' })
		end(stream)
		await flushPromises()

		expect(sendMessage).not.toHaveBeenCalled()
		expect(wrapper.emitted('messageSent')).toEqual([[{ conversationId: 1, userMessage, assistantMessage: null, conversation: null }]])
		expect(wrapper.find('.chat-notice-error').text()).toContain('Your message was saved.')
		expect(wrapper.findComponent({ name: 'ChatInput' }).props('disabled')).toBe(false)
	})

	it.each([
		[{ response: { data: { error: 'Provider blocked' } } }, 'Provider blocked'],
		[new Error('offline'), 'Your message could not be sent.'],
	])('says why when both ways fail', async (error, expected) => {
		sendMessage.mockRejectedValue(error)
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)
		stream.reject(new Error('HTTP 403'))
		await flushPromises()

		expect(wrapper.find('.chat-notice-error span').text()).toBe(expected)
	})
})

describe('switching conversations during a stream', () => {
	it('keeps the draft out of the other conversation', async () => {
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)
		await stream.event({ type: 'user_message', userMessage })
		await wrapper.setProps({ conversation: conversation({ id: 2 }) })

		expect(wrapper.find('.draft-assistant').exists()).toBe(false)
		expect(wrapper.find('.bubble').exists()).toBe(false)

		// Back again: the stored message is loaded, so the draft must not repeat it.
		await wrapper.setProps({ conversation: conversation({ messages: [userMessage] }) })
		expect(wrapper.find('.draft-assistant').exists()).toBe(true)
		expect(wrapper.findAll('.bubble')).toHaveLength(1)
	})

	it('sends the fallback to the conversation it was written in', async () => {
		sendMessage.mockResolvedValue({ data: { userMessage, assistantMessage, conversation: { id: 1 } } })
		const wrapper = await mountChat()
		const stream = await openStream(wrapper)
		await wrapper.setProps({ conversation: conversation({ id: 2 }) })
		stream.reject(new Error('HTTP 502'))
		await flushPromises()

		expect(sendMessage.mock.calls[0][0]).toBe(1)
		expect(wrapper.emitted('messageSent')[0][0].conversationId).toBe(1)
	})
})

describe('thinking badge', () => {
	it.each([
		[{ state: 'none' }, null],
		[{ state: 'budget', budget: 8000 }, 'Thinking: 8000 tokens'],
		[{ state: 'off' }, 'Thinking: off'],
		[{ state: 'on', effort: 'high' }, 'Thinking: on · effort high'],
		[{ state: 'adaptive', alwaysOn: true }, 'Thinking: always on'],
		[{ state: 'adaptive' }, 'Thinking: adaptive'],
	])('%j', async (data, expected) => {
		getConversationThinking.mockResolvedValue({ data })
		const badge = (await mountChat()).find('.thinking-badge')

		expect(badge.exists() ? badge.text() : null).toBe(expected)
	})

	it('ignores a late answer for the previous conversation', async () => {
		let answerFirst
		getConversationThinking.mockImplementation((id) => id === 1
			? new Promise((resolve) => { answerFirst = resolve })
			: Promise.resolve({ data: { state: 'off' } }))
		const wrapper = await mountChat()
		await wrapper.setProps({ conversation: conversation({ id: 2 }) })
		await flushPromises()
		answerFirst({ data: { state: 'on' } })
		await flushPromises()

		expect(wrapper.find('.thinking-badge').text()).toBe('Thinking: off')
	})
})

describe('commands', () => {
	it.each([
		['set-effort', 'high', { effort: 'high' }],
		['set-thinking', 'on', { thinking: 'on' }],
		['set-thinking-budget', '8000', { thinkingBudget: '8000' }],
		['set-thinking-budget', 'off', { thinkingBudget: '' }],
		['set-fast', 'on', { speedFast: 'on' }],
		['add-project', '5', { projectId: 5 }],
		['remove-project', undefined, { projectId: null }],
	])('%s %s saves the setting', async (type, args, expected) => {
		updateConversation.mockResolvedValue({ data: { id: 1 } })
		const wrapper = await mountChat()
		await command(wrapper, type, args)

		expect(updateConversation.mock.calls).toEqual([[1, expected]])
		expect(wrapper.emitted('conversationUpdated')).toEqual([[{ id: 1 }]])
	})

	it.each([
		['set-thinking', 'maybe'],
		['set-thinking-budget', '8k'],
		['set-fast', 'very'],
	])('%s %s is refused with the usage', async (type, args) => {
		const wrapper = await mountChat()
		await command(wrapper, type, args)

		expect(updateConversation).not.toHaveBeenCalled()
		expect(wrapper.find('.chat-notice-error').text()).toContain('Usage: /')
	})

	it('shows the server\'s reason for a refused setting', async () => {
		updateConversation.mockRejectedValue({ response: { data: { error: 'Unknown effort' } } })
		const wrapper = await mountChat()
		await command(wrapper, 'set-effort', 'huge')

		expect(wrapper.find('.chat-notice-error span').text()).toBe('Unknown effort')
	})

	it('totals the assistant\'s tokens in verbose mode', async () => {
		const wrapper = await mountChat({ conversation: conversation({ messages: [
			{ id: 1, role: 'user', inputTokens: 99 },
			{ id: 2, role: 'assistant', inputTokens: 10, outputTokens: 5 },
			{ id: 3, role: 'assistant', inputTokens: 20, outputTokens: null },
		] }) })
		await command(wrapper, 'toggle-verbose')

		expect(wrapper.find('.token-summary').text()).toBe('Total: 35 tokens (30 in / 5 out)')
	})
})
