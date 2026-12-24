// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SchemaField from '../components/settings/SchemaField.vue'
import { searchPrincipals } from '../settings-api.js'

vi.mock('../settings-api.js', () => ({ searchPrincipals: vi.fn() }))

const input = (name) => ({ name, props: ['modelValue', 'placeholder', 'type'], emits: ['update:modelValue'], template: '<div />' })
const stubs = {
	NcButton: { emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' },
	NcCheckboxRadioSwitch: input('NcCheckboxRadioSwitch'),
	NcPasswordField: input('NcPasswordField'),
	NcSelect: {
		name: 'NcSelect',
		props: ['modelValue', 'options', 'placeholder', 'clearable', 'selectable', 'taggable', 'loading'],
		emits: ['search', 'update:modelValue'],
		template: '<div><span v-for="o in options" class="option"><slot name="option" :label="o" /></span></div>',
	},
	NcTextArea: input('NcTextArea'),
	NcTextField: input('NcTextField'),
}

function field(descriptor, props = {}) {
	return mount(SchemaField, {
		props: { field: { id: 'f', title: 'Field', ...descriptor }, providerId: 'p', ...props },
		global: { stubs },
	})
}

beforeEach(() => {
	vi.mocked(searchPrincipals).mockReset()
})

afterEach(() => {
	vi.useRealTimers()
	vi.unstubAllGlobals()
})

it.each([
	['checkbox', 'NcCheckboxRadioSwitch', '1', true],
	['password', 'NcPasswordField', null, ''],
	['textarea', 'NcTextArea', 'a', 'a'],
	['text', 'NcTextField', null, ''],
	['number', 'NcTextField', 5, '5'],
	['text', 'NcTextField', '', ''],
	['select', 'NcSelect', '', null],
])('renders %s as %s and passes its value on', (type, name, modelValue, shown) => {
	const wrapper = field({ type }, { modelValue })
	const control = wrapper.findComponent({ name })
	expect(control.props('modelValue')).toBe(shown)
	control.vm.$emit('update:modelValue', 'new')

	expect(wrapper.emitted('update:modelValue')).toEqual([['new']])
})

describe('placeholders', () => {
	it.each([
		[{ hasValue: true }, false, 'Key configured — enter a new one to replace it'],
		[{ hasValue: true }, true, 'Personal key configured — enter a new one to replace it'],
		[{}, true, 'Leave blank to use the instance key'],
		[{ optional: true }, false, 'Optional — leave blank if the endpoint needs no auth'],
		[{}, false, 'Enter an API key…'],
	])('a key field %j, user scope %s', (descriptor, userScope, expected) => {
		expect(field({ type: 'password', ...descriptor }, { userScope }).findComponent({ name: 'NcPasswordField' }).props('placeholder')).toBe(expected)
	})

	it('a user field names the value it inherits', () => {
		const shown = (inherited) => field({ type: 'text', inherited }, { userScope: true }).findComponent({ name: 'NcTextField' }).props('placeholder')

		expect(shown(0)).toBe('(instance default: 0)')
		expect(shown('')).toBe('(instance default)')
	})

	it('a stored multi-line secret says so', () => {
		expect(field({ type: 'textarea', sensitive: true, hasValue: true }).findComponent({ name: 'NcTextArea' }).props('placeholder'))
			.toBe('Configured — enter new lines to replace them')
	})
})

it('disables models that cannot chat and says which', () => {
	const wrapper = field({
		type: 'select',
		options: ['good', 'embed'],
		option_details: { good: { label: 'Good' }, embed: { selectable: false, status: 'incompatible', message: 'Embeddings only' } },
	})
	const selectable = wrapper.findComponent({ name: 'NcSelect' }).props('selectable')

	expect([selectable('good'), selectable({ label: 'embed' }), selectable('typed')]).toEqual([true, false, true])
	expect(wrapper.findAll('.option').map((o) => o.text())).toEqual(['Good (good)', expect.stringMatching(/^embed\s*can't chat$/)])
	expect(wrapper.find('.schema-field__option--disabled').attributes('title')).toBe('Embeddings only')
})

describe('action', () => {
	it('asks before a destructive one', async () => {
		vi.stubGlobal('confirm', vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true))
		const wrapper = field({ type: 'action', confirm: true })
		await wrapper.find('button').trigger('click')
		expect(wrapper.emitted('action')).toBeUndefined()
		await wrapper.find('button').trigger('click')

		expect(wrapper.emitted('action')).toEqual([['f']])
	})
})

describe('principal picker', () => {
	it('searches once per burst and stores ids', async () => {
		vi.useFakeTimers()
		searchPrincipals.mockResolvedValue({ data: { users: [{ id: 'u', label: 'User' }], groups: [{ id: 'g', label: 'Group' }] } })
		const wrapper = field({ type: 'multiselect', principal_type: 'group' }, { modelValue: ['g', 'other'] })
		const select = wrapper.findComponent({ name: 'NcSelect' })
		select.vm.$emit('search', 'g')
		select.vm.$emit('search', 'gr')
		await vi.advanceTimersByTimeAsync(300)

		expect(searchPrincipals.mock.calls).toEqual([['gr']])
		expect(select.props('options')).toEqual([{ id: 'g', label: 'Group' }])
		expect(select.props('modelValue')).toEqual([{ id: 'g', label: 'Group' }, { id: 'other', label: 'other' }])
		select.vm.$emit('update:modelValue', [{ id: 'g', label: 'Group' }])
		expect(wrapper.emitted('update:modelValue')).toEqual([[['g']]])
	})

	it('offers nothing when the search fails', async () => {
		vi.useFakeTimers()
		searchPrincipals.mockRejectedValue(new Error('500'))
		const select = field({ type: 'multiselect' }).findComponent({ name: 'NcSelect' })
		select.vm.$emit('search', 'x')
		await vi.advanceTimersByTimeAsync(300)
		await flushPromises()

		expect(select.props()).toMatchObject({ options: [], loading: false })
	})
})
