<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="schema-field">
		<!--
			One renderer for every provider field. The backend describes type,
			scope, options and current value, so adding a provider needs no
			change here — which is the whole point of the schema.
		-->
		<NcCheckboxRadioSwitch
			v-if="field.type === 'checkbox'"
			:modelValue="!!modelValue"
			@update:modelValue="emit">
			{{ field.title }}
		</NcCheckboxRadioSwitch>

		<!--
			A button, not a value: the parent POSTs the field id to the provider
			action endpoint. Whatever comes back (e.g. a revealed salt) is shown
			by the parent, not here.
		-->
		<template v-else-if="field.type === 'action'">
			<label class="schema-field__label">{{ field.title }}</label>
			<NcButton :disabled="actionRunning" @click="runAction">
				{{ field.button_label || t('aiquila', 'Run') }}
			</NcButton>
		</template>

		<template v-else>
			<label class="schema-field__label" :for="inputId">{{ field.title }}</label>

			<!--
				Principal picker for the per-provider access lists. There is no
				fixed option list — the backend answers as the admin types — so
				this branch owns its own async search, unlike the plain select
				whose options arrive with the schema.
			-->
			<NcSelect
				v-if="field.type === 'multiselect'"
				:modelValue="selectedPrincipals"
				:inputId="inputId"
				:options="principalOptions"
				:placeholder="field.placeholder || t('aiquila', 'Search users and groups…')"
				:loading="principalsLoading"
				:multiple="true"
				:keepOpen="true"
				label="label"
				@search="onPrincipalSearch"
				@update:modelValue="emitPrincipals" />

			<!--
				Model fields from a provider that reports capabilities carry
				`option_details`: models that cannot chat are shown disabled,
				with the reason as a tooltip, and `taggable` lets an admin type
				an id the list does not know yet.
			-->
			<NcSelect
				v-else-if="field.type === 'select'"
				:modelValue="modelValue || null"
				:inputId="inputId"
				:options="field.options || []"
				:placeholder="selectPlaceholder"
				:clearable="clearable"
				:selectable="isSelectable"
				:taggable="!!field.taggable"
				@update:modelValue="emit">
				<template v-if="field.option_details" #option="{ label }">
					<span
						class="schema-field__option"
						:class="{ 'schema-field__option--disabled': !isSelectable(label) }"
						:title="optionDetail(label)?.message || ''">
						{{ optionText(label) }}
						<span v-if="optionBadge(label)" class="schema-field__badge">{{ optionBadge(label) }}</span>
					</span>
				</template>
			</NcSelect>

			<NcPasswordField
				v-else-if="field.type === 'password'"
				:modelValue="modelValue || ''"
				:label="field.title"
				:labelVisible="false"
				:placeholder="passwordPlaceholder"
				@update:modelValue="emit" />

			<!--
				Multi-line secret (the local provider's extra request headers).
				Like the password field it never receives a value from the
				server, so the placeholder is what tells the admin whether one
				is already stored.
			-->
			<NcTextArea
				v-else-if="field.type === 'textarea'"
				:id="inputId"
				:modelValue="stringValue"
				:label="field.title"
				:labelVisible="false"
				:rows="4"
				:placeholder="textareaPlaceholder"
				@update:modelValue="emit" />

			<NcTextField
				v-else
				:id="inputId"
				:modelValue="stringValue"
				:label="field.title"
				:labelVisible="false"
				:type="field.type === 'number' ? 'number' : 'text'"
				:placeholder="textPlaceholder"
				@update:modelValue="emit" />
		</template>

		<p v-if="field.description" class="schema-field__hint">
			{{ field.description }}
		</p>
		<!-- Set by the backend when the current model cannot honour the value. -->
		<p v-if="field.warning" class="schema-field__warning" role="status">
			{{ field.warning }}
		</p>
		<!-- A remark rather than a problem, e.g. a model that cannot be verified. -->
		<p v-if="field.notice" class="schema-field__hint" role="status">
			{{ field.notice }}
		</p>
		<!-- The live model list failed; the options are the built-in fallback. -->
		<p v-if="field.listing_error" class="schema-field__warning" role="status">
			{{ field.listing_error }}
		</p>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { searchPrincipals } from '../../settings-api.js'

export default {
	name: 'SchemaField',
	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcPasswordField,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	props: {
		/** A field descriptor from the provider settings schema. */
		field: {
			type: Object,
			required: true,
		},

		modelValue: {
			// String first: with Boolean first, Vue casts '' to true and an empty field shows "true".
			// eslint-disable-next-line vue/prefer-prop-type-boolean-first
			type: [String, Boolean, Number, Array, null],
			default: '',
		},

		/** Provider id, used only to keep input ids unique across cards. */
		providerId: {
			type: String,
			required: true,
		},

		/** Personal page: an empty value means "inherit the instance default". */
		userScope: {
			type: Boolean,
			default: false,
		},

		/** Action fields only: the parent's request is in flight. */
		actionRunning: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:modelValue', 'action'],
	data() {
		return {
			/** Options for the principal picker, refreshed as the admin types. */
			principalOptions: [],
			principalsLoading: false,
			/** Labels learned from earlier searches, so stored ids render as names. */
			principalLabels: {},
			searchTimer: null,
		}
	},

	computed: {
		inputId() {
			return `aiquila-${this.providerId}-${this.field.id}`
		},

		/**
		 * NcSelect works in option objects; the field's value is a list of ids.
		 * An id whose display name we have not seen yet renders as the id, which
		 * is still unambiguous.
		 */
		selectedPrincipals() {
			const ids = Array.isArray(this.modelValue) ? this.modelValue : []
			return ids.map((id) => ({ id, label: this.principalLabels[id] || id }))
		},

		stringValue() {
			return this.modelValue === null || this.modelValue === undefined ? '' : String(this.modelValue)
		},

		/** Clearing a user field is how you go back to inheriting. */
		clearable() {
			return this.userScope
		},

		inheritedHint() {
			const inherited = this.field.inherited
			return inherited === '' || inherited === null || inherited === undefined
				? t('aiquila', '(instance default)')
				: t('aiquila', '(instance default: {value})', { value: String(inherited) })
		},

		selectPlaceholder() {
			return this.userScope ? this.inheritedHint : (this.field.placeholder || '')
		},

		textPlaceholder() {
			return this.userScope ? this.inheritedHint : (this.field.placeholder || '')
		},

		textareaPlaceholder() {
			if (this.field.sensitive) {
				return this.field.hasValue
					? t('aiquila', 'Configured — enter new lines to replace them')
					: (this.field.placeholder || '')
			}
			return this.field.placeholder || ''
		},

		passwordPlaceholder() {
			if (this.field.hasValue) {
				return this.userScope
					? t('aiquila', 'Personal key configured — enter a new one to replace it')
					: t('aiquila', 'Key configured — enter a new one to replace it')
			}
			if (this.userScope) {
				return t('aiquila', 'Leave blank to use the instance key')
			}
			return this.field.optional
				? t('aiquila', 'Optional — leave blank if the endpoint needs no auth')
				: t('aiquila', 'Enter an API key…')
		},
	},

	beforeUnmount() {
		clearTimeout(this.searchTimer)
	},

	methods: {
		t,
		/** Compatibility of one model option, or null when none is known. */
		optionDetail(id) {
			return this.field.option_details?.[id] || null
		},

		/** Incompatible and retired models cannot be picked; everything else can. */
		isSelectable(option) {
			const id = typeof option === 'object' && option !== null ? option.label : option
			return this.optionDetail(id)?.selectable !== false
		},

		/** The display name with the id, when the backend reports one. */
		optionText(id) {
			const label = this.optionDetail(id)?.label
			return label && label !== id ? `${label} (${id})` : id
		},

		optionBadge(id) {
			switch (this.optionDetail(id)?.status) {
				case 'incompatible': return t('aiquila', 'can\'t chat')
				case 'retired': return t('aiquila', 'retired')
				case 'deprecated': return t('aiquila', 'deprecated')
				case 'no_tools': return t('aiquila', 'no tools')
				case 'unverified': return t('aiquila', 'not verified')
				case 'unavailable': return t('aiquila', 'use another ID')
				case 'missing': return t('aiquila', 'not listed')
				default: return ''
			}
		},

		emit(value) {
			this.$emit('update:modelValue', value)
		},

		/** Destructive actions ask first; the schema decides which those are. */
		runAction() {
			if (this.field.confirm && !window.confirm(this.field.description || this.field.title)) {
				return
			}
			this.$emit('action', this.field.id)
		},

		/** Emit ids, not option objects — that is what the API stores. */
		emitPrincipals(options) {
			const list = (options || []).map((option) => {
				if (option && typeof option === 'object') {
					this.principalLabels[option.id] = option.label || option.id
					return option.id
				}
				return option
			})
			this.$emit('update:modelValue', list)
		},

		/**
		 * Debounced so a burst of keystrokes makes one request. The field's
		 * `principal_type` decides which half of the answer is offered, so a
		 * "blocked groups" picker never lists users.
		 */
		onPrincipalSearch(query) {
			clearTimeout(this.searchTimer)
			this.searchTimer = setTimeout(() => this.loadPrincipals(query), 300)
		},

		async loadPrincipals(query) {
			this.principalsLoading = true
			try {
				const { data } = await searchPrincipals(query || '')
				const wanted = this.field.principal_type === 'group' ? data.groups : data.users
				this.principalOptions = wanted || []
				this.principalOptions.forEach((option) => {
					this.principalLabels[option.id] = option.label || option.id
				})
			} catch {
				this.principalOptions = []
			} finally {
				this.principalsLoading = false
			}
		},
	},
}
</script>

<style scoped>
.schema-field {
	margin-bottom: 16px;
}

.schema-field__label {
	display: block;
	margin-bottom: 4px;
	font-weight: 600;
}

.schema-field__hint {
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	line-height: 1.4;
}

.schema-field__option--disabled {
	color: var(--color-text-maxcontrast);
}

.schema-field__badge {
	margin-inline-start: 6px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 10px);
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
}

.schema-field__warning {
	margin-top: 4px;
	color: var(--color-warning-text, var(--color-warning));
	font-size: 0.9em;
	line-height: 1.4;
}
</style>
