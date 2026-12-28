// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ProviderCard from '../components/settings/ProviderCard.vue'
import { getProviderStatus, runProviderAction, saveAdminProvider, saveUserProvider, testProvider } from '../settings-api.js'

vi.mock('../settings-api.js', () => ({
	getProviderStatus: vi.fn(),
	runProviderAction: vi.fn(),
	saveAdminProvider: vi.fn(),
	saveUserProvider: vi.fn(),
	testProvider: vi.fn(),
}))

const stubs = {
	NcButton: { props: ['disabled'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' },
	NcCheckboxRadioSwitch: { template: '<label><slot /></label>' },
	NcNoteCard: { props: ['type'], template: '<div class="note" :data-type="type"><slot /></div>' },
	SchemaField: { name: 'SchemaField', props: ['field', 'modelValue'], emits: ['update:modelValue', 'action'], template: '<div class="field">{{ field.id }}</div>' },
}

function provider(overrides = {}) {
	return {
		id: 'local',
		label: 'Local',
		configured: true,
		fields: [
			{ id: 'api_key', type: 'password', sensitive: true, hasValue: true },
			{ id: 'model', type: 'text', value: 'm1' },
			{ id: 'auth', type: 'select', value: 'none' },
			{ id: 'username', type: 'text', value: 'joe', visible_if: { field: 'auth', in: ['basic'] } },
			{ id: 'timeout', type: 'number', value: 30, group: 'advanced' },
		],
		...overrides,
	}
}

async function openCard(props = {}) {
	const wrapper = mount(ProviderCard, { props: { provider: provider(), scope: 'admin', ...props }, global: { stubs } })
	await flushPromises()
	await click(wrapper, 'Configure')
	return wrapper
}

const button = (wrapper, label) => wrapper.findAll('button').find((b) => b.text() === label)

async function click(wrapper, label) {
	await button(wrapper, label).trigger('click')
	await flushPromises()
}

async function set(wrapper, id, value) {
	wrapper.findAllComponents({ name: 'SchemaField' }).find((f) => f.props('field').id === id).vm.$emit('update:modelValue', value)
	await flushPromises()
}

const note = (wrapper) => [wrapper.find('.note').attributes('data-type'), wrapper.find('.note').text()]

beforeEach(() => {
	for (const fn of [getProviderStatus, runProviderAction, saveAdminProvider, saveUserProvider, testProvider]) {
		vi.mocked(fn).mockReset()
	}
	getProviderStatus.mockResolvedValue({ data: { state: 'ok', message: 'Works' } })
})

describe('summary', () => {
	it.each([
		[{ configured: false }, {}, 'Not configured'],
		[{}, { defaultProvider: 'local' }, 'Default'],
		[{ hasUserKey: false }, { scope: 'user' }, 'Using the instance key'],
		[{ hasUserKey: true }, { scope: 'user' }, 'Ready'],
	])('%j with %j is "%s"', async (overrides, props, expected) => {
		const wrapper = await openCard({ provider: provider(overrides), ...props })

		expect(wrapper.find('.provider-card__status').text()).toBe(expected)
	})

	it.each([
		['ok', 'green'],
		['degraded', 'orange'],
		['error', 'red'],
		['unconfigured', 'grey'],
	])('state %s lights %s', async (state, tone) => {
		getProviderStatus.mockResolvedValue({ data: { state, message: 'why' } })
		const light = (await openCard()).find('.provider-card__light')

		expect(light.classes()).toContain(`provider-card__light--${tone}`)
		expect(light.attributes('aria-label')).toBe('why')
	})

	it('lights red with the reason when the check itself fails', async () => {
		getProviderStatus.mockRejectedValue(new Error('Network Error'))
		const light = (await openCard()).find('.provider-card__light--red')

		expect(light.attributes('title')).toBe('Network Error')
	})
})

describe('saving', () => {
	it('is possible only after a change', async () => {
		const wrapper = await openCard()
		expect(button(wrapper, 'Save').element.disabled).toBe(true)
		await set(wrapper, 'model', 'm2')

		expect(button(wrapper, 'Save').element.disabled).toBe(false)
	})

	it('is not possible once the change is undone', async () => {
		const wrapper = await openCard()
		await set(wrapper, 'timeout', '60')
		expect(button(wrapper, 'Save').element.disabled).toBe(false)
		// Text inputs return numbers as strings.
		await set(wrapper, 'timeout', '30')

		expect(button(wrapper, 'Save').element.disabled).toBe(true)
	})

	it('leaves an untouched key out, so it is not wiped', async () => {
		saveAdminProvider.mockResolvedValue({ data: {} })
		const wrapper = await openCard()
		await set(wrapper, 'model', 'm2')
		await click(wrapper, 'Save')

		expect(saveAdminProvider.mock.calls).toEqual([['local', { model: 'm2', auth: 'none', username: 'joe', timeout: 30 }]])
		expect(note(wrapper)).toEqual(['success', 'Saved.'])
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('sends a new key, through the user route on the personal page', async () => {
		saveUserProvider.mockResolvedValue({ data: { rejected: ['timeout'] } })
		const wrapper = await openCard({ scope: 'user' })
		await set(wrapper, 'api_key', 'new')
		await click(wrapper, 'Save')

		expect(saveUserProvider.mock.calls[0][1].api_key).toBe('new')
		expect(saveAdminProvider).not.toHaveBeenCalled()
		expect(note(wrapper)).toEqual(['warning', 'Saved, but these settings are not yours to change: timeout'])
	})

	it('keeps the input when it fails', async () => {
		saveAdminProvider.mockRejectedValue({ response: { data: { error: 'Bad URL' } } })
		const wrapper = await openCard()
		await set(wrapper, 'model', 'm2')
		await click(wrapper, 'Save')

		expect(note(wrapper)).toEqual(['error', 'Bad URL'])
		expect(button(wrapper, 'Save').element.disabled).toBe(false)
		expect(wrapper.emitted('saved')).toBeUndefined()
	})
})

describe('when the provider list is reloaded', () => {
	const value = (wrapper, id) => wrapper.findAllComponents({ name: 'SchemaField' }).find((f) => f.props('field').id === id).props('modelValue')
	const reloaded = (values) => provider({ fields: provider().fields.map((f) => (f.id in values ? { ...f, value: values[f.id] } : f)) })

	it('keeps unsaved edits and updates the rest', async () => {
		const wrapper = await openCard()
		await set(wrapper, 'api_key', 'typed')
		await set(wrapper, 'model', 'm2')
		await wrapper.setProps({ provider: reloaded({ model: 'm3', timeout: 90 }) })

		expect(value(wrapper, 'api_key')).toBe('typed')
		expect(value(wrapper, 'model')).toBe('m2')
		expect(value(wrapper, 'timeout')).toBe(90)
		expect(button(wrapper, 'Save').element.disabled).toBe(false)
	})

	it('takes over the stored values after a save, and keeps its message', async () => {
		saveAdminProvider.mockResolvedValue({ data: {} })
		const wrapper = await openCard()
		await set(wrapper, 'api_key', 'typed')
		await set(wrapper, 'model', ' m2 ')
		await click(wrapper, 'Save')
		await wrapper.setProps({ provider: reloaded({ model: 'm2' }) })

		expect(value(wrapper, 'api_key')).toBe('')
		expect(value(wrapper, 'model')).toBe('m2')
		expect(button(wrapper, 'Save').element.disabled).toBe(true)
		expect(note(wrapper)).toEqual(['success', 'Saved.'])
	})

	it('keeps what was typed while a save was running', async () => {
		let finish
		saveAdminProvider.mockReturnValue(new Promise((resolve) => {
			finish = resolve
		}))
		const wrapper = await openCard()
		await set(wrapper, 'model', 'm2')
		await click(wrapper, 'Save')
		await set(wrapper, 'timeout', '60')
		finish({ data: {} })
		await flushPromises()
		await wrapper.setProps({ provider: reloaded({ model: 'm2' }) })

		expect(value(wrapper, 'timeout')).toBe('60')
		expect(button(wrapper, 'Save').element.disabled).toBe(false)
	})
})

it('shows a dependent field once its condition holds', async () => {
	const wrapper = await openCard()
	const ids = () => wrapper.findAll('.field').map((f) => f.text())
	expect(ids()).toEqual(['api_key', 'model', 'auth', 'timeout'])
	await set(wrapper, 'auth', 'basic')

	expect(ids()).toContain('username')
})

describe('test connection', () => {
	it('checks a key before it is saved', async () => {
		testProvider.mockResolvedValue({ data: { success: true, message: 'pong' } })
		const wrapper = await openCard()
		await set(wrapper, 'api_key', 'try-me')
		await click(wrapper, 'Test connection')

		expect(testProvider.mock.calls).toEqual([['local', 'try-me']])
		expect(note(wrapper)).toEqual(['success', 'Connection works. The provider answered: pong'])
	})

	const hint = 'Save first, then test.'

	it.each([
		['admin', {}, false],
		['admin', { api_key: 'new' }, false],
		['admin', { model: 'm2' }, true],
		['admin', { api_key: 'new', model: 'm2' }, true],
		['user', {}, false],
		['user', { api_key: 'new' }, true],
		['user', { model: 'm2' }, true],
	])('on the %s page with %j typed, needs saving first: %s', async (scope, edits, needsSave) => {
		const wrapper = await openCard({ scope })
		for (const [id, value] of Object.entries(edits)) {
			await set(wrapper, id, value)
		}

		expect(button(wrapper, 'Test connection').element.disabled).toBe(needsSave)
		expect(wrapper.text().includes(hint)).toBe(needsSave)
	})

	it('is possible again once the edit is undone or saved', async () => {
		saveAdminProvider.mockResolvedValue({ data: {} })
		const wrapper = await openCard()
		await set(wrapper, 'model', 'm2')
		await set(wrapper, 'model', 'm1')
		expect(button(wrapper, 'Test connection').element.disabled).toBe(false)

		await set(wrapper, 'model', 'm2')
		await click(wrapper, 'Save')
		expect(button(wrapper, 'Test connection').element.disabled).toBe(false)
	})

	it('drops a result when the form changes after it', async () => {
		testProvider.mockResolvedValue({ data: { success: true, message: 'pong' } })
		const wrapper = await openCard()
		await click(wrapper, 'Test connection')
		await set(wrapper, 'model', 'm2')

		expect(wrapper.find('.note').exists()).toBe(false)
	})

	it('only probes on the personal page', async () => {
		getProviderStatus.mockResolvedValue({ data: { state: 'degraded', message: 'Slow' } })
		const wrapper = await openCard({ scope: 'user' })
		await click(wrapper, 'Test connection')

		expect(testProvider).not.toHaveBeenCalled()
		expect(note(wrapper)).toEqual(['warning', 'Slow'])
	})
})

it('shows what a provider action returns', async () => {
	runProviderAction.mockResolvedValue({ data: { success: true, message: 'Salt:', value: 'abc' } })
	const wrapper = await openCard()
	wrapper.findComponent({ name: 'SchemaField' }).vm.$emit('action', 'reveal')
	await flushPromises()

	expect(runProviderAction.mock.calls).toEqual([['local', 'reveal']])
	expect(note(wrapper)).toEqual(['success', 'Salt: abc'])
})
