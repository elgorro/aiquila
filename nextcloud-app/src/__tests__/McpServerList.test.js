// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import McpServerList from '../components/settings/McpServerList.vue'
import {
	authorizeMcpServer,
	createMcpServer,
	deleteMcpServer,
	listMcpServers,
	testMcpServer,
	updateMcpServer,
} from '../settings-api.js'

vi.mock('../settings-api.js', () => ({
	authorizeMcpServer: vi.fn(),
	createMcpServer: vi.fn(),
	deleteMcpServer: vi.fn(),
	listMcpServers: vi.fn(),
	testMcpServer: vi.fn(),
	updateMcpServer: vi.fn(),
}))

// Plain stand-ins for the @nextcloud/vue components: the tests are about this
// component's logic, not the library's rendering.
const stubs = {
	NcButton: { emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' },
	NcDialog: { template: '<div class="dialog"><slot /><slot name="actions" /></div>' },
	NcEmptyContent: { props: ['name'], template: '<div class="empty">{{ name }}</div>' },
	NcNoteCard: { props: ['type'], template: '<div class="note" :data-type="type"><slot /></div>' },
	NcTextField: true,
	NcPasswordField: true,
	NcSelect: true,
}

function server(overrides = {}) {
	return {
		id: 3,
		display_name: 'Tools',
		url: 'https://mcp.example.com/mcp',
		auth_type: 'none',
		is_enabled: true,
		last_status: 'ok',
		last_error: null,
		tool_count: null,
		...overrides,
	}
}

async function mountWith(servers) {
	listMcpServers.mockResolvedValue({ data: servers })
	const wrapper = mount(McpServerList, { global: { stubs } })
	await flushPromises()
	return wrapper
}

function button(wrapper, label) {
	const found = wrapper.findAll('button').find((b) => b.text() === label)
	if (!found) {
		throw new Error(`no button "${label}"`)
	}
	return found
}

beforeEach(() => {
	for (const fn of [authorizeMcpServer, createMcpServer, deleteMcpServer, listMcpServers, testMcpServer, updateMcpServer]) {
		vi.mocked(fn).mockReset()
	}
})

afterEach(() => {
	vi.restoreAllMocks()
	window.history.replaceState(null, '', '/')
})

describe('McpServerList', () => {
	it('shows the empty state with no servers', async () => {
		const wrapper = await mountWith([])

		expect(wrapper.find('.empty').text()).toBe('No MCP servers configured')
	})

	it('accepts the list wrapped in a servers key', async () => {
		listMcpServers.mockResolvedValue({ data: { servers: [server()] } })
		const wrapper = mount(McpServerList, { global: { stubs } })
		await flushPromises()

		expect(wrapper.find('strong').text()).toBe('Tools')
	})

	it.each([
		['ok', 'OK'],
		['degraded', 'Limited'],
		['auth_required', 'Sign-in required'],
		['not_running', 'Not running'],
		['unreachable', 'Unreachable'],
		[null, 'Not checked yet'],
	])('labels the state %s', async (status, label) => {
		const wrapper = await mountWith([server({ last_status: status })])
		const badge = wrapper.find('.mcp-server__status')

		expect(badge.text()).toBe(label)
		expect(badge.classes()).toContain(`mcp-server__status--${status ?? 'unknown'}`)
	})

	describe('meta line', () => {
		it('joins auth type, state and tool count', async () => {
			const wrapper = await mountWith([server({ tool_count: 0 })])

			expect(wrapper.find('.mcp-server__meta span').text()).toBe('none · Enabled · 0 tools')
		})

		it('adds the OAuth state and client type for an OAuth server', async () => {
			const wrapper = await mountWith([server({
				auth_type: 'oauth2',
				is_enabled: false,
				oauth_status: 'expired',
				oauth_client_type: 'cimd',
			})])

			expect(wrapper.find('.mcp-server__meta span').text())
				.toBe('oauth2 · Disabled · OAuth: expired · client metadata document')
		})
	})

	describe('save', () => {
		async function openEdit(overrides) {
			const wrapper = await mountWith([server(overrides)])
			await button(wrapper, 'Edit').trigger('click')
			return wrapper
		}

		it('sends no OAuth fields for a server without OAuth', async () => {
			updateMcpServer.mockResolvedValue({ data: {} })
			const wrapper = await openEdit()

			await button(wrapper, 'Save').trigger('click')
			await flushPromises()

			expect(updateMcpServer).toHaveBeenCalledWith(3, {
				displayName: 'Tools',
				url: 'https://mcp.example.com/mcp',
				authType: 'none',
				authToken: '',
			})
			expect(wrapper.find('.dialog').exists()).toBe(false)
		})

		it('leaves stored OAuth secrets alone unless they were edited', async () => {
			updateMcpServer.mockResolvedValue({ data: {} })
			const wrapper = await openEdit({
				auth_type: 'oauth2',
				static_client_id: '  client-1  ',
				static_client_secret_masked: '****',
				registration_token_masked: '****',
			})

			await button(wrapper, 'Save').trigger('click')
			await flushPromises()

			const payload = updateMcpServer.mock.calls[0][1]
			expect(payload.staticClientId).toBe('client-1')
			// An empty string would clear the stored value server-side.
			expect(payload).not.toHaveProperty('staticClientSecret')
			expect(payload).not.toHaveProperty('registrationToken')
		})

		it('sends an edited secret, including an emptied one', async () => {
			updateMcpServer.mockResolvedValue({ data: {} })
			const wrapper = await openEdit({ auth_type: 'oauth2', static_client_id: 'client-1' })
			wrapper.vm.form.staticClientSecret = ''
			wrapper.vm.form.staticClientSecretDirty = true
			wrapper.vm.form.registrationToken = 'reg'
			wrapper.vm.form.registrationTokenDirty = true

			await button(wrapper, 'Save').trigger('click')
			await flushPromises()

			const payload = updateMcpServer.mock.calls[0][1]
			expect(payload.staticClientSecret).toBe('')
			expect(payload.registrationToken).toBe('reg')
		})

		it('creates a new server', async () => {
			createMcpServer.mockResolvedValue({ data: {} })
			const wrapper = await mountWith([])
			await button(wrapper, 'Add MCP server').trigger('click')
			wrapper.vm.form.displayName = 'New'
			wrapper.vm.form.url = 'https://new.example.com/mcp'

			await button(wrapper, 'Save').trigger('click')
			await flushPromises()

			expect(createMcpServer).toHaveBeenCalledWith(expect.objectContaining({ displayName: 'New', authType: 'none' }))
			expect(listMcpServers).toHaveBeenCalledTimes(2)
		})

		it('keeps the dialog open and shows the server\'s error', async () => {
			updateMcpServer.mockRejectedValue(Object.assign(new Error('Request failed'), {
				response: { data: { error: 'URL is not allowed' } },
			}))
			const wrapper = await openEdit()

			await button(wrapper, 'Save').trigger('click')
			await flushPromises()

			expect(wrapper.find('.dialog .note').text()).toBe('URL is not allowed')
			expect(button(wrapper, 'Save').exists()).toBe(true)
		})
	})

	describe('test connection', () => {
		it('shows the result and reloads', async () => {
			testMcpServer.mockResolvedValue({ data: { success: false } })
			const wrapper = await mountWith([server()])

			await button(wrapper, 'Test connection').trigger('click')
			await flushPromises()

			const note = wrapper.find('.note')
			expect(note.attributes('data-type')).toBe('error')
			expect(note.text()).toBe('Unreachable')
			expect(listMcpServers).toHaveBeenCalledTimes(2)
		})

		it('shows a request failure', async () => {
			testMcpServer.mockRejectedValue(new Error('Network Error'))
			const wrapper = await mountWith([server()])

			await button(wrapper, 'Test connection').trigger('click')
			await flushPromises()

			expect(wrapper.find('.note').text()).toBe('Network Error')
		})
	})

	it('toggles and deletes a server', async () => {
		updateMcpServer.mockResolvedValue({ data: {} })
		deleteMcpServer.mockResolvedValue({ data: {} })
		const wrapper = await mountWith([server({ is_enabled: true })])

		await button(wrapper, 'Disable').trigger('click')
		await flushPromises()
		await button(wrapper, 'Delete').trigger('click')
		await flushPromises()

		expect(updateMcpServer).toHaveBeenCalledWith(3, { isEnabled: false })
		expect(deleteMcpServer).toHaveBeenCalledWith(3)
	})

	describe('authorize', () => {
		function stubAssign() {
			return vi.spyOn(window.location, 'assign').mockImplementation(() => {})
		}

		it('needs a new server to be saved first', async () => {
			const wrapper = await mountWith([])
			await button(wrapper, 'Add MCP server').trigger('click')
			wrapper.vm.form.authType = 'oauth2'
			await flushPromises()

			expect(button(wrapper, 'Authenticate').element.disabled).toBe(true)
			expect(wrapper.text()).toContain('Save first, then authenticate.')
		})

		it('needs unsaved changes to be saved first', async () => {
			const wrapper = await mountWith([server({ auth_type: 'oauth2' })])
			await button(wrapper, 'Edit').trigger('click')
			expect(button(wrapper, 'Authenticate').element.disabled).toBe(false)

			wrapper.vm.form.url = 'https://other.example.com/mcp'
			await flushPromises()

			expect(button(wrapper, 'Authenticate').element.disabled).toBe(true)
			expect(wrapper.text()).toContain('Save first, then authenticate.')
		})

		it('sends this tab to the authorization server', async () => {
			authorizeMcpServer.mockResolvedValue({ data: { authorize_url: 'https://as.example.com/authorize' } })
			const assign = stubAssign()
			const wrapper = await mountWith([server({ auth_type: 'oauth2' })])
			await button(wrapper, 'Edit').trigger('click')

			await button(wrapper, 'Authenticate').trigger('click')
			await flushPromises()

			expect(authorizeMcpServer).toHaveBeenCalledWith(3)
			expect(assign).toHaveBeenCalledWith('https://as.example.com/authorize')
		})

		it('shows an error the server returns instead of a URL', async () => {
			authorizeMcpServer.mockResolvedValue({ data: { error: 'Discovery failed' } })
			const assign = stubAssign()
			const wrapper = await mountWith([server({ auth_type: 'oauth2' })])
			await button(wrapper, 'Edit').trigger('click')

			await button(wrapper, 'Authenticate').trigger('click')
			await flushPromises()

			expect(wrapper.text()).toContain('Discovery failed')
			expect(assign).not.toHaveBeenCalled()
		})
	})

	it('shows why the sign-in could not start', async () => {
		const error = 'The MCP server publishes itself as https://mcp.example.com/mcp.'
		authorizeMcpServer.mockRejectedValue({ message: 'Request failed', response: { status: 500, data: { error } } })
		const wrapper = await mountWith([server({ auth_type: 'oauth2' })])
		await button(wrapper, 'Edit').trigger('click')

		await button(wrapper, 'Authenticate').trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain(error)
	})

	describe('sign-in result', () => {
		async function returnWith(query) {
			window.history.replaceState(null, '', `/settings/admin/aiquila${query}#mcp`)
			return mountWith([server({ auth_type: 'oauth2', oauth_status: 'authenticated' })])
		}

		it('is shown once, and leaves the rest of the URL alone', async () => {
			const wrapper = await returnWith('?keep=1&mcpOauth=ok')

			expect(wrapper.find('.note[data-type="success"]').text()).toBe('Signed in to the MCP server.')
			expect(window.location.search).toBe('?keep=1')
			expect(window.location.hash).toBe('#mcp')
		})

		it('names the log reference of a failure', async () => {
			const wrapper = await returnWith('?mcpOauth=failed&mcpOauthRef=0a1b2c3d')

			expect(wrapper.find('.note[data-type="error"]').text()).toContain('reference 0a1b2c3d')
			expect(window.location.search).toBe('')
		})

		it('does not show a reference the app did not make', async () => {
			const wrapper = await returnWith('?mcpOauth=failed&mcpOauthRef=call+555-0100')

			expect(wrapper.find('.note[data-type="error"]').text()).toBe('Signing in to the MCP server failed.')
		})

		it('shows nothing without one', async () => {
			const wrapper = await returnWith('')

			expect(wrapper.find('.note').exists()).toBe(false)
		})
	})
})
