// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ConversationStatsDialog from '../components/ConversationStatsDialog.vue'
import { getConversationStats } from '../api.js'

vi.mock('../api.js', () => ({
	getConversationStats: vi.fn(),
}))

// Render the dialog's content in place, so the test can read it.
const NcDialog = { name: 'NcDialog', template: '<div class="dialog"><slot /></div>' }

function turnRow(overrides = {}) {
	return {
		index: 1,
		message_id: 2,
		created_at: 1800000000,
		provider: 'anthropic',
		model: 'claude-opus-5-5',
		service_tier: null,
		speed: null,
		input_tokens: 1000,
		output_tokens: 200,
		cache_creation_tokens: 4000,
		cache_read_tokens: 0,
		model_calls: 1,
		tool_calls: 0,
		duration_ms: 1500,
		cost: 0.03,
		currency: 'USD',
		...overrides,
	}
}

function stats(overrides = {}) {
	return {
		conversation_id: 7,
		turns: 2,
		model_calls: 3,
		tool_calls: 2,
		tokens: { input: 1500, output: 300, cache_write: 4000, cache_read: 4000 },
		cache_hit_rate: 4000 / 9500,
		duration: { total_ms: 4000, recorded_turns: 2 },
		context: { model: 'claude-opus-5-5', tokens: 4600, window: 1000000, approximate: true },
		costs: [{ currency: 'USD', amount: 0.05 }],
		costs_by_kind: [{ currency: 'USD', input: 0.006, output: 0.006, cache_write: 0.02, cache_read: 0.0008 }],
		costs_without_cache: [{ currency: 'USD', amount: 0.044 }],
		priced_tokens: 9800,
		unpriced_tokens: 0,
		unpriced_models: [],
		models: [{
			provider: 'anthropic',
			model: 'claude-opus-5-5',
			service_tier: null,
			speed: null,
			requests: 2,
			input_tokens: 1500,
			output_tokens: 300,
			cache_creation_tokens: 4000,
			cache_read_tokens: 4000,
			cost: 0.05,
			currency: 'USD',
		}],
		turn_list: [
			turnRow(),
			turnRow({ index: 2, message_id: 4, input_tokens: 500, output_tokens: 100, cache_creation_tokens: 0, cache_read_tokens: 4000, model_calls: 2, tool_calls: 2, duration_ms: 2500, cost: 0.02 }),
		],
		...overrides,
	}
}

async function mountWith(data) {
	getConversationStats.mockResolvedValue({ data })
	const wrapper = mount(ConversationStatsDialog, {
		props: { conversationId: 7 },
		global: { stubs: { NcDialog } },
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	vi.mocked(getConversationStats).mockReset()
})

describe('ConversationStatsDialog', () => {
	it('asks for the conversation it was opened on', async () => {
		await mountWith(stats())
		expect(getConversationStats).toHaveBeenCalledWith(7)
	})

	it('shows the headline figures and the cost', async () => {
		const wrapper = await mountWith(stats())
		const tiles = wrapper.findAll('.tile').map((tile) => tile.text())
		expect(tiles).toContain('Turns2')
		expect(tiles).toContain('Tool calls2')
		expect(wrapper.text()).toContain('$0.05')
		expect(wrapper.text()).toContain('without prompt caching: $0.044')
		expect(wrapper.text()).toContain('at least')
	})

	it('draws one bar per turn, one segment per kind present', async () => {
		const wrapper = await mountWith(stats())
		const bars = wrapper.findAll('.bar-group')
		expect(bars).toHaveLength(2)
		// Turn 1: input, cache writes, output. Turn 2: input, cache reads, output.
		expect(bars[0].findAll('rect:not(.hit)')).toHaveLength(3)
		expect(bars[1].findAll('rect:not(.hit)')).toHaveLength(3)
		expect(bars[1].find('title').text()).toContain('Turn 2')
	})

	it('draws the cumulative cost and the cache hit rate', async () => {
		const wrapper = await mountWith(stats())
		const lines = wrapper.findAll('polyline.line')
		expect(lines).toHaveLength(2)
		expect(wrapper.findAll('.chart--line')[0].findAll('.point')).toHaveLength(2)
	})

	it('shows tokens without a cost when nothing is priced', async () => {
		const wrapper = await mountWith(stats({
			costs: [],
			costs_by_kind: [],
			costs_without_cache: [],
			priced_tokens: 0,
			unpriced_tokens: 9800,
			unpriced_models: ['local-model'],
			models: [{ ...stats().models[0], model: 'local-model', cost: null, currency: null }],
			turn_list: stats().turn_list.map((t) => ({ ...t, cost: null, currency: null })),
		}))
		expect(wrapper.text()).toContain('9,800 tokens of local-model have no price')
		expect(wrapper.text()).toContain('unpriced')
		// No cost series to draw; the token and hit-rate charts remain.
		expect(wrapper.findAll('polyline.line')).toHaveLength(1)
		expect(wrapper.findAll('.bar-group')).toHaveLength(2)
	})

	it('says so when the conversation has no answers', async () => {
		const wrapper = await mountWith(stats({
			turns: 0,
			model_calls: 0,
			tool_calls: 0,
			tokens: { input: 0, output: 0, cache_write: 0, cache_read: 0 },
			cache_hit_rate: null,
			duration: { total_ms: 0, recorded_turns: 0 },
			context: null,
			costs: [],
			costs_by_kind: [],
			costs_without_cache: [],
			priced_tokens: 0,
			models: [],
			turn_list: [],
		}))
		expect(wrapper.text()).toContain('no answers yet')
		expect(wrapper.find('svg.chart').exists()).toBe(false)
	})

	it('shows the server error', async () => {
		getConversationStats.mockRejectedValue({ response: { data: { error: 'Conversation not found' } } })
		const wrapper = mount(ConversationStatsDialog, {
			props: { conversationId: 7 },
			global: { stubs: { NcDialog } },
		})
		await flushPromises()
		expect(wrapper.text()).toContain('Conversation not found')
	})
})
