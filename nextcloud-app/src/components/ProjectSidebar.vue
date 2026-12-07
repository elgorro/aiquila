<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div style="display: contents">
		<NcAppNavigationNew
			:text="t('aiquila', 'New project')"
			@click="$emit('newProject')" />
		<NcAppNavigationItem
			:name="t('aiquila', 'New from template…')"
			@click="$emit('newProjectFromTemplate')">
			<template #icon>
				<ShapeOutlineIcon :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem
			v-for="project in projects"
			:key="project.id"
			:name="project.title"
			:to="{ name: 'projects', params: { projectId: String(project.id) } }"
			:class="{ active: project.id === activeProjectId }"
			:editable="true"
			:editLabel="t('aiquila', 'Rename')"
			:editPlaceholder="t('aiquila', 'Project name')"
			@update:name="newName => onSaveRename(project.id, newName)">
			<template #actions>
				<NcActionButton @click.stop="$emit('duplicateProject', project.id)">
					{{ t('aiquila', 'Duplicate') }}
				</NcActionButton>
				<NcActionButton @click.stop="onSaveAsTemplate(project.id)">
					{{ t('aiquila', 'Save as template') }}
				</NcActionButton>
				<NcActionButton @click.stop="$emit('deleteProject', project.id)">
					{{ t('aiquila', 'Delete') }}
				</NcActionButton>
			</template>
		</NcAppNavigationItem>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import ShapeOutlineIcon from 'vue-material-design-icons/ShapeOutline.vue'
import { createProjectTemplate, updateProject } from '../api.js'
import logger from '../logger.js'

export default {
	name: 'ProjectSidebar',
	components: {
		NcAppNavigationNew,
		NcAppNavigationItem,
		NcActionButton,
		ShapeOutlineIcon,
	},

	props: {
		projects: {
			type: Array,
			default: () => [],
		},

		activeProjectId: {
			type: Number,
			default: null,
		},
	},

	emits: [
		'newProject',
		'newProjectFromTemplate',
		'deleteProject',
		'duplicateProject',
		'projectRenamed',
	],

	methods: {
		t,
		async onSaveAsTemplate(id) {
			try {
				await createProjectTemplate({ projectId: id })
				showSuccess(t('aiquila', 'Saved as a personal template'))
			} catch (err) {
				logger.error('Save as template failed', { error: err })
				showError(t('aiquila', 'Could not save the template'))
			}
		},

		async onSaveRename(id, newName) {
			const title = newName.trim()
			if (!title) {
				return
			}
			try {
				const { data } = await updateProject(id, { title })
				this.$emit('projectRenamed', data)
			} catch (err) {
				logger.error('Rename failed', { error: err })
			}
		},
	},
}
</script>

<style scoped>
:deep(.app-navigation-entry.active) {
	background-color: var(--color-primary-element-light) !important;
}

</style>
