// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import MessageBubble from '../components/MessageBubble.vue'
import { getFilePreview } from '../api.js'
import { openCitationSource } from '../utils/citations.js'

vi.mock('../api.js', () => ({
	getFilePreview: vi.fn(),
	isImageMime: (mime) => mime === 'image/png',
}))
vi.mock('../utils/citations.js', async (importOriginal) => ({ ...(await importOriginal()), openCitationSource: vi.fn() }))

const stubs = {
	NcLoadingIcon: { template: '<i class="loading" />' },
	NcNoteCard: { props: ['type'], template: '<div class="note" :data-type="type"><slot /></div>' },
	NcProgressBar: { props: ['value'], template: '<div class="bar">{{ value }}</div>' },
}

function bubble(message, props = {}) {
	return mount(MessageBubble, { props: { message: { role: 'assistant', content: 'hi', ...message }, ...props }, global: { stubs } })
}

beforeEach(() => {
	vi.mocked(getFilePreview).mockReset()
	vi.mocked(openCitationSource).mockReset()
})

describe('content', () => {
	it('renders markdown for the assistant only', () => {
		expect(bubble({ content: '**a**' }).find('.markdown-body strong').text()).toBe('a')
		expect(bubble({ role: 'user', content: '**a**' }).find('.message-content').text()).toBe('**a**')
	})

	it('shows a failed turn as an error card', () => {
		const wrapper = bubble({ content: 'Error: **quota**' })

		expect(wrapper.find('.note').text()).toBe('Error: **quota**')
		expect(wrapper.find('.markdown-body').exists()).toBe(false)
	})

	it('offers the thinking summary', () => {
		expect(bubble({ thinkingSummary: 'hmm' }).find('.message-thinking__text').text()).toBe('hmm')
		expect(bubble({}).find('.message-thinking').exists()).toBe(false)
	})
})

describe('tokens', () => {
	it('shows the total and the output share', () => {
		const wrapper = bubble({ inputTokens: 30, outputTokens: 10 })

		expect(wrapper.find('.token-label').text()).toBe('40 tokens (30 in / 10 out)')
		expect(wrapper.find('.bar').text()).toBe('25')
	})

	it('has no share of nothing', () => {
		expect(bubble({ inputTokens: 0, outputTokens: 0 }).find('.bar').text()).toBe('0')
	})

	it('hides the line without usage and for the user', () => {
		expect(bubble({}).find('.message-tokens').exists()).toBe(false)
		expect(bubble({ role: 'user', inputTokens: 1 }).find('.message-tokens').exists()).toBe(false)
	})

	it('lists the details in verbose mode', () => {
		const rows = bubble({ inputTokens: 5, latencyMs: 1234, cacheReadTokens: 7 }, { verbose: true, model: 'm' })
			.findAll('.verbose-row').map((r) => r.findAll('span').map((s) => s.text()).join(' '))

		expect(rows).toEqual(['Model: m', 'Input: 5 tokens', 'Output: — tokens', 'Cache read: 7', 'Latency: 1.2s'])
	})
})

describe('citations', () => {
	const citations = [{ type: 'page_location', document_index: 0, document_title: 'Report', start_page_number: 2 }]

	it('opens a source it knows', async () => {
		const chip = bubble({ citations, documents: [{ index: 0, path: '/a.pdf' }] }).find('.citation-chip')
		expect(chip.text()).toContain('Report p.2')
		expect(chip.attributes('role')).toBe('button')
		await chip.trigger('click')
		await chip.trigger('keydown', { key: 'Enter' })

		expect(openCitationSource).toHaveBeenCalledTimes(2)
	})

	it('leaves an unknown source inert', async () => {
		const chip = bubble({ citations }).find('.citation-chip')
		await chip.trigger('click')

		expect(chip.attributes('role')).toBeUndefined()
		expect(openCitationSource).not.toHaveBeenCalled()
	})
})

it('previews images, one failure not stopping the next', async () => {
	getFilePreview.mockRejectedValueOnce(new Error('gone')).mockResolvedValueOnce({ data: { mimeType: 'image/png', content: 'AAAA' } })
	const wrapper = bubble({ files: [
		{ id: 1, filePath: '/a.png', fileName: 'a.png', mimeType: 'image/png' },
		{ id: 2, filePath: '/b.png', fileName: 'b.png', mimeType: 'image/png' },
		{ id: 3, filePath: '/c.txt', fileName: 'c.txt', mimeType: 'text/plain' },
	] })
	await flushPromises()

	expect(wrapper.findAll('img').map((i) => i.attributes('src'))).toEqual(['data:image/png;base64,AAAA'])
	expect(wrapper.findAll('.loading')).toHaveLength(1)
	expect(wrapper.find('.file-chip').text()).toBe('c.txt')
})
