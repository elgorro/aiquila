<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="mcp-servers">
		<NcNoteCard v-if="signIn" :type="signIn.type">
			{{ signIn.message }}
		</NcNoteCard>

		<NcEmptyContent
			v-if="!loading && servers.length === 0"
			:name="t('aiquila', 'No MCP servers configured')"
			:description="t('aiquila', 'Add an MCP server to give the model tools that reach beyond this Nextcloud instance.')" />

		<div v-for="server in servers" :key="server.id" class="mcp-server">
			<div class="mcp-server__head">
				<strong>{{ server.display_name }}</strong>
				<span class="mcp-server__status" :class="`mcp-server__status--${server.last_status || 'unknown'}`">
					{{ statusLabel(server.last_status) }}
				</span>
			</div>

			<div class="mcp-server__meta">
				<code>{{ server.url }}</code>
				<span>{{ metaLine(server) }}</span>
			</div>

			<NcNoteCard v-if="server.last_error" type="error">
				{{ server.last_error }}
			</NcNoteCard>
			<NcNoteCard v-if="results[server.id]" :type="results[server.id].type">
				{{ results[server.id].message }}
			</NcNoteCard>

			<div class="mcp-server__actions">
				<NcButton variant="secondary" :disabled="testing === server.id" @click="test(server)">
					{{ testing === server.id ? t('aiquila', 'Testing…') : t('aiquila', 'Test connection') }}
				</NcButton>
				<NcButton variant="tertiary" @click="edit(server)">
					{{ t('aiquila', 'Edit') }}
				</NcButton>
				<NcButton variant="tertiary" @click="toggle(server)">
					{{ server.is_enabled ? t('aiquila', 'Disable') : t('aiquila', 'Enable') }}
				</NcButton>
				<NcButton variant="tertiary" @click="remove(server)">
					{{ t('aiquila', 'Delete') }}
				</NcButton>
			</div>
		</div>

		<NcButton variant="primary" @click="add">
			{{ t('aiquila', 'Add MCP server') }}
		</NcButton>

		<NcDialog
			v-if="form"
			:name="form.id ? t('aiquila', 'Edit MCP server') : t('aiquila', 'Add MCP server')"
			:open="true"
			size="normal"
			@update:open="form = null">
			<div class="mcp-form">
				<NcTextField
					v-model="form.displayName"
					:label="t('aiquila', 'Display name')"
					placeholder="My MCP Server" />

				<NcTextField
					v-model="form.url"
					:label="t('aiquila', 'Server URL')"
					placeholder="http://localhost:3339/mcp" />

				<div>
					<label class="mcp-form__label" for="mcp-auth-type">{{ t('aiquila', 'Authentication') }}</label>
					<NcSelect
						v-model="form.authType"
						inputId="mcp-auth-type"
						:options="authTypes"
						:reduce="o => o.id"
						label="label"
						:clearable="false" />
				</div>

				<NcPasswordField
					v-if="form.authType === 'bearer'"
					v-model="form.authToken"
					:label="t('aiquila', 'Bearer token')" />

				<div v-if="form.authType === 'oauth2'" class="mcp-form">
					<div>
						<NcTextField
							v-model="form.staticClientId"
							:label="t('aiquila', 'Client ID (optional)')" />
						<p class="mcp-form__hint">
							{{ t('aiquila', 'For an authorization server without automatic registration: register an OAuth client there with the redirect URI below, then enter its client ID. Leave empty to register automatically.') }}
						</p>
						<p class="mcp-form__hint">
							{{ t('aiquila', 'Redirect URI:') }} <code>{{ redirectUri }}</code>
						</p>
					</div>
					<div v-if="form.staticClientId">
						<NcPasswordField
							v-model="form.staticClientSecret"
							:label="t('aiquila', 'Client secret (optional)')"
							@input="form.staticClientSecretDirty = true" />
						<p class="mcp-form__hint">
							{{ form.hasStaticClientSecret
								? t('aiquila', 'A client secret is stored. Leave empty to keep it, or type a new one to replace it.')
								: t('aiquila', 'Only for a confidential client. Leave empty for a public client.') }}
						</p>
					</div>
					<div v-else>
						<NcPasswordField
							v-model="form.registrationToken"
							:label="t('aiquila', 'Registration token (optional)')"
							@input="form.registrationTokenDirty = true" />
						<p class="mcp-form__hint">
							{{ form.hasRegistrationToken
								? t('aiquila', 'A registration token is stored. Leave empty to keep it, or type a new one to replace it.')
								: t('aiquila', 'Only needed if the MCP server gates dynamic client registration (MCP_REGISTRATION_TOKEN). Leave empty for open registration.') }}
						</p>
					</div>
					<NcButton variant="secondary" :disabled="unsaved || authorizing" @click="authorize">
						{{ t('aiquila', 'Authenticate') }}
					</NcButton>
					<p v-if="unsaved" class="mcp-form__hint">
						{{ t('aiquila', 'Save first, then authenticate. Signing in leaves this page.') }}
					</p>
					<p v-if="oauthStatus" class="mcp-form__hint">
						{{ oauthStatus }}
					</p>
				</div>

				<NcNoteCard v-if="formError" type="error">
					{{ formError }}
				</NcNoteCard>
			</div>

			<template #actions>
				<NcButton variant="tertiary" @click="form = null">
					{{ t('aiquila', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="saving" @click="save">
					{{ saving ? t('aiquila', 'Saving…') : t('aiquila', 'Save') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import {
	authorizeMcpServer,
	createMcpServer,
	deleteMcpServer,
	listMcpServers,
	testMcpServer,
	updateMcpServer,
} from '../../settings-api.js'

export default {
	name: 'McpServerList',
	components: {
		NcButton,
		NcDialog,
		NcEmptyContent,
		NcNoteCard,
		NcPasswordField,
		NcSelect,
		NcTextField,
	},

	data() {
		return {
			servers: [],
			loading: true,
			saving: false,
			testing: null,
			form: null,
			savedForm: '',
			authorizing: false,
			signIn: null,
			formError: '',
			oauthStatus: '',
			results: {},
		}
	},

	computed: {
		// Signing in uses the stored server and leaves the page, so anything
		// typed but not saved would be ignored and lost.
		unsaved() {
			return !this.form.id || JSON.stringify(this.form) !== this.savedForm
		},

		authTypes() {
			return [
				{ id: 'none', label: t('aiquila', 'None') },
				{ id: 'bearer', label: t('aiquila', 'Bearer token') },
				{ id: 'oauth2', label: t('aiquila', 'OAuth 2.0') },
			]
		},

		// The fixed callback a pre-registered client redirects to. Known before
		// the server is saved, so the admin can register the client first.
		redirectUri() {
			return window.location.origin + generateUrl('/apps/aiquila/api/admin/mcp-servers/oauth/callback')
		},
	},

	mounted() {
		this.showSignInResult()
		this.load()
	},

	methods: {
		t,

		/**
		 * The OAuth callback returns here with the result in the query. It is
		 * shown once: a reload or a bookmark must not repeat it. Anyone can
		 * craft such a link, so only a well-formed reference is displayed.
		 */
		showSignInResult() {
			const url = new URL(window.location.href)
			const result = url.searchParams.get('mcpOauth')
			if (result === null) {
				return
			}
			const ref = url.searchParams.get('mcpOauthRef') ?? ''
			url.searchParams.delete('mcpOauth')
			url.searchParams.delete('mcpOauthRef')
			window.history.replaceState(window.history.state, '', url)
			if (result === 'ok') {
				this.signIn = { type: 'success', message: t('aiquila', 'Signed in to the MCP server.') }
			} else if (result === 'failed') {
				this.signIn = {
					type: 'error',
					message: /^[0-9a-f]{8}$/.test(ref)
						? t('aiquila', 'Signing in to the MCP server failed. The Nextcloud log has the details under reference {ref}.', { ref })
						: t('aiquila', 'Signing in to the MCP server failed.'),
				}
			}
		},

		async load() {
			this.loading = true
			try {
				const { data } = await listMcpServers()
				this.servers = Array.isArray(data) ? data : (data.servers || [])
			} finally {
				this.loading = false
			}
		},

		statusLabel(status) {
			return {
				ok: t('aiquila', 'OK'),
				degraded: t('aiquila', 'Limited'),
				auth_required: t('aiquila', 'Sign-in required'),
				not_running: t('aiquila', 'Not running'),
				unreachable: t('aiquila', 'Unreachable'),
			}[status] || t('aiquila', 'Not checked yet')
		},

		metaLine(server) {
			const parts = [
				server.auth_type,
				server.is_enabled ? t('aiquila', 'Enabled') : t('aiquila', 'Disabled'),
			]
			if (server.tool_count !== null && server.tool_count !== undefined) {
				parts.push(t('aiquila', '{count} tools', { count: server.tool_count }))
			}
			if (server.auth_type === 'oauth2' && server.oauth_status) {
				parts.push(this.oauthLabel(server.oauth_status))
			}
			if (server.oauth_client_type) {
				parts.push(this.clientTypeLabel(server.oauth_client_type))
			}
			return parts.join(' · ')
		},

		clientTypeLabel(type) {
			return {
				static: t('aiquila', 'pre-registered client'),
				cimd: t('aiquila', 'client metadata document'),
				dcr: t('aiquila', 'registered automatically'),
			}[type] || type
		},

		oauthLabel(status) {
			if (status === 'authenticated') {
				return t('aiquila', 'OAuth: OK')
			}
			return status === 'expired'
				? t('aiquila', 'OAuth: expired')
				: t('aiquila', 'OAuth: not authenticated')
		},

		add() {
			this.form = {
				id: null,
				displayName: '',
				url: '',
				authType: 'none',
				authToken: '',
				registrationToken: '',
				registrationTokenDirty: false,
				hasRegistrationToken: false,
				staticClientId: '',
				staticClientSecret: '',
				staticClientSecretDirty: false,
				hasStaticClientSecret: false,
			}
			this.formError = ''
			this.oauthStatus = ''
		},

		edit(server) {
			this.form = {
				id: server.id,
				displayName: server.display_name,
				url: server.url,
				authType: server.auth_type,
				authToken: '',
				registrationToken: '',
				registrationTokenDirty: false,
				hasRegistrationToken: !!server.registration_token_masked,
				staticClientId: server.static_client_id || '',
				staticClientSecret: '',
				staticClientSecretDirty: false,
				hasStaticClientSecret: !!server.static_client_secret_masked,
			}
			this.savedForm = JSON.stringify(this.form)
			this.formError = ''
			this.oauthStatus = server.auth_type === 'oauth2' && server.oauth_status
				? this.oauthLabel(server.oauth_status)
				: ''
		},

		async save() {
			this.saving = true
			this.formError = ''
			const payload = {
				displayName: this.form.displayName,
				url: this.form.url,
				authType: this.form.authType,
				authToken: this.form.authToken,
			}
			// Only submit the registration token when it was actually edited —
			// the API reads a submitted empty string as "clear the stored one".
			if (this.form.authType === 'oauth2' && this.form.registrationTokenDirty) {
				payload.registrationToken = this.form.registrationToken
			}
			if (this.form.authType === 'oauth2') {
				// An empty string clears a stored client, like the registration token.
				payload.staticClientId = this.form.staticClientId.trim()
				if (this.form.staticClientSecretDirty) {
					payload.staticClientSecret = this.form.staticClientSecret
				}
			}
			try {
				if (this.form.id) {
					await updateMcpServer(this.form.id, payload)
				} else {
					await createMcpServer(payload)
				}
				this.form = null
				await this.load()
			} catch (err) {
				this.formError = err.response?.data?.error || err.message
			} finally {
				this.saving = false
			}
		},

		async test(server) {
			this.testing = server.id
			try {
				const { data } = await testMcpServer(server.id)
				this.results = {
					...this.results,
					[server.id]: {
						type: data.success ? 'success' : 'error',
						message: data.message || (data.success ? t('aiquila', 'Reachable') : t('aiquila', 'Unreachable')),
					},
				}
				await this.load()
			} catch (err) {
				this.results = {
					...this.results,
					[server.id]: { type: 'error', message: err.response?.data?.error || err.message },
				}
			} finally {
				this.testing = null
			}
		},

		async toggle(server) {
			await updateMcpServer(server.id, { isEnabled: !server.is_enabled })
			await this.load()
		},

		async remove(server) {
			await deleteMcpServer(server.id)
			await this.load()
		},

		async authorize() {
			this.authorizing = true
			this.oauthStatus = t('aiquila', 'Starting OAuth flow…')
			try {
				const { data } = await authorizeMcpServer(this.form.id)
				if (data.error) {
					this.oauthStatus = data.error
					return
				}
				// The same tab, not a popup: the callback returns to this page.
				window.location.assign(data.authorize_url)
			} catch (err) {
				this.oauthStatus = err.response?.data?.error || err.message
			} finally {
				this.authorizing = false
			}
		},
	},
}
</script>

<style scoped>
.mcp-server {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	padding: 12px 16px;
	margin-bottom: 12px;
}

.mcp-server__head {
	display: flex;
	align-items: baseline;
	justify-content: space-between;
	gap: 8px;
}

.mcp-server__status--ok {
	color: var(--color-success);
}

.mcp-server__status--degraded,
.mcp-server__status--auth_required {
	color: var(--color-warning-text);
}

.mcp-server__status--not_running,
.mcp-server__status--unreachable {
	color: var(--color-error);
}

.mcp-server__status--unknown {
	color: var(--color-text-maxcontrast);
}

.mcp-server__meta {
	display: flex;
	flex-wrap: wrap;
	gap: 12px;
	margin: 4px 0 8px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.mcp-server__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.mcp-form {
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding: 8px 0;
}

.mcp-form__label {
	display: block;
	margin-bottom: 4px;
	font-weight: 600;
}

.mcp-form__hint {
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}
</style>
