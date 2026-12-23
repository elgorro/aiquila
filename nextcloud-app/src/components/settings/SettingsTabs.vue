<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="settings-tabs">
		<!--
			Nextcloud has no page-level tab component, so the idiomatic segmented
			control is NcRadioGroup with NcRadioGroupButton. It stays a real radio
			group (a fieldset with a legend), which is what gives us keyboard
			navigation and screen-reader semantics for free. The legend is the
			group's accessible name and is hidden visually.

			NcRadioGroupButton does not give its inputs a shared name, so the
			browser does not treat them as one group and the arrow keys do
			nothing. onKeydown restores them until upstream fixes it:
			https://github.com/nextcloud-libraries/nextcloud-vue/issues/9278
		-->
		<NcRadioGroup
			class="settings-tabs__bar"
			:modelValue="modelValue"
			:label="t('aiquila', 'Settings sections')"
			hideLabel
			@keydown="onKeydown"
			@update:modelValue="select">
			<NcRadioGroupButton
				v-for="tab in tabs"
				:key="tab.id"
				:value="tab.id"
				:label="tab.label" />
		</NcRadioGroup>

		<div class="settings-tabs__panel">
			<slot :name="modelValue" />
		</div>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'

export default {
	name: 'SettingsTabs',
	components: { NcRadioGroup, NcRadioGroupButton },
	props: {
		/** @type {{id: string, label: string}[]} */
		tabs: {
			type: Array,
			required: true,
		},

		modelValue: {
			type: String,
			required: true,
		},
	},

	emits: ['update:modelValue'],
	mounted() {
		this.selectFromHash()
		window.addEventListener('hashchange', this.selectFromHash)
	},

	beforeUnmount() {
		window.removeEventListener('hashchange', this.selectFromHash)
	},

	methods: {
		t,

		/**
		 * The hash makes a tab linkable, so an admin can be pointed straight at
		 * the one that matters ("see Settings → AIquila#mcp"). It can also change
		 * while the page is open, which does not mount the component again.
		 */
		selectFromHash() {
			const fromHash = window.location.hash.replace('#', '')
			if (fromHash && this.tabs.some((t) => t.id === fromHash) && fromHash !== this.modelValue) {
				this.$emit('update:modelValue', fromHash)
			}
		},

		select(id) {
			if (!id || id === this.modelValue) {
				return
			}
			this.$emit('update:modelValue', id)
			window.history.replaceState(null, '', `#${id}`)
		},

		/**
		 * Arrow keys, Home and End move the selection and the focus the way a
		 * native radio group does. Remove once NcRadioGroupButton shares a name
		 * between its inputs (nextcloud-libraries/nextcloud-vue#9278).
		 *
		 * @param {KeyboardEvent} event the keydown on the group
		 */
		onKeydown(event) {
			const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key]
			const edge = event.key === 'Home' || event.key === 'End'
			if ((!step && !edge) || !event.target.matches('input[type="radio"]')) {
				return
			}
			event.preventDefault()
			const ids = this.tabs.map((tab) => tab.id)
			const current = ids.indexOf(event.target.value)
			let next
			if (event.key === 'Home') {
				next = 0
			} else if (event.key === 'End') {
				next = ids.length - 1
			} else {
				next = (current + step + ids.length) % ids.length
			}
			this.select(ids[next])
			this.$el.querySelectorAll('input[type="radio"]')[next]?.focus()
		},
	},
}
</script>

<style scoped>
.settings-tabs__bar {
	margin-bottom: 24px;
}

.settings-tabs__panel {
	max-width: 900px;
}
</style>
