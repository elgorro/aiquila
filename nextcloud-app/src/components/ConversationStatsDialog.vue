<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog
		:name="t('aiquila', 'Conversation statistics')"
		size="large"
		@closing="$emit('close')">
		<div ref="root" class="conversation-stats">
			<div v-if="loading" class="conversation-stats__loading">
				<NcLoadingIcon :size="32" />
			</div>
			<NcNoteCard v-else-if="error" type="error">
				{{ error }}
			</NcNoteCard>
			<template v-else-if="stats">
				<p v-if="stats.turns === 0" class="conversation-stats__hint">
					{{ t('aiquila', 'This conversation has no answers yet.') }}
				</p>

				<!-- Headline figures -->
				<dl class="conversation-stats__tiles">
					<div class="tile">
						<dt>{{ t('aiquila', 'Turns') }}</dt>
						<dd>{{ num(stats.turns) }}</dd>
					</div>
					<div class="tile">
						<dt>{{ t('aiquila', 'Model calls') }}</dt>
						<dd>{{ num(stats.model_calls) }}</dd>
					</div>
					<div class="tile">
						<dt>{{ t('aiquila', 'Tool calls') }}</dt>
						<dd>{{ num(stats.tool_calls) }}</dd>
					</div>
					<div v-if="stats.duration.recorded_turns > 0" class="tile">
						<dt>{{ t('aiquila', 'Total turn time') }}</dt>
						<dd>{{ duration(stats.duration.total_ms) }}</dd>
					</div>
					<div class="tile">
						<dt>{{ t('aiquila', 'Cache hit rate') }}</dt>
						<dd>{{ stats.cache_hit_rate === null ? '–' : percent(stats.cache_hit_rate) }}</dd>
					</div>
					<div class="tile">
						<dt>{{ t('aiquila', 'Estimated cost') }}</dt>
						<dd>{{ stats.costs.length > 0 ? money(stats.costs) : '–' }}</dd>
					</div>
				</dl>

				<!-- Tokens by kind -->
				<section class="conversation-stats__section">
					<h3>{{ t('aiquila', 'Tokens') }}</h3>
					<table class="conversation-stats__table">
						<tbody>
							<tr v-for="kind in kindRows" :key="kind.key">
								<th scope="row">
									<span class="swatch" :class="`swatch--${kind.slot}`" aria-hidden="true" />
									{{ kind.label }}
								</th>
								<td class="num">
									{{ num(kind.tokens) }}
								</td>
								<td class="num">
									{{ kind.costs }}
								</td>
							</tr>
						</tbody>
					</table>
					<p v-if="stats.context" class="conversation-stats__context">
						{{ contextLabel }}
						<span
							v-if="contextRatio !== null"
							class="meter"
							role="meter"
							:aria-valuenow="Math.round(contextRatio * 100)"
							aria-valuemin="0"
							aria-valuemax="100">
							<span class="meter__fill" :style="{ width: Math.min(100, contextRatio * 100) + '%' }" />
						</span>
					</p>
					<p v-if="shares.batch || shares.fast" class="conversation-stats__hint">
						<span v-if="shares.batch">{{ t('aiquila', 'Batch: {share} of tokens', { share: percent(shares.batch) }) }}</span>
						<span v-if="shares.batch && shares.fast"> · </span>
						<span v-if="shares.fast">{{ t('aiquila', 'Fast mode: {share} of tokens', { share: percent(shares.fast) }) }}</span>
					</p>
				</section>

				<!-- Price -->
				<section v-if="stats.costs.length > 0 || stats.unpriced_tokens > 0" class="conversation-stats__section">
					<h3>{{ t('aiquila', 'Estimated cost') }}</h3>
					<p v-if="stats.costs.length > 0">
						{{ money(stats.costs) }}
						<span v-if="stats.costs_without_cache.length > 0" class="conversation-stats__hint">
							{{ t('aiquila', '(without prompt caching: {amount})', { amount: money(stats.costs_without_cache) }) }}
						</span>
					</p>
					<NcNoteCard v-if="stats.unpriced_tokens > 0" type="info">
						{{ t('aiquila', '{tokens} tokens of {models} have no price and are not in the cost.', { tokens: num(stats.unpriced_tokens), models: stats.unpriced_models.join(', ') }) }}
					</NcNoteCard>
					<p class="conversation-stats__hint">
						{{ t('aiquila', 'An estimate from the model pricing table, in each price\'s own currency. Your provider\'s bill is what counts.') }}
					</p>
				</section>

				<!-- Models -->
				<section v-if="models.length > 0" class="conversation-stats__section">
					<h3>{{ t('aiquila', 'Models') }}</h3>
					<table class="conversation-stats__table">
						<thead>
							<tr>
								<th scope="col">
									{{ t('aiquila', 'Model') }}
								</th>
								<th scope="col">
									{{ t('aiquila', 'Provider') }}
								</th>
								<th scope="col" class="num">
									{{ t('aiquila', 'Turns') }}
								</th>
								<th scope="col" class="num">
									{{ t('aiquila', 'Tokens') }}
								</th>
								<th scope="col" class="num">
									{{ t('aiquila', 'Cost') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="m in models" :key="`${m.provider}|${m.model}`">
								<td>{{ m.model }}</td>
								<td>{{ m.provider || '–' }}</td>
								<td class="num">
									{{ num(m.requests) }}
								</td>
								<td class="num">
									{{ num(m.tokens) }}
								</td>
								<td class="num">
									{{ m.costs.length > 0 ? money(m.costs) : '' }}{{ m.unpriced ? (m.costs.length > 0 ? ' + ' : '') + t('aiquila', 'unpriced') : '' }}
								</td>
							</tr>
						</tbody>
					</table>
				</section>

				<!-- Charts -->
				<template v-if="turns.length > 0">
					<section class="conversation-stats__section">
						<h3>{{ t('aiquila', 'Tokens per turn') }}</h3>
						<ul class="legend">
							<li v-for="kind in kindRows" :key="kind.key">
								<span class="swatch" :class="`swatch--${kind.slot}`" aria-hidden="true" />{{ kind.label }}
							</li>
						</ul>
						<svg
							class="chart chart--bars"
							:viewBox="`0 0 ${width} ${height}`"
							:width="width"
							:height="height"
							role="img"
							:aria-label="t('aiquila', 'Tokens per turn, stacked by kind')">
							<g class="grid">
								<line
									v-for="tick in tokenTicks"
									:key="tick.value"
									:x1="pad.left"
									:x2="width - pad.right"
									:y1="tick.y"
									:y2="tick.y" />
								<text
									v-for="tick in tokenTicks"
									:key="`l${tick.value}`"
									:x="pad.left - 6"
									:y="tick.y + 4"
									text-anchor="end">{{ compact(tick.value) }}</text>
							</g>
							<g class="bars">
								<g v-for="bar in tokenBars" :key="bar.index" class="bar-group">
									<rect
										class="hit"
										:x="bar.bandX"
										:y="pad.top"
										:width="bar.bandW"
										:height="plotH" />
									<rect
										v-for="seg in bar.segments"
										:key="seg.key"
										:class="`fill--${seg.slot}`"
										:x="bar.x"
										:y="seg.y"
										:width="bar.w"
										:height="seg.h" />
									<title>{{ bar.title }}</title>
								</g>
							</g>
							<g class="axis">
								<text
									v-for="label in xLabels"
									:key="label.index"
									:x="label.x"
									:y="height - 4"
									text-anchor="middle">{{ label.index }}</text>
							</g>
						</svg>
					</section>

					<section v-for="series in costSeries" :key="series.currency" class="conversation-stats__section">
						<h3>{{ costSeries.length > 1 ? t('aiquila', 'Cumulative cost ({currency})', { currency: series.currency }) : t('aiquila', 'Cumulative cost') }}</h3>
						<svg
							class="chart chart--line"
							:viewBox="`0 0 ${width} ${height}`"
							:width="width"
							:height="height"
							role="img"
							:aria-label="t('aiquila', 'Cumulative estimated cost per turn')">
							<g class="grid">
								<line
									v-for="tick in series.ticks"
									:key="tick.value"
									:x1="pad.left"
									:x2="width - pad.right"
									:y1="tick.y"
									:y2="tick.y" />
								<text
									v-for="tick in series.ticks"
									:key="`l${tick.value}`"
									:x="pad.left - 6"
									:y="tick.y + 4"
									text-anchor="end">{{ tick.label }}</text>
							</g>
							<polyline class="line" :points="series.path" />
							<g v-for="p in series.points" :key="p.index" class="point">
								<rect
									class="hit"
									:x="p.bandX"
									:y="pad.top"
									:width="p.bandW"
									:height="plotH" />
								<circle :cx="p.x" :cy="p.y" r="4" />
								<title>{{ p.title }}</title>
							</g>
							<g class="axis">
								<text
									v-for="label in xLabels"
									:key="label.index"
									:x="label.x"
									:y="height - 4"
									text-anchor="middle">{{ label.index }}</text>
							</g>
						</svg>
					</section>

					<section v-if="hitSeries.points.length > 0" class="conversation-stats__section">
						<h3>{{ t('aiquila', 'Cache hit rate per turn') }}</h3>
						<svg
							class="chart chart--line"
							:viewBox="`0 0 ${width} ${height}`"
							:width="width"
							:height="height"
							role="img"
							:aria-label="t('aiquila', 'Cache hit rate per turn')">
							<g class="grid">
								<line
									v-for="tick in hitSeries.ticks"
									:key="tick.value"
									:x1="pad.left"
									:x2="width - pad.right"
									:y1="tick.y"
									:y2="tick.y" />
								<text
									v-for="tick in hitSeries.ticks"
									:key="`l${tick.value}`"
									:x="pad.left - 6"
									:y="tick.y + 4"
									text-anchor="end">{{ tick.label }}</text>
							</g>
							<polyline class="line" :points="hitSeries.path" />
							<g v-for="p in hitSeries.points" :key="p.index" class="point">
								<rect
									class="hit"
									:x="p.bandX"
									:y="pad.top"
									:width="p.bandW"
									:height="plotH" />
								<circle :cx="p.x" :cy="p.y" r="4" />
								<title>{{ p.title }}</title>
							</g>
							<g class="axis">
								<text
									v-for="label in xLabels"
									:key="label.index"
									:x="label.x"
									:y="height - 4"
									text-anchor="middle">{{ label.index }}</text>
							</g>
						</svg>
					</section>

					<!-- The same figures as a table -->
					<details class="conversation-stats__section">
						<summary>{{ t('aiquila', 'Per-turn table') }}</summary>
						<div class="table-scroll">
							<table class="conversation-stats__table">
								<thead>
									<tr>
										<th scope="col">
											#
										</th>
										<th scope="col">
											{{ t('aiquila', 'Model') }}
										</th>
										<th
											v-for="kind in kindRows"
											:key="kind.key"
											scope="col"
											class="num">
											{{ kind.label }}
										</th>
										<th scope="col" class="num">
											{{ t('aiquila', 'Cache hit rate') }}
										</th>
										<th scope="col" class="num">
											{{ t('aiquila', 'Tool calls') }}
										</th>
										<th scope="col" class="num">
											{{ t('aiquila', 'Time') }}
										</th>
										<th scope="col" class="num">
											{{ t('aiquila', 'Cost') }}
										</th>
									</tr>
								</thead>
								<tbody>
									<tr v-for="turn in turns" :key="turn.index">
										<td>{{ turn.index }}</td>
										<td>{{ turn.model || '–' }}</td>
										<td v-for="kind in kindRows" :key="kind.key" class="num">
											{{ num(turn[kind.key]) }}
										</td>
										<td class="num">
											{{ percent(hitRate(turn)) }}
										</td>
										<td class="num">
											{{ num(turn.tool_calls) }}
										</td>
										<td class="num">
											{{ turn.duration_ms === null ? '' : duration(turn.duration_ms) }}
										</td>
										<td class="num">
											{{ turn.cost === null ? '' : money([{ currency: turn.currency, amount: turn.cost }]) }}
										</td>
									</tr>
								</tbody>
							</table>
						</div>
					</details>
				</template>
			</template>
		</div>
	</NcDialog>
</template>

<script>
import { getCanonicalLocale, translate as t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { getConversationStats } from '../api.js'
import logger from '../logger.js'
import {
	cumulativeCosts,
	formatCosts,
	formatDuration,
	formatMoney,
	formatNumber,
	formatPercent,
	modelsByName,
	niceMax,
	tierShares,
	TOKEN_KINDS,
	turnHitRate,
} from '../utils/conversationStats.js'

const HEIGHT = 180
const PAD = { top: 10, right: 12, bottom: 22, left: 56 }
// Surface gap between stacked segments.
const GAP = 2

export default {
	name: 'ConversationStatsDialog',

	components: { NcDialog, NcLoadingIcon, NcNoteCard },

	props: {
		conversationId: {
			type: Number,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			loading: true,
			error: null,
			stats: null,
			width: 600,
			height: HEIGHT,
			pad: PAD,
			locale: getCanonicalLocale(),
			observer: null,
		}
	},

	computed: {
		turns() {
			return this.stats?.turn_list ?? []
		},

		plotW() {
			return this.width - PAD.left - PAD.right
		},

		plotH() {
			return HEIGHT - PAD.top - PAD.bottom
		},

		kindRows() {
			const labels = {
				input_tokens: t('aiquila', 'Input'),
				cache_read_tokens: t('aiquila', 'Cache reads'),
				cache_creation_tokens: t('aiquila', 'Cache writes'),
				output_tokens: t('aiquila', 'Output'),
			}
			const totals = {
				input_tokens: this.stats.tokens.input,
				cache_read_tokens: this.stats.tokens.cache_read,
				cache_creation_tokens: this.stats.tokens.cache_write,
				output_tokens: this.stats.tokens.output,
			}
			const costKey = {
				input_tokens: 'input',
				cache_read_tokens: 'cache_read',
				cache_creation_tokens: 'cache_write',
				output_tokens: 'output',
			}
			return TOKEN_KINDS.map((kind) => ({
				...kind,
				label: labels[kind.key],
				tokens: totals[kind.key],
				costs: this.stats.costs_by_kind.length > 0
					? this.money(this.stats.costs_by_kind.map((c) => ({ currency: c.currency, amount: c[costKey[kind.key]] })))
					: '',
			}))
		},

		models() {
			return modelsByName(this.stats.models)
		},

		shares() {
			return tierShares(this.stats.models)
		},

		contextRatio() {
			const c = this.stats.context
			return c && c.window ? c.tokens / c.window : null
		},

		contextLabel() {
			const c = this.stats.context
			const vars = { tokens: this.num(c.tokens), window: this.num(c.window ?? 0), share: this.percent(this.contextRatio), model: c.model }
			if (c.window) {
				return c.approximate
					? t('aiquila', 'Context of the last turn: at least {tokens} of {window} tokens ({share}, {model})', vars)
					: t('aiquila', 'Context of the last turn: {tokens} of {window} tokens ({share}, {model})', vars)
			}
			return c.approximate
				? t('aiquila', 'Context of the last turn: at least {tokens} tokens ({model})', vars)
				: t('aiquila', 'Context of the last turn: {tokens} tokens ({model})', vars)
		},

		band() {
			return this.plotW / Math.max(1, this.turns.length)
		},

		xLabels() {
			// At most about one label per 40px.
			const every = Math.max(1, Math.ceil(this.turns.length / Math.max(1, Math.floor(this.plotW / 40))))
			return this.turns
				.map((turn, i) => ({ index: turn.index, x: this.xCenter(i) }))
				.filter((_, i) => i % every === 0)
		},

		tokenMax() {
			return niceMax(Math.max(0, ...this.turns.map((turn) => TOKEN_KINDS.reduce((sum, k) => sum + turn[k.key], 0))))
		},

		tokenTicks() {
			return this.ticks(this.tokenMax)
		},

		tokenBars() {
			const w = Math.max(2, Math.min(28, this.band * 0.7))
			return this.turns.map((turn, i) => {
				let base = PAD.top + this.plotH
				const segments = []
				for (const kind of TOKEN_KINDS) {
					const h = (turn[kind.key] / this.tokenMax) * this.plotH
					if (h <= 0) {
						continue
					}
					// The gap comes out of the segment, so the stack keeps its height.
					const drawn = Math.max(1, h - (segments.length > 0 ? GAP : 0))
					base -= h
					segments.push({ key: kind.key, slot: kind.slot, y: base, h: drawn })
				}
				const lines = [t('aiquila', 'Turn {index}', { index: turn.index })]
				for (const kind of this.kindRows) {
					lines.push(`${kind.label}: ${this.num(turn[kind.key])}`)
				}
				return {
					index: turn.index,
					x: this.xCenter(i) - w / 2,
					w,
					bandX: PAD.left + i * this.band,
					bandW: this.band,
					segments,
					title: lines.join('\n'),
				}
			})
		},

		costSeries() {
			return cumulativeCosts(this.turns).map((series) => {
				const max = niceMax(series.points.at(-1)?.value ?? 0)
				const points = series.points.map((p, i) => ({
					index: p.index,
					x: this.xCenter(i),
					y: this.yFor(p.value, max),
					bandX: PAD.left + i * this.band,
					bandW: this.band,
					title: `${t('aiquila', 'Turn {index}', { index: p.index })}: ${formatMoney(p.value, series.currency, this.locale)}`,
				}))
				return {
					currency: series.currency,
					points,
					path: points.map((p) => `${p.x},${p.y}`).join(' '),
					ticks: this.ticks(max, (v) => formatMoney(v, series.currency, this.locale)),
				}
			})
		},

		hitSeries() {
			const points = []
			this.turns.forEach((turn, i) => {
				const rate = turnHitRate(turn)
				if (rate === null) {
					return
				}
				points.push({
					index: turn.index,
					x: this.xCenter(i),
					y: this.yFor(rate, 1),
					bandX: PAD.left + i * this.band,
					bandW: this.band,
					title: `${t('aiquila', 'Turn {index}', { index: turn.index })}: ${this.percent(rate)}`,
				})
			})
			return {
				points,
				path: points.map((p) => `${p.x},${p.y}`).join(' '),
				ticks: this.ticks(1, (v) => this.percent(v)),
			}
		},
	},

	async mounted() {
		if (typeof ResizeObserver !== 'undefined') {
			this.observer = new ResizeObserver((entries) => {
				const w = Math.floor(entries[0]?.contentRect.width ?? 0)
				if (w > 0) {
					this.width = Math.max(280, w)
				}
			})
			this.observer.observe(this.$refs.root)
		}
		try {
			const { data } = await getConversationStats(this.conversationId)
			this.stats = data
		} catch (err) {
			logger.error('Failed to load conversation statistics', { error: err })
			this.error = err.response?.data?.error || t('aiquila', 'The statistics could not be loaded.')
		} finally {
			this.loading = false
		}
	},

	beforeUnmount() {
		this.observer?.disconnect()
	},

	methods: {
		t,

		num(value) {
			return formatNumber(value, this.locale)
		},

		percent(ratio) {
			return formatPercent(ratio, this.locale)
		},

		money(costs) {
			return formatCosts(costs, this.locale)
		},

		duration(ms) {
			return formatDuration(ms, this.locale)
		},

		compact(value) {
			return new Intl.NumberFormat(this.locale, { notation: 'compact' }).format(value)
		},

		hitRate(turn) {
			return turnHitRate(turn)
		},

		xCenter(i) {
			return PAD.left + (i + 0.5) * this.band
		},

		yFor(value, max) {
			return PAD.top + this.plotH - (value / max) * this.plotH
		},

		ticks(max, label = (v) => this.compact(v)) {
			return [0, 0.5, 1].map((f) => ({ value: f * max, y: this.yFor(f * max, max), label: label(f * max) }))
		},
	},
}
</script>

<style scoped>
.conversation-stats {
	/* Categorical slots, validated for colour-vision deficiency on both surfaces. */
	--stats-series-1: #257de0;
	--stats-series-2: #f47230;
	--stats-series-3: #00b894;
	--stats-series-4: #f2a600;
	padding-bottom: calc(var(--default-grid-baseline) * 4);
	min-width: 0;
}

@media (prefers-color-scheme: dark) {
	:global(body[data-theme-default]) .conversation-stats {
		--stats-series-1: #338ced;
		--stats-series-2: #e76624;
		--stats-series-3: #00a888;
		--stats-series-4: #d28e05;
	}
}

:global(body[data-theme-dark]) .conversation-stats,
:global(body[data-theme-dark-highcontrast]) .conversation-stats {
	--stats-series-1: #338ced;
	--stats-series-2: #e76624;
	--stats-series-3: #00a888;
	--stats-series-4: #d28e05;
}

.conversation-stats__loading {
	display: flex;
	justify-content: center;
	padding: 40px 0;
}

.conversation-stats__tiles {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
	gap: calc(var(--default-grid-baseline) * 2);
	margin: 0 0 calc(var(--default-grid-baseline) * 4);
}

.tile {
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.tile dt {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.tile dd {
	margin: 0;
	font-size: 1.4em;
	font-weight: 600;
	font-variant-numeric: tabular-nums;
}

.conversation-stats__section {
	margin-top: calc(var(--default-grid-baseline) * 5);
}

.conversation-stats__section h3 {
	font-size: 1.05em;
	margin: 0 0 calc(var(--default-grid-baseline) * 2);
}

.conversation-stats__hint {
	color: var(--color-text-maxcontrast);
}

.conversation-stats__table {
	width: 100%;
	border-collapse: collapse;
}

.conversation-stats__table th,
.conversation-stats__table td {
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
	text-align: start;
	font-weight: normal;
}

.conversation-stats__table thead th {
	color: var(--color-text-maxcontrast);
}

.conversation-stats__table .num {
	text-align: end;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.table-scroll {
	overflow-x: auto;
}

.conversation-stats__context {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-top: calc(var(--default-grid-baseline) * 3);
}

.meter {
	display: inline-block;
	width: 160px;
	height: 8px;
	border-radius: 4px;
	background: var(--color-background-darker);
	overflow: hidden;
}

.meter__fill {
	display: block;
	height: 100%;
	border-radius: 4px;
	background: var(--stats-series-1);
}

.swatch {
	display: inline-block;
	width: 10px;
	height: 10px;
	border-radius: 2px;
	margin-inline-end: 6px;
	vertical-align: baseline;
}

.swatch--1, .fill--1 { background: var(--stats-series-1); fill: var(--stats-series-1); }
.swatch--2, .fill--2 { background: var(--stats-series-2); fill: var(--stats-series-2); }
.swatch--3, .fill--3 { background: var(--stats-series-3); fill: var(--stats-series-3); }
.swatch--4, .fill--4 { background: var(--stats-series-4); fill: var(--stats-series-4); }

.legend {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 4);
	margin: 0 0 calc(var(--default-grid-baseline) * 2);
	padding: 0;
	list-style: none;
	color: var(--color-main-text);
}

.chart {
	display: block;
	max-width: 100%;
	height: auto;
	overflow: visible;
}

.chart text {
	fill: var(--color-text-maxcontrast);
	font-size: 11px;
	font-variant-numeric: tabular-nums;
}

.chart .grid line {
	stroke: var(--color-border);
	stroke-width: 1;
}

.chart .hit {
	fill: transparent;
}

.chart .bar-group:hover .hit,
.chart .point:hover .hit {
	fill: var(--color-background-hover);
}

.chart--bars .bars:hover .bar-group:not(:hover) rect:not(.hit) {
	opacity: 0.45;
}

.chart .line {
	fill: none;
	stroke: var(--stats-series-1);
	stroke-width: 2;
	stroke-linejoin: round;
	stroke-linecap: round;
}

.chart .point circle {
	fill: var(--stats-series-1);
	stroke: var(--color-main-background);
	stroke-width: 2;
}
</style>
