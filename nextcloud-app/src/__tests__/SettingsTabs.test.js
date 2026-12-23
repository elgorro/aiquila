// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import SettingsTabs from '../components/settings/SettingsTabs.vue'

const tabs = [
	{ id: 'providers', label: 'Providers' },
	{ id: 'defaults', label: 'Defaults' },
	{ id: 'mcp', label: 'MCP servers' },
]

// The real NcRadioGroup and NcRadioGroupButton, not stubs: the keyboard
// handler works around how they render (#9278 upstream), so a stub would hide
// exactly what the test is about. They render once more after mounting and
// replace their inputs, so wait for that before touching an input.
async function mountTabs(modelValue = 'defaults') {
	let wrapper = null
	wrapper = mount(SettingsTabs, {
		props: {
			tabs,
			modelValue,
			'onUpdate:modelValue': (id) => wrapper?.setProps({ modelValue: id }),
		},
		attachTo: document.body,
	})
	await flushPromises()
	return wrapper
}

function radio(wrapper, id) {
	return wrapper.find(`input[type="radio"][value="${id}"]`)
}

// Changes the hash the way a link does and waits for the event, which browsers
// and happy-dom fire asynchronously. Don't set it with replaceState: happy-dom
// fires hashchange for that too, late and against the HTML spec.
async function setHash(hash) {
	const changed = new Promise((resolve) => {
		window.addEventListener('hashchange', resolve, { once: true })
	})
	window.location.hash = hash
	await changed
	await flushPromises()
}

describe('SettingsTabs', () => {
	afterEach(() => {
		document.body.innerHTML = ''
		window.history.replaceState(null, '', '/')
	})

	it('renders one radio per tab in a labelled group, the current one checked', async () => {
		const wrapper = await mountTabs()
		expect(wrapper.find('fieldset legend').text()).toBe('Settings sections')
		expect(wrapper.findAll('input[type="radio"]')).toHaveLength(3)
		expect(radio(wrapper, 'defaults').element.checked).toBe(true)
		expect(radio(wrapper, 'providers').element.checked).toBe(false)
	})

	it.each([
		['ArrowRight', 'mcp'],
		['ArrowDown', 'mcp'],
		['ArrowLeft', 'providers'],
		['ArrowUp', 'providers'],
		['Home', 'providers'],
		['End', 'mcp'],
	])('%s selects and focuses %s, and links it in the hash', async (key, expected) => {
		const wrapper = await mountTabs('defaults')
		await radio(wrapper, 'defaults').trigger('keydown', { key })

		expect(wrapper.emitted('update:modelValue')).toEqual([[expected]])
		expect(document.activeElement).toBe(radio(wrapper, expected).element)
		expect(window.location.hash).toBe(`#${expected}`)
	})

	it('wraps around at both ends', async () => {
		const last = await mountTabs('mcp')
		await radio(last, 'mcp').trigger('keydown', { key: 'ArrowRight' })
		expect(last.emitted('update:modelValue')).toEqual([['providers']])
		last.unmount()

		const first = await mountTabs('providers')
		await radio(first, 'providers').trigger('keydown', { key: 'ArrowLeft' })
		expect(first.emitted('update:modelValue')).toEqual([['mcp']])
	})

	it('leaves other keys alone', async () => {
		const wrapper = await mountTabs()
		await radio(wrapper, 'defaults').trigger('keydown', { key: 'a' })
		expect(wrapper.emitted('update:modelValue')).toBeUndefined()
	})

	it('opens the tab named in the URL hash', async () => {
		await setHash('#mcp')
		const wrapper = await mountTabs('providers')
		expect(wrapper.emitted('update:modelValue')).toEqual([['mcp']])
	})

	it('follows a hash change while the page is open', async () => {
		const wrapper = await mountTabs('providers')
		await setHash('#mcp')
		expect(wrapper.emitted('update:modelValue')).toEqual([['mcp']])
		expect(radio(wrapper, 'mcp').element.checked).toBe(true)
	})

	it('ignores a hash that names no tab', async () => {
		const wrapper = await mountTabs('providers')
		await setHash('#nope')
		expect(wrapper.emitted('update:modelValue')).toBeUndefined()
		expect(radio(wrapper, 'providers').element.checked).toBe(true)
	})

	it('removes its hashchange listener when unmounted', async () => {
		const added = vi.spyOn(window, 'addEventListener')
		const removed = vi.spyOn(window, 'removeEventListener')
		const wrapper = await mountTabs()
		const [, listener] = added.mock.calls.find(([type]) => type === 'hashchange')
		wrapper.unmount()
		expect(removed).toHaveBeenCalledWith('hashchange', listener)
	})
})
