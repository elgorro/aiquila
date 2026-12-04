// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CoworkerRunHistory from '../components/CoworkerRunHistory.vue'
import { getCoworkerRun, getCoworkerRuns, stopCoworker } from '../api.js'

vi.mock('../api.js', () => ({
	getCoworkerRun: vi.fn(),
	getCoworkerRuns: vi.fn(),
	stopCoworker: vi.fn(),
}))

let currentUser = { uid: 'alice' }
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => currentUser,
}))

function run(overrides = {}) {
	return {
		id: 1,
		status: 'success',
		userId: 'alice',
		itemsProcessed: 2,
		itemsTotal: 2,
		itemsFailed: 0,
		itemsSkipped: 0,
		startedAt: 1700000000,
		finishedAt: 1700000060,
		startedBy: 'manual',
		summary: 'Done\nsecond line',
		error: null,
		...overrides,
	}
}

async function mountWith(runs) {
	getCoworkerRuns.mockResolvedValue({ data: runs })
	const wrapper = mount(CoworkerRunHistory, { props: { coworkerId: 7 } })
	await flushPromises()
	return wrapper
}

function toggleOf(wrapper, index = 0) {
	return wrapper.findAll('button.toggle')[index]
}

beforeEach(() => {
	currentUser = { uid: 'alice' }
	vi.mocked(getCoworkerRun).mockReset()
	vi.mocked(getCoworkerRuns).mockReset()
	vi.mocked(stopCoworker).mockReset()
})

describe('CoworkerRunHistory', () => {
	it('lists the runs and labels a pending one as waiting for a batch', async () => {
		const wrapper = await mountWith([
			run({ id: 1, status: 'pending', startedBy: 'schedule' }),
			run({ id: 2, status: 'cancelled' }),
			run({ id: 3, itemsFailed: 1 }),
		])

		expect(getCoworkerRuns).toHaveBeenCalledWith(7)
		const statuses = wrapper.findAll('.status').map((s) => s.text())
		expect(statuses).toEqual(['Waiting for batch', 'Cancelled', 'success'])
		expect(wrapper.find('.origin').text()).toBe('scheduled')
		expect(wrapper.find('.failed').text()).toBe('1 failed')
		// Only the first line of the summary goes in the row.
		expect(wrapper.find('.summary').text()).toBe('Done')
	})

	it('shows the empty state when the list cannot be loaded', async () => {
		getCoworkerRuns.mockRejectedValue(new Error('500'))
		const wrapper = mount(CoworkerRunHistory, { props: { coworkerId: 7 } })
		await flushPromises()

		expect(wrapper.text()).toContain('No runs yet.')
	})

	it('offers Stop only for an active run', async () => {
		const wrapper = await mountWith([
			run({ id: 1, status: 'running' }),
			run({ id: 2, status: 'pending' }),
			run({ id: 3, status: 'error' }),
		])

		const rows = wrapper.findAll('.run')
		expect(rows.map((r) => r.find('button.stop').exists())).toEqual([true, true, false])
	})

	it('fetches a finished run\'s log once', async () => {
		getCoworkerRun.mockResolvedValue({ data: { log: [{ ts: 1700000001, level: 'warn', message: 'slow' }] } })
		const wrapper = await mountWith([run()])

		await toggleOf(wrapper).trigger('click')
		await flushPromises()
		expect(wrapper.find('.log-level').text()).toBe('Warning')
		expect(wrapper.find('.log-message').text()).toBe('slow')

		await toggleOf(wrapper).trigger('click') // close
		await toggleOf(wrapper).trigger('click') // reopen
		await flushPromises()
		expect(getCoworkerRun).toHaveBeenCalledTimes(1)
	})

	it('refetches an active run\'s log on every open', async () => {
		getCoworkerRun.mockResolvedValue({ data: { log: [] } })
		const wrapper = await mountWith([run({ status: 'running' })])

		await toggleOf(wrapper).trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('No log entries for this run.')
		await toggleOf(wrapper).trigger('click')
		await toggleOf(wrapper).trigger('click')
		await flushPromises()

		expect(getCoworkerRun).toHaveBeenCalledTimes(2)
	})

	it('says so when the log cannot be loaded', async () => {
		getCoworkerRun.mockRejectedValue(new Error('404'))
		const wrapper = await mountWith([run()])

		await toggleOf(wrapper).trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The log could not be loaded.')
		expect(toggleOf(wrapper).attributes('aria-expanded')).toBe('true')
	})

	describe('log item links', () => {
		async function itemElement(item, runOverrides = {}) {
			getCoworkerRun.mockResolvedValue({ data: { log: [{ ts: 1, level: 'info', message: 'ok', item }] } })
			const wrapper = await mountWith([run(runOverrides)])
			await toggleOf(wrapper).trigger('click')
			await flushPromises()
			return wrapper.find('.log-item')
		}

		it('links a file in the viewer\'s own account to Files', async () => {
			const el = await itemElement('/Documents/Q3 report.md')

			expect(el.element.tagName).toBe('A')
			const url = new URL(el.attributes('href'), 'http://nc.test')
			expect(url.pathname).toBe('/index.php/apps/files/')
			expect(url.searchParams.get('dir')).toBe('/Documents')
			expect(url.searchParams.get('openfile')).toBe('Q3 report.md')
		})

		it('uses / as the folder of a file at the root', async () => {
			const el = await itemElement('/notes.txt')

			const url = new URL(el.attributes('href'), 'http://nc.test')
			expect(url.searchParams.get('dir')).toBe('/')
			expect(url.searchParams.get('openfile')).toBe('notes.txt')
		})

		it('shows another account\'s file as text', async () => {
			currentUser = { uid: 'admin' }
			const el = await itemElement('/Documents/a.md')

			expect(el.element.tagName).toBe('SPAN')
			expect(el.text()).toBe('/Documents/a.md')
		})

		it('shows an item that is not a path as text', async () => {
			const el = await itemElement('msg-4711')

			expect(el.element.tagName).toBe('SPAN')
		})
	})

	it('refreshes after Stop, also when the run already ended', async () => {
		stopCoworker.mockRejectedValue(Object.assign(new Error('404'), { response: { status: 404 } }))
		const wrapper = await mountWith([run({ status: 'running' })])
		getCoworkerRuns.mockResolvedValue({ data: [run({ status: 'success' })] })

		await wrapper.find('button.stop').trigger('click')
		await flushPromises()

		expect(stopCoworker).toHaveBeenCalledWith(7)
		expect(getCoworkerRuns).toHaveBeenCalledTimes(2)
		expect(wrapper.find('button.stop').exists()).toBe(false)
	})

	it('closes the open run when a refresh no longer lists it', async () => {
		getCoworkerRun.mockResolvedValue({ data: { log: [] } })
		const wrapper = await mountWith([run({ id: 1 })])
		await toggleOf(wrapper).trigger('click')
		await flushPromises()

		getCoworkerRuns.mockResolvedValue({ data: [run({ id: 2 })] })
		await wrapper.find('.run-history-header button').trigger('click')
		await flushPromises()

		expect(wrapper.find('.detail').exists()).toBe(false)
		expect(getCoworkerRun).toHaveBeenCalledTimes(1)
	})

	it('reloads and collapses when the coworker changes', async () => {
		getCoworkerRun.mockResolvedValue({ data: { log: [] } })
		const wrapper = await mountWith([run()])
		await toggleOf(wrapper).trigger('click')
		await flushPromises()

		await wrapper.setProps({ coworkerId: 8 })
		await flushPromises()

		expect(getCoworkerRuns).toHaveBeenLastCalledWith(8)
		expect(wrapper.find('.detail').exists()).toBe(false)
	})
})
