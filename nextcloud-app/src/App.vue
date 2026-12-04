<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcContent appName="aiquila">
		<NcAppNavigation>
			<template #list>
				<SectionNav />
				<router-view v-slot="{ Component }" name="sidebar">
					<component
						:is="Component"
						:conversations="conversations"
						:activeConversationId="activeConversationId"
						:projects="projects"
						:activeProjectFilter="activeProjectFilter"
						:activeProjectId="activeProjectIdForEditor"
						@newChat="onNewChat"
						@selectConversation="onSelectConversation"
						@deleteConversation="confirmDeleteConversation"
						@duplicateConversation="onDuplicateConversation"
						@conversationRenamed="onConversationUpdated"
						@updateProjectFilter="activeProjectFilter = $event"
						@newProject="onNewProject"
						@newProjectFromTemplate="templatePickerOpen = true"
						@selectProject="onSelectProject"
						@deleteProject="confirmDeleteProject"
						@duplicateProject="onDuplicateProject"
						@projectRenamed="onProjectRenamed" />
				</router-view>
			</template>
			<template #footer>
				<!--
					Settings live on the personal settings page now, so provider,
					model and defaults are configured in one place instead of
					three. The chat only keeps the per-conversation picker in
					ChatView's header.
				-->
				<NcAppNavigationItem
					:name="t('aiquila', 'Settings')"
					:href="settingsUrl"
					target="_blank">
					<template #icon>
						<CogIcon :size="20" />
					</template>
				</NcAppNavigationItem>
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<div class="app-content-inner">
				<!--
					An admin can block every provider for this user. Say so once,
					up front: without this the app looks fully functional and the
					first message just fails.
				-->
				<NcNoteCard v-if="noProviderMessage" type="warning">
					{{ noProviderMessage }}
				</NcNoteCard>

				<div class="tab-content">
					<router-view v-slot="{ Component }">
						<component
							:is="Component"
							:conversation="activeConversation"
							:project="activeProject"
							:conversations="conversations"
							:projects="projects"
							@newChat="onNewChat"
							@conversationUpdated="onConversationUpdated"
							@messageSent="onMessageSent"
							@projectUpdated="onProjectUpdated"
							@createProject="onNewProject"
							@navigateToChat="onNavigateToChat"
							@newProjectChat="onNewProjectChat" />
					</router-view>
				</div>
			</div>
		</NcAppContent>

		<TemplatePickerDialog
			v-if="templatePickerOpen"
			:busy="creatingFromTemplate"
			@pick="onPickTemplate"
			@close="templatePickerOpen = false" />

		<!-- Delete confirmation (shared for conversations and projects) -->
		<NcDialog
			v-if="deleteConfirm.id !== null"
			:name="deleteConfirm.type === 'project'
				? t('aiquila', 'Delete project')
				: t('aiquila', 'Delete conversation')"
			@closing="onCancelDelete">
			<p v-if="deleteConfirm.type === 'project'">
				{{ t('aiquila', 'Delete this project? Conversations using it will keep their messages but lose the project link.') }}
			</p>
			<p v-else>
				{{ t('aiquila', 'Delete this conversation and all its messages? This cannot be undone.') }}
			</p>
			<template #actions>
				<NcButton variant="secondary" @click="onCancelDelete">
					{{ t('aiquila', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" @click="onConfirmDelete">
					{{ t('aiquila', 'Delete') }}
				</NcButton>
			</template>
		</NcDialog>
	</NcContent>
</template>

<script>
import { loadState } from '@nextcloud/initial-state'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import CogIcon from 'vue-material-design-icons/Cog.vue'
import SectionNav from './components/SectionNav.vue'
import TemplatePickerDialog from './components/TemplatePickerDialog.vue'
import {
	addProjectPath,
	createConversation,
	createProject,
	createProjectFromTemplate,
	deleteConversation,
	deleteProject,
	duplicateConversation,
	getConversation,
	getProject,
	listProjects,
	updateConversation,
} from './api.js'
import logger from './logger.js'

export default {
	name: 'App',
	components: {
		NcContent,
		NcAppNavigation,
		NcAppNavigationItem,
		NcAppContent,
		NcButton,
		NcNoteCard,
		CogIcon,
		NcDialog,
		SectionNav,
		TemplatePickerDialog,
	},

	data() {
		return {
			conversations: loadState('aiquila', 'conversations', []),
			noProviderMessage: loadState('aiquila', 'config', {}).no_provider || '',
			activeConversation: null,
			loading: false,
			projects: [],
			activeProjectFilter: null,
			activeProject: null,
			deleteConfirm: { id: null, type: null },
			templatePickerOpen: false,
			creatingFromTemplate: false,
		}
	},

	computed: {
		/** Personal settings, where provider/model/defaults now live. */
		settingsUrl() {
			return generateUrl('/settings/user/aiquila')
		},

		activeConversationId() {
			const id = this.$route.params.conversationId
			return id ? Number(id) : null
		},

		activeProjectIdForEditor() {
			const id = this.$route.params.projectId
			return id ? Number(id) : null
		},
	},

	watch: {
		activeConversationId: {
			immediate: true,
			async handler(id) {
				if (!id) {
					this.activeConversation = null
					return
				}
				this.loading = true
				try {
					const { data } = await getConversation(id)
					this.activeConversation = data
				} catch (err) {
					logger.error('Failed to load conversation', { error: err })
					this.activeConversation = null
				} finally {
					this.loading = false
				}
			},
		},

		activeProjectIdForEditor: {
			immediate: true,
			async handler(id) {
				if (!id) {
					this.activeProject = null
					return
				}
				try {
					const { data } = await getProject(id)
					this.activeProject = data
				} catch (err) {
					logger.error('Failed to load project', { error: err })
					this.activeProject = null
				}
			},
		},
	},

	async mounted() {
		await this.loadProjects()
	},

	methods: {
		t,

		// ── Projects ──────────────────────────────────────────

		async loadProjects() {
			try {
				const { data } = await listProjects()
				this.projects = data
			} catch (err) {
				logger.error('Failed to load projects', { error: err })
			}
		},

		onSelectProject(id) {
			if (this.activeProjectIdForEditor === id) {
				return
			}
			this.$router.push({ name: 'projects', params: { projectId: String(id) } })
		},

		async onNewProject() {
			try {
				const { data } = await createProject({
					title: t('aiquila', 'New project'),
					description: '',
					systemPrompt: '',
				})
				this.projects.unshift(data)
				this.$router.push({ name: 'projects', params: { projectId: String(data.id) } })
			} catch (err) {
				logger.error('Failed to create project', { error: err })
			}
		},

		async onPickTemplate(template) {
			this.creatingFromTemplate = true
			try {
				const { data } = await createProjectFromTemplate(template.id)
				this.projects.unshift(data)
				this.templatePickerOpen = false
				this.$router.push({ name: 'projects', params: { projectId: String(data.id) } })
			} catch (err) {
				logger.error('Failed to create project from template', { error: err })
			} finally {
				this.creatingFromTemplate = false
			}
		},

		async onDuplicateProject(id) {
			const original = this.projects.find((p) => p.id === id)
			if (!original) {
				return
			}
			try {
				// A personal copy, so a member can keep a team project that is
				// deleted with its team. Paths are copied too.
				const { data } = await createProject({
					title: original.title + ' (copy)',
					description: original.description || '',
					systemPrompt: original.systemPrompt || '',
				})
				const paths = []
				for (const p of original.paths || []) {
					const { data: path } = await addProjectPath(data.id, p.path, p.pathType)
					paths.push(path)
				}
				data.paths = paths
				this.projects.unshift(data)
				this.$router.push({ name: 'projects', params: { projectId: String(data.id) } })
			} catch (err) {
				logger.error('Failed to duplicate project', { error: err })
			}
		},

		onProjectRenamed(updatedProject) {
			this.updateProjectInList(updatedProject)
		},

		onProjectUpdated(updatedProject) {
			this.updateProjectInList(updatedProject)
			if (this.activeProject && this.activeProject.id === updatedProject.id) {
				this.activeProject = { ...this.activeProject, ...updatedProject }
			}
		},

		updateProjectInList(project) {
			const idx = this.projects.findIndex((p) => p.id === project.id)
			if (idx !== -1) {
				this.projects.splice(idx, 1, { ...this.projects[idx], ...project })
			}
		},

		confirmDeleteProject(id) {
			this.deleteConfirm = { id, type: 'project' }
		},

		async onDeleteProject(id) {
			try {
				await deleteProject(id)
				this.projects = this.projects.filter((p) => p.id !== id)
				if (this.activeProjectIdForEditor === id) {
					this.$router.push({ name: 'projects' })
				}
			} catch (err) {
				logger.error('Failed to delete project', { error: err })
			}
		},

		// ── Cross-tab navigation ──────────────────────────────

		onNavigateToChat(conversationId) {
			this.$router.push({ name: 'chat', params: { conversationId: String(conversationId) } })
		},

		async onNewProjectChat(projectId) {
			try {
				const { data: newConv } = await createConversation()
				const { data: updated } = await updateConversation(newConv.id, { projectId })
				const merged = { ...newConv, ...updated }
				this.conversations.unshift(merged)
				this.$router.push({ name: 'chat', params: { conversationId: String(merged.id) } })
			} catch (err) {
				logger.error('Failed to create project chat', { error: err })
			}
		},

		// ── Conversations ─────────────────────────────────────

		async onNewChat() {
			try {
				const { data } = await createConversation()
				this.conversations.unshift(data)
				this.$router.push({ name: 'chat', params: { conversationId: String(data.id) } })
			} catch (err) {
				logger.error('Failed to create conversation', { error: err })
			}
		},

		onSelectConversation(id) {
			if (this.activeConversationId === id) {
				return
			}
			this.$router.push({ name: 'chat', params: { conversationId: String(id) } })
		},

		confirmDeleteConversation(id) {
			this.deleteConfirm = { id, type: 'conversation' }
		},

		async onDeleteConversation(id) {
			try {
				await deleteConversation(id)
				this.conversations = this.conversations.filter((c) => c.id !== id)
				if (this.activeConversationId === id) {
					this.$router.push({ name: 'chat' })
				}
			} catch (err) {
				logger.error('Failed to delete conversation', { error: err })
			}
		},

		async onDuplicateConversation(id) {
			try {
				const { data } = await duplicateConversation(id)
				this.conversations.unshift(data)
				this.$router.push({ name: 'chat', params: { conversationId: String(data.id) } })
			} catch (err) {
				logger.error('Duplicate failed', { error: err })
			}
		},

		onConversationUpdated(updatedConv) {
			const idx = this.conversations.findIndex((c) => c.id === updatedConv.id)
			if (idx !== -1) {
				this.conversations.splice(idx, 1, {
					...this.conversations[idx],
					...updatedConv,
				})
			}
			if (this.activeConversation && this.activeConversation.id === updatedConv.id) {
				Object.assign(this.activeConversation, updatedConv)
			}
		},

		onMessageSent({ userMessage, assistantMessage, conversation }) {
			if (this.activeConversation) {
				this.activeConversation.messages.push(userMessage)
				this.activeConversation.messages.push(assistantMessage)
			}
			this.onConversationUpdated(conversation)
		},

		// ── Delete confirmation ───────────────────────────────

		onCancelDelete() {
			this.deleteConfirm = { id: null, type: null }
		},

		onConfirmDelete() {
			const { id, type } = this.deleteConfirm
			if (!id) {
				return
			}
			this.deleteConfirm = { id: null, type: null }
			if (type === 'project') {
				this.onDeleteProject(id)
			} else {
				this.onDeleteConversation(id)
			}
		},
	},
}
</script>

<style scoped>
.app-content-inner {
	display: flex;
	flex-direction: column;
	height: 100%;
}

.tab-content {
	flex: 1;
	min-height: 0;
	overflow: auto;
}
</style>
