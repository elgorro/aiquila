// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Pure helpers for the `/stats` panel: number and money formatting in the
 * user's locale, and the series its charts draw. Kept out of the component so
 * they can be tested without mounting it.
 */

/** The four token kinds, in stacking order (bottom first), with their colour slot. */
export const TOKEN_KINDS = [
	{ key: 'input_tokens', slot: 1 },
	{ key: 'cache_read_tokens', slot: 2 },
	{ key: 'cache_creation_tokens', slot: 3 },
	{ key: 'output_tokens', slot: 4 },
]

/**
 * A whole number in the locale's grouping ("12.345" in de).
 *
 * @param {number} value the number
 * @param {string} locale BCP 47 tag
 */
export function formatNumber(value, locale) {
	return new Intl.NumberFormat(locale).format(value)
}

/**
 * A share as a percentage ("42 %" in de), or an empty string for null.
 *
 * @param {number|null} ratio 0..1
 * @param {string} locale BCP 47 tag
 */
export function formatPercent(ratio, locale) {
	if (ratio === null || ratio === undefined) {
		return ''
	}
	return new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 1 }).format(ratio)
}

/**
 * An amount in its own currency ("2,35 €" in de). Amounts under one unit get
 * up to four decimals, so a cheap conversation does not show as 0,00.
 *
 * @param {number} amount the amount
 * @param {string} currency ISO 4217 code
 * @param {string} locale BCP 47 tag
 */
export function formatMoney(amount, currency, locale) {
	const small = Math.abs(amount) > 0 && Math.abs(amount) < 1
	try {
		return new Intl.NumberFormat(locale, {
			style: 'currency',
			currency,
			minimumFractionDigits: 2,
			maximumFractionDigits: small ? 4 : 2,
		}).format(amount)
	} catch {
		// An override with a code Intl does not know.
		return `${amount.toFixed(small ? 4 : 2)} ${currency}`
	}
}

/**
 * Several amounts, one per currency, never added together ("2,35 € + 1,10 $").
 *
 * @param {Array<{currency: string, amount: number}>} costs the totals
 * @param {string} locale BCP 47 tag
 */
export function formatCosts(costs, locale) {
	return costs.map((c) => formatMoney(c.amount, c.currency, locale)).join(' + ')
}

/**
 * Milliseconds as seconds with one decimal ("3,4 s"), or minutes past a minute.
 *
 * @param {number} ms duration
 * @param {string} locale BCP 47 tag
 */
export function formatDuration(ms, locale) {
	if (ms >= 60000) {
		return new Intl.NumberFormat(locale, { style: 'unit', unit: 'minute', maximumFractionDigits: 1 }).format(ms / 60000)
	}
	return new Intl.NumberFormat(locale, { style: 'unit', unit: 'second', maximumFractionDigits: 1 }).format(ms / 1000)
}

/**
 * Tokens a turn sent as its prompt: uncached input plus cache writes and reads.
 *
 * @param {object} turn a turn_list entry
 */
export function promptTokens(turn) {
	return turn.input_tokens + turn.cache_creation_tokens + turn.cache_read_tokens
}

/**
 * Cache reads ÷ prompt tokens of one turn, or null when it sent none.
 *
 * @param {object} turn a turn_list entry
 */
export function turnHitRate(turn) {
	const prompt = promptTokens(turn)
	return prompt > 0 ? turn.cache_read_tokens / prompt : null
}

/**
 * The running cost over the turns, one series per currency. A turn without a
 * price adds nothing; each series has a point for every turn.
 *
 * @param {Array<object>} turns turn_list
 * @return {Array<{currency: string, points: Array<{index: number, value: number}>}>}
 */
export function cumulativeCosts(turns) {
	const currencies = [...new Set(turns.map((t) => t.currency).filter(Boolean))].sort()
	return currencies.map((currency) => {
		let sum = 0
		return {
			currency,
			points: turns.map((t) => {
				if (t.currency === currency && t.cost !== null) {
					sum += t.cost
				}
				return { index: t.index, value: sum }
			}),
		}
	})
}

/**
 * Share of the ledger's tokens served on the batch tier and in fast mode.
 *
 * @param {Array<object>} models the models list
 * @return {{batch: number|null, fast: number|null}}
 */
export function tierShares(models) {
	let total = 0
	let batch = 0
	let fast = 0
	for (const m of models) {
		const tokens = m.input_tokens + m.output_tokens + m.cache_creation_tokens + m.cache_read_tokens
		total += tokens
		if (m.service_tier === 'batch') {
			batch += tokens
		}
		if (m.speed === 'fast') {
			fast += tokens
		}
	}
	return total > 0 ? { batch: batch / total, fast: fast / total } : { batch: null, fast: null }
}

/**
 * The models list folded to one row per provider and model, summing the
 * tiers and speeds it was served at. Costs stay per currency.
 *
 * @param {Array<object>} models the models list
 */
export function modelsByName(models) {
	const out = new Map()
	for (const m of models) {
		const key = `${m.provider ?? ''}|${m.model}`
		const row = out.get(key) ?? { provider: m.provider, model: m.model, requests: 0, tokens: 0, costs: {}, unpriced: false }
		row.requests += m.requests
		row.tokens += m.input_tokens + m.output_tokens + m.cache_creation_tokens + m.cache_read_tokens
		if (m.cost === null) {
			row.unpriced = true
		} else {
			row.costs[m.currency] = (row.costs[m.currency] ?? 0) + m.cost
		}
		out.set(key, row)
	}
	return [...out.values()].map((r) => ({
		...r,
		costs: Object.entries(r.costs).sort(([a], [b]) => a.localeCompare(b)).map(([currency, amount]) => ({ currency, amount })),
	}))
}

/**
 * A "nice" axis maximum at or above value: 1, 2 or 5 times a power of ten.
 *
 * @param {number} value the largest value to show
 */
export function niceMax(value) {
	if (!(value > 0)) {
		return 1
	}
	const power = 10 ** Math.floor(Math.log10(value))
	for (const step of [1, 2, 5, 10]) {
		if (step * power >= value) {
			return step * power
		}
	}
	return 10 * power
}
