<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="model-picker">
		<NcSelect
			v-model="providerChoice"
			class="model-picker__select"
			inputId="conversation-provider"
			:options="providerOptions"
			:aria-label-combobox="t('aiquila', 'Provider for this conversation')"
			:placeholder="t('aiquila', 'Provider')"
			:clearable="false"
			:disabled="saving"
			label="label"
			@update:modelValue="onProviderChange" />

		<NcSelect
			v-model="modelChoice"
			class="model-picker__select"
			inputId="conversation-model"
			:options="modelOptions"
			:aria-label-combobox="t('aiquila', 'Model for this conversation')"
			:placeholder="t('aiquila', 'Model')"
			:clearable="false"
			:disabled="saving || modelOptions.length === 0"
			:selectable="isSelectable"
			@update:modelValue="onModelChange">
			<template v-if="modelDetails" #option="{ label }">
				<span
					:class="{ 'model-picker__option--disabled': !isSelectable(label) }"
					:title="modelDetails[label]?.message || ''">
					{{ label }}
				</span>
			</template>
		</NcSelect>

		<span v-if="error" class="model-picker__error">{{ error }}</span>
		<!--
			Why the model this conversation uses is a problem (can't chat, no
			tools, not pulled), in the backend's own words.
		-->
		<span
			v-else-if="modelMessage"
			class="model-picker__notice"
			:class="{ 'model-picker__notice--warning': modelWarning }"
			role="status">
			{{ modelMessage }}
		</span>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { setConversationModel } from '../api.js'
import { getUserProviders } from '../settings-api.js'

/** Sentinel for "no pin — follow my personal default". */
const FOLLOW_DEFAULT = ''

export default {
	name: 'ConversationModelPicker',
	components: { NcSelect },
	props: {
		conversation: {
			type: Object,
			required: true,
		},
	},

	emits: ['conversationUpdated'],
	data() {
		return {
			providers: [],
			defaultProvider: '',
			providerChoice: null,
			modelChoice: null,
			saving: false,
			error: '',
		}
	},

	computed: {
		/**
		 * Only providers this user can actually reach: a card with no key would
		 * pin a conversation to a provider that errors on the next message.
		 */
		usableProviders() {
			return this.providers.filter((p) => p.configured)
		},

		providerOptions() {
			const followLabel = this.providers.find((p) => p.id === this.defaultProvider)?.label || this.defaultProvider
			return [
				{ id: FOLLOW_DEFAULT, label: t('aiquila', 'Follow my default ({provider})', { provider: followLabel }) },
				...this.usableProviders.map((p) => ({ id: p.id, label: p.label })),
			]
		},

		/** The provider actually serving this conversation, pinned or not. */
		effectiveProviderId() {
			return this.conversation.provider || this.defaultProvider
		},

		effectiveProvider() {
			return this.providers.find((p) => p.id === this.effectiveProviderId) || null
		},

		modelField() {
			return this.effectiveProvider?.fields?.find((f) => f.id === 'model') || null
		},

		modelOptions() {
			return this.modelField?.options || []
		},

		/** Per-model compatibility, for providers that report it. */
		modelDetails() {
			return this.modelField?.option_details || null
		},

		/**
		 * The verdict for the model in use: its listed entry, or — for an
		 * unpinned conversation, whose model is the user's default — the
		 * backend's assessment of that default, which also covers a model
		 * missing from the list.
		 */
		modelVerdict() {
			const model = this.modelChoice
			if (!model) {
				return null
			}
			const listed = this.modelDetails?.[model]
			if (listed) {
				return listed
			}
			const status = this.effectiveProvider?.modelStatus
			return status && status.id === model ? status : null
		},

		modelMessage() {
			return this.modelVerdict?.message || ''
		},

		modelWarning() {
			return !['ok', 'unverified'].includes(this.modelVerdict?.status)
		},
	},

	watch: {
		'conversation.id': 'syncFromConversation',
		providers: 'syncFromConversation',
	},

	async mounted() {
		await this.load()
	},

	methods: {
		t,
		/** Models that cannot chat are shown but cannot be picked. */
		isSelectable(option) {
			const id = typeof option === 'object' && option !== null ? option.label : option
			return this.modelDetails?.[id]?.selectable !== false
		},

		async load() {
			try {
				const { data } = await getUserProviders(false)
				this.providers = data.providers
				this.defaultProvider = data.defaultProvider
				this.syncFromConversation()
			} catch (err) {
				this.error = err.response?.data?.error || err.message
			}
		},

		syncFromConversation() {
			const pinned = this.conversation.provider || FOLLOW_DEFAULT
			this.providerChoice = this.providerOptions.find((o) => o.id === pinned) || this.providerOptions[0]
			// An unpinned conversation follows the user's setting for the model
			// too, so its stored model is a snapshot that may belong to a
			// provider it no longer uses. Show what will actually be used.
			this.modelChoice = pinned
				? (this.conversation.model || null)
				: (this.providers.find((p) => p.id === this.defaultProvider)?.currentModel || null)
		},

		async onProviderChange(option) {
			// Send the model as blank so the backend re-snapshots the new
			// provider's default; the old model id means nothing to it.
			await this.persist({ provider: option?.id ?? FOLLOW_DEFAULT, model: '' })
		},

		async onModelChange(model) {
			await this.persist({ model: model || '' })
		},

		async persist(payload) {
			this.saving = true
			this.error = ''
			try {
				const { data } = await setConversationModel(this.conversation.id, payload)
				this.$emit('conversationUpdated', data)
				this.modelChoice = data.model || null
			} catch (err) {
				this.error = err.response?.data?.error || err.message
				this.syncFromConversation()
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.model-picker {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

.model-picker__select {
	min-width: 180px;
}

.model-picker__option--disabled {
	color: var(--color-text-maxcontrast);
}

.model-picker__notice {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.model-picker__notice--warning {
	color: var(--color-warning-text, var(--color-warning));
}

.model-picker__error {
	color: var(--color-error);
	font-size: 0.9em;
}
</style>
