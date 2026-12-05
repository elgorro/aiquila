// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import {
	cumulativeCosts,
	formatCosts,
	formatMoney,
	modelsByName,
	niceMax,
	tierShares,
	turnHitRate,
} from '../utils/conversationStats.js'

function turn(overrides = {}) {
	return {
		index: 1,
		input_tokens: 0,
		output_tokens: 0,
		cache_creation_tokens: 0,
		cache_read_tokens: 0,
		cost: null,
		currency: null,
		...overrides,
	}
}

function model(overrides = {}) {
	return {
		provider: 'anthropic',
		model: 'claude-opus-5-5',
		service_tier: null,
		speed: null,
		requests: 1,
		input_tokens: 0,
		output_tokens: 0,
		cache_creation_tokens: 0,
		cache_read_tokens: 0,
		cost: null,
		currency: null,
		...overrides,
	}
}

describe('money', () => {
	it('formats in the locale and keeps each currency', () => {
		expect(formatMoney(2.35, 'EUR', 'de-DE')).toBe('2,35 €')
		expect(formatCosts([{ currency: 'EUR', amount: 2.35 }, { currency: 'USD', amount: 1.1 }], 'en-US')).toBe('€2.35 + $1.10')
	})

	it('shows small amounts with more decimals', () => {
		expect(formatMoney(0.0042, 'USD', 'en-US')).toBe('$0.0042')
	})

	it('falls back for a code Intl rejects', () => {
		expect(formatMoney(1.5, 'X', 'en-US')).toBe('1.50 X')
	})
})

describe('turnHitRate', () => {
	it('is cache reads over the prompt', () => {
		expect(turnHitRate(turn({ input_tokens: 10, cache_creation_tokens: 30, cache_read_tokens: 60 }))).toBe(0.6)
	})

	it('is null without a prompt', () => {
		expect(turnHitRate(turn())).toBeNull()
	})
})

describe('cumulativeCosts', () => {
	it('runs one series per currency, unpriced turns adding nothing', () => {
		const series = cumulativeCosts([
			turn({ index: 1, cost: 0.5, currency: 'USD' }),
			turn({ index: 2 }),
			turn({ index: 3, cost: 0.25, currency: 'USD' }),
			turn({ index: 4, cost: 2, currency: 'EUR' }),
		])
		expect(series.map((s) => s.currency)).toEqual(['EUR', 'USD'])
		expect(series[1].points.map((p) => p.value)).toEqual([0.5, 0.5, 0.75, 0.75])
		expect(series[0].points.map((p) => p.value)).toEqual([0, 0, 0, 2])
	})

	it('is empty when nothing was priced', () => {
		expect(cumulativeCosts([turn()])).toEqual([])
	})
})

describe('tierShares', () => {
	it('shares tokens by tier and speed', () => {
		expect(tierShares([
			model({ input_tokens: 300 }),
			model({ input_tokens: 100, service_tier: 'batch' }),
			model({ output_tokens: 100, speed: 'fast' }),
		])).toEqual({ batch: 0.2, fast: 0.2 })
	})

	it('is null without tokens', () => {
		expect(tierShares([])).toEqual({ batch: null, fast: null })
	})
})

describe('modelsByName', () => {
	it('folds tiers and speeds and marks unpriced parts', () => {
		const rows = modelsByName([
			model({ requests: 2, input_tokens: 10, cost: 1, currency: 'USD' }),
			model({ requests: 1, input_tokens: 5, speed: 'fast', cost: 2, currency: 'USD' }),
			model({ model: 'local', provider: 'openai_compatible', input_tokens: 7 }),
		])
		expect(rows).toEqual([
			{ provider: 'anthropic', model: 'claude-opus-5-5', requests: 3, tokens: 15, costs: [{ currency: 'USD', amount: 3 }], unpriced: false },
			{ provider: 'openai_compatible', model: 'local', requests: 1, tokens: 7, costs: [], unpriced: true },
		])
	})
})

describe('niceMax', () => {
	it('rounds up to 1, 2 or 5 times a power of ten', () => {
		expect(niceMax(0)).toBe(1)
		expect(niceMax(0.3)).toBe(0.5)
		expect(niceMax(1)).toBe(1)
		expect(niceMax(1234)).toBe(2000)
		expect(niceMax(51000)).toBe(100000)
	})
})
