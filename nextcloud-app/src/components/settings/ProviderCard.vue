<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="provider-card" :class="{ 'provider-card--default': isDefault, 'provider-card--open': open }">
		<div class="provider-card__head">
			<div class="provider-card__identity">
				<NcCheckboxRadioSwitch
					:modelValue="defaultProvider"
					:value="provider.id"
					:name="`aiquila-default-provider-${scope}`"
					type="radio"
					@update:modelValue="$emit('makeDefault', provider.id)">
					<span class="provider-card__name">{{ provider.label }}</span>
				</NcCheckboxRadioSwitch>
			</div>

			<NcButton
				variant="tertiary"
				:aria-expanded="open ? 'true' : 'false'"
				@click="open = !open">
				{{ open ? t('aiquila', 'Close') : t('aiquila', 'Configure') }}
			</NcButton>
		</div>

		<div class="provider-card__summary">
			<span
				class="provider-card__light"
				:class="`provider-card__light--${light.tone}`"
				:title="light.title"
				:aria-label="light.title"
				role="img" />
			<span class="provider-card__status" :class="`provider-card__status--${status.kind}`">
				{{ status.label }}
			</span>
			<span v-if="provider.currentModel" class="provider-card__model">{{ provider.currentModel }}</span>
		</div>

		<!--
			How thinking and effort behave on the selected model. The same
			setting means different things per model (some always think), so
			this is stated once here rather than in every field's help text.
		-->
		<p v-if="modelProfileText" class="provider-card__profile">
			{{ modelProfileText }}
		</p>

		<!--
			Capability chips make the cost of switching provider legible before
			you switch: losing vision or tool use mid-project is otherwise only
			discoverable by hitting an error.
		-->
		<ul v-if="capabilityChips.length" class="provider-card__caps">
			<li v-for="cap in capabilityChips" :key="cap" class="provider-card__cap">
				{{ cap }}
			</li>
		</ul>

		<div v-if="open" class="provider-card__body">
			<slot name="prefix" />

			<SchemaField
				v-for="field in basicFields"
				:key="field.id"
				:field="field"
				:providerId="provider.id"
				:userScope="scope === 'user'"
				:modelValue="draft[field.id]"
				:actionRunning="runningAction === field.id"
				@update:modelValue="v => setValue(field.id, v)"
				@action="runAction" />

			<details v-if="advancedFields.length" class="provider-card__advanced">
				<summary>{{ t('aiquila', 'Advanced') }}</summary>
				<SchemaField
					v-for="field in advancedFields"
					:key="field.id"
					:field="field"
					:providerId="provider.id"
					:userScope="scope === 'user'"
					:modelValue="draft[field.id]"
					:actionRunning="runningAction === field.id"
					@update:modelValue="v => setValue(field.id, v)"
					@action="runAction" />
			</details>

			<NcNoteCard v-if="message" :type="messageType">
				{{ message }}
			</NcNoteCard>

			<div class="provider-card__actions">
				<NcButton variant="primary" :disabled="saving || !dirty" @click="save">
					{{ saving ? t('aiquila', 'Saving…') : t('aiquila', 'Save') }}
				</NcButton>
				<NcButton variant="secondary" :disabled="testing || saving || testNeedsSave" @click="test">
					{{ testing ? t('aiquila', 'Testing…') : t('aiquila', 'Test connection') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="refreshing" @click="$emit('refreshModels')">
					{{ refreshing ? t('aiquila', 'Refreshing…') : t('aiquila', 'Refresh models') }}
				</NcButton>
			</div>
			<p v-if="testNeedsSave" class="provider-card__hint" role="status">
				{{ t('aiquila', 'Save first, then test. The test uses the saved settings.') }}
			</p>
		</div>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import SchemaField from './SchemaField.vue'
import { getProviderStatus, runProviderAction, saveAdminProvider, saveUserProvider, testProvider } from '../../settings-api.js'

/** Capability flag → chip label. Flags absent from here are not worth a chip. */
const CAPABILITY_LABELS = {
	vision: 'vision',
	tools: 'tools',
	thinking: 'thinking',
	effort: 'effort',
	native_mcp: 'native MCP',
	documents: 'documents',
	audio_in: 'transcription',
	audio_out: 'speech',
	image_out: 'image generation',
}

/**
 * Probe state → light colour. Grey covers both "not configured" and "still
 * checking": neither says anything is wrong.
 */
const STATE_TONES = {
	unconfigured: 'grey',
	error: 'red',
	degraded: 'orange',
	ok: 'green',
}

/**
 * The form values a provider description stands for.
 *
 * @param {Array} fields - the provider's schema fields
 * @return {object} `{fieldId: value}`
 */
function storedValues(fields) {
	const values = {}
	for (const field of fields) {
		// Sensitive fields never carry a value from the server; an empty
		// box means "leave the stored key alone", so they start blank
		// and are only submitted when the admin types something.
		if (field.sensitive) {
			values[field.id] = ''
		} else if (field.type === 'multiselect') {
			// A list field is always a list, so an untouched card submits
			// the same shape the backend validates.
			values[field.id] = Array.isArray(field.value) ? [...field.value] : []
		} else {
			values[field.id] = field.value ?? ''
		}
	}
	return values
}

/**
 * Whether two values of a field mean the same. Inputs change the type: a number
 * comes back as a string, and a cleared select as null.
 *
 * @param {object} field - the schema field
 * @param {string|number|boolean|Array|null} a - one value
 * @param {string|number|boolean|Array|null} b - the other value
 * @return {boolean}
 */
function sameValue(field, a, b) {
	if (field.type === 'checkbox') {
		return !!a === !!b
	}
	if (field.type === 'multiselect') {
		return JSON.stringify(a) === JSON.stringify(b)
	}
	return String(a ?? '') === String(b ?? '')
}

export default {
	name: 'ProviderCard',
	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		SchemaField,
	},

	props: {
		/** A provider description from /api/providers or /api/admin/providers. */
		provider: {
			type: Object,
			required: true,
		},

		/** 'admin' writes instance config, 'user' writes personal overrides. */
		scope: {
			type: String,
			required: true,
		},

		defaultProvider: {
			type: String,
			default: '',
		},

		refreshing: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['makeDefault', 'refreshModels', 'saved'],
	data() {
		return {
			open: false,
			saving: false,
			testing: false,
			/** Id of the action field whose request is in flight, '' when idle. */
			runningAction: '',
			message: '',
			messageType: 'success',
			draft: {},
			/** The values the draft started from, to tell what is unsaved. */
			stored: {},
			// null until the first probe answers — the light stays grey and the
			// card renders immediately rather than waiting on an outbound call.
			health: null,
		}
	},

	computed: {
		isDefault() {
			return this.provider.id === this.defaultProvider
		},

		modelProfileText() {
			const p = this.provider.modelProfile
			if (!p) {
				return ''
			}
			const parts = []
			switch (p.thinking) {
				case 'always_on':
					parts.push(t('aiquila', 'Always thinks — it cannot be turned off; lower the effort to save cost.'))
					break
				case 'adaptive_by_default':
					parts.push(p.off_max_effort
						? t('aiquila', 'Thinks on its own unless turned off; with thinking off it runs at most at effort "{effort}".', { effort: p.off_max_effort })
						: t('aiquila', 'Thinks on its own unless turned off.'))
					break
				case 'off_by_default':
					parts.push(t('aiquila', 'Thinks only when thinking is turned on.'))
					break
				default:
					parts.push(t('aiquila', 'No thinking.'))
			}
			if (p.efforts && p.efforts.length) {
				parts.push(t('aiquila', 'Effort: {efforts} (default {effort}).', {
					efforts: p.efforts.join(', '),
					effort: p.default_effort,
				}))
			}
			return p.model + ': ' + parts.join(' ')
		},

		fields() {
			return this.provider.fields || []
		},

		/** Fields whose value in the form is not the stored one. */
		unsavedFields() {
			return this.fields.filter((f) => !sameValue(f, this.draft[f.id], this.stored[f.id]))
		},

		dirty() {
			return this.unsavedFields.length > 0
		},

		/**
		 * The test runs on the stored settings, so it would silently ignore
		 * these edits. Only the admin test accepts an API key from the form.
		 */
		testNeedsSave() {
			return this.unsavedFields.some((f) => this.scope !== 'admin' || f.id !== 'api_key')
		},

		basicFields() {
			return this.fields.filter((f) => (f.group || 'basic') === 'basic' && this.isVisible(f))
		},

		advancedFields() {
			return this.fields.filter((f) => f.group === 'advanced' && this.isVisible(f))
		},

		capabilityChips() {
			const caps = this.provider.capabilities || {}
			return Object.keys(CAPABILITY_LABELS)
				.filter((key) => caps[key])
				.map((key) => CAPABILITY_LABELS[key])
		},

		/**
		 * Does it actually work? A separate question from `status`, which says
		 * which configuration applies — a provider can be the default, on the
		 * instance key, and still be answering 401.
		 */
		light() {
			if (this.health === null) {
				return { tone: 'grey', title: t('aiquila', 'Checking the provider…') }
			}
			return {
				tone: STATE_TONES[this.health.state] || 'grey',
				// The message is the only non-colour carrier of the state, so it
				// doubles as the tooltip and the accessible label.
				title: this.health.message || '',
			}
		},

		/**
		 * The personal page cares whether *this user* can talk to the provider,
		 * so an inherited instance key reads differently from a personal one.
		 */
		status() {
			if (!this.provider.configured) {
				return { kind: 'unconfigured', label: t('aiquila', 'Not configured') }
			}
			if (this.isDefault) {
				return { kind: 'default', label: t('aiquila', 'Default') }
			}
			if (this.scope === 'user' && !this.provider.hasUserKey) {
				return { kind: 'inherited', label: t('aiquila', 'Using the instance key') }
			}
			return { kind: 'ready', label: t('aiquila', 'Ready') }
		},
	},

	watch: {
		// Any reload of the list replaces the provider object, also one that
		// another card caused.
		provider: {
			immediate: true,
			handler() {
				this.updateDraft()
			},
		},
	},

	mounted() {
		this.refreshHealth()
	},

	methods: {
		/**
		 * Honour a field's `visible_if`: show it only while the named sibling
		 * holds one of the listed values, read from the live draft so switching
		 * the auth mode reveals its fields immediately.
		 *
		 * Display only — the value of a hidden field is still submitted, which
		 * is deliberate: an admin flipping between auth modes should not lose
		 * the username they typed for the other one.
		 */
		isVisible(field) {
			const condition = field.visible_if
			if (!condition) {
				return true
			}
			return (condition.in || []).includes(this.draft[condition.field])
		},

		t,
		/** One probe per card, fired lazily so the page never waits on providers. */
		async refreshHealth() {
			try {
				const { data } = await getProviderStatus(this.provider.id, this.scope)
				this.health = data
			} catch (err) {
				this.health = {
					state: 'error',
					reason: 'unreachable',
					message: err.response?.data?.error || err.message,
				}
			}
			return this.health
		},

		/** Take over the stored values, except where the form has unsaved edits. */
		updateDraft() {
			const edits = this.unsavedFields.map((f) => [f.id, this.draft[f.id]])
			this.stored = storedValues(this.fields)
			this.draft = { ...this.stored, ...Object.fromEntries(edits) }
		},

		setValue(id, value) {
			this.draft = { ...this.draft, [id]: value }
			// A result on screen belongs to the values before this edit.
			this.message = ''
		},

		/** Only send what the user actually touched, so blanks don't wipe keys. */
		payload() {
			const values = {}
			for (const field of this.fields) {
				const value = this.draft[field.id]
				if (field.sensitive && value === '') {
					continue
				}
				values[field.id] = value
			}
			return values
		},

		async save() {
			this.saving = true
			this.message = ''
			try {
				const submitted = { ...this.draft }
				const call = this.scope === 'admin' ? saveAdminProvider : saveUserProvider
				const { data } = await call(this.provider.id, this.payload())
				this.stored = submitted
				if (data.rejected?.length) {
					this.messageType = 'warning'
					this.message = t('aiquila', 'Saved, but these settings are not yours to change: {fields}', {
						fields: data.rejected.join(', '),
					})
				} else {
					this.messageType = 'success'
					this.message = t('aiquila', 'Saved.')
				}
				this.refreshHealth()
				this.$emit('saved')
			} catch (err) {
				this.messageType = 'error'
				this.message = err.response?.data?.error || err.message
			} finally {
				this.saving = false
			}
		},

		/**
		 * Schema-declared button. The answer's `value` (e.g. a revealed salt) is
		 * shown in the card's note area, which is the only place it is exposed.
		 */
		async runAction(actionId) {
			this.runningAction = actionId
			this.message = ''
			try {
				const { data } = await runProviderAction(this.provider.id, actionId)
				this.messageType = data.success ? 'success' : 'error'
				this.message = [data.message, data.value].filter(Boolean).join(' ')
					|| t('aiquila', 'Done.')
			} catch (err) {
				this.messageType = 'error'
				this.message = err.response?.data?.error || err.message
			} finally {
				this.runningAction = ''
			}
		},

		/**
		 * Admin scope sends a real completion and can check a key typed into the
		 * form before it is saved. User scope re-runs the probe instead: it is
		 * read-only, costs no tokens, and — unlike the admin test — never swaps
		 * the stored key out from under a concurrent request.
		 */
		async test() {
			if (this.scope !== 'admin') {
				this.testing = true
				this.message = ''
				const health = await this.refreshHealth()
				this.messageType = health.state === 'ok' ? 'success' : (health.state === 'degraded' ? 'warning' : 'error')
				this.message = health.message || t('aiquila', 'No answer from the provider.')
				this.testing = false
				return
			}

			this.testing = true
			this.message = ''
			try {
				const { data } = await testProvider(this.provider.id, this.draft.api_key || '')
				this.messageType = data.success ? 'success' : 'error'
				this.message = data.success
					? t('aiquila', 'Connection works. The provider answered: {response}', { response: data.message })
					: data.message
			} catch (err) {
				this.messageType = 'error'
				this.message = err.response?.data?.error || err.message
			} finally {
				this.testing = false
				this.refreshHealth()
			}
		},
	},
}
</script>

<style scoped>
.provider-card {
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	padding: 12px 16px;
	background-color: var(--color-main-background);
}

.provider-card--default {
	border-color: var(--color-primary-element);
}

.provider-card--open {
	grid-column: 1 / -1;
}

.provider-card__head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
}

.provider-card__name {
	font-weight: 600;
}

.provider-card__summary {
	display: flex;
	align-items: baseline;
	gap: 8px;
	margin: 4px 0 0 4px;
	font-size: 0.9em;
}

.provider-card__light {
	flex: none;
	width: 10px;
	height: 10px;
	border-radius: 50%;
	align-self: center;
	background-color: var(--color-text-maxcontrast);
}

.provider-card__light--green {
	background-color: var(--color-success);
}

.provider-card__light--orange {
	background-color: var(--color-warning);
}

.provider-card__light--red {
	background-color: var(--color-error);
}

.provider-card__status--default {
	color: var(--color-primary-element);
	font-weight: 600;
}

.provider-card__status--ready {
	color: var(--color-success);
}

.provider-card__status--inherited,
.provider-card__status--unconfigured {
	color: var(--color-text-maxcontrast);
}

.provider-card__model {
	color: var(--color-text-maxcontrast);
	font-family: var(--font-face-monospace, monospace);
}

.provider-card__profile {
	margin: 4px 0 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.provider-card__hint {
	margin-top: 8px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.provider-card__caps {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin: 8px 0 0 4px;
	padding: 0;
	list-style: none;
}

.provider-card__cap {
	padding: 1px 8px;
	border-radius: var(--border-radius-pill, 16px);
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 0.8em;
}

.provider-card__body {
	margin-top: 16px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

.provider-card__advanced {
	margin-bottom: 16px;
}

.provider-card__advanced summary {
	cursor: pointer;
	padding: 8px 0;
	font-weight: 600;
}

.provider-card__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}
</style>
