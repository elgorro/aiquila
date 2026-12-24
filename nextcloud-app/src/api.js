// SPDX-License-Identifier: AGPL-3.0-or-later

import { getRequestToken } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import logger from './logger.js'

const base = '/apps/aiquila'

function url(path) {
	return generateUrl(base + path)
}

export function listConversations() {
	return axios.get(url('/api/conversations'))
}

export function createConversation() {
	return axios.post(url('/api/conversations'))
}

export function getConversation(id) {
	return axios.get(url(`/api/conversations/${id}`))
}

export function updateConversation(id, data) {
	return axios.put(url(`/api/conversations/${id}`), data)
}

/**
 * Effective thinking and effort for the next message in a conversation, after
 * every default and model rule is applied.
 *
 * @param {number} id conversation id
 */
export function getConversationThinking(id) {
	return axios.get(url(`/api/conversations/${id}/thinking`))
}

/**
 * Token usage, timings and estimated cost of one conversation (`/stats`).
 *
 * @param {number} id conversation id
 */
export function getConversationStats(id) {
	return axios.get(url(`/api/conversations/${id}/stats`))
}

/**
 * Pin a provider and/or model on a conversation.
 *
 * An empty `provider` unpins it, so the conversation follows the user's
 * personal default again.
 *
 * @param {number} id - conversation id
 * @param {{provider?: string, model?: string}} data - what to pin
 */
export function setConversationModel(id, data) {
	return axios.put(url(`/api/conversations/${id}/model`), data)
}

export function deleteConversation(id) {
	return axios.delete(url(`/api/conversations/${id}`))
}

export function sendMessage(conversationId, prompt, files = []) {
	return axios.post(url(`/api/conversations/${conversationId}/messages`), {
		prompt,
		files,
	})
}

/**
 * Streaming variant of sendMessage. POSTs to the SSE endpoint and invokes
 * onEvent for each parsed event ({ type, ...payload }). Returns a promise
 * that resolves when the stream completes (after the `persisted` event).
 *
 * Caller is responsible for state — typical pattern:
 *   - on `user_message`: replace optimistic user msg with persisted one
 *   - on `text_delta`: append to a draft assistant bubble
 *   - on `tool_use` / `tool_result`: render an inline tool indicator
 *   - on `done`: capture usage / citations
 *   - on `persisted`: replace draft bubble with the persisted message
 *   - on `error`: surface to user; persisted will still arrive
 */
export async function sendMessageStream(conversationId, prompt, files = [], onEvent) {
	const res = await fetch(url(`/api/conversations/${conversationId}/messages/stream`), {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
			Accept: 'text/event-stream',
			requesttoken: getRequestToken(),
		},
		credentials: 'include',
		body: JSON.stringify({ prompt, files }),
	})

	if (!res.ok || !res.body) {
		throw new Error(`stream failed: HTTP ${res.status}`)
	}

	const reader = res.body.getReader()
	const decoder = new TextDecoder('utf-8')
	let buffer = ''

	while (true) {
		const { done, value } = await reader.read()
		if (done) {
			break
		}
		buffer += decoder.decode(value, { stream: true })

		let blockEnd
		while ((blockEnd = buffer.indexOf('\n\n')) !== -1) {
			const block = buffer.slice(0, blockEnd)
			buffer = buffer.slice(blockEnd + 2)
			let data = ''
			for (const line of block.split('\n')) {
				if (line.startsWith('data: ')) {
					data += line.slice(6)
				}
			}
			if (data === '') {
				continue
			}
			let event
			try {
				event = JSON.parse(data)
			} catch (e) {
				// malformed event — log and continue
				logger.warn('malformed SSE event', { error: e, data })
				continue
			}
			try {
				onEvent(event)
			} catch (e) {
				// A bug in the caller, not in the stream: the rest of the reply still counts.
				logger.error('SSE event handler failed', { error: e, type: event?.type })
			}
		}
	}
}

export function getSettings() {
	return axios.get(url('/api/settings'))
}

export function saveSettings(data) {
	return axios.post(url('/api/settings'), data)
}

export function getFileInfo(path) {
	return axios.get(url('/api/files/info'), { params: { path } })
}

export const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp']

export function isImageMime(mime) {
	return IMAGE_MIMES.some((m) => mime?.startsWith(m))
}

export function getFilePreview(path, width = 256, height = 256) {
	return axios.get(url('/api/files/preview'), { params: { path, width, height } })
}

export function analyzeFile(filePath, prompt) {
	return axios.post(url('/api/analyze-file'), { filePath, prompt })
}

// Conversation extras
export function duplicateConversation(id) {
	return axios.post(url(`/api/conversations/${id}/duplicate`))
}

export function searchConversations(query, limit = 20, cursor = 0) {
	return axios.get(url('/api/conversations/search'), { params: { query, limit, cursor } })
}

// Project API
export function listProjects() {
	return axios.get(url('/api/projects'))
}

export function createProject(data) {
	return axios.post(url('/api/projects'), data)
}

export function getProject(id) {
	return axios.get(url(`/api/projects/${id}`))
}

export function updateProject(id, data) {
	return axios.put(url(`/api/projects/${id}`), data)
}

export function deleteProject(id) {
	return axios.delete(url(`/api/projects/${id}`))
}

export function addProjectPath(id, path, pathType) {
	return axios.post(url(`/api/projects/${id}/paths`), { path, pathType })
}

export function removeProjectPath(id, pathId) {
	return axios.delete(url(`/api/projects/${id}/paths/${pathId}`))
}

// Prompt library: the user's own prompts plus read-only instance prompts.
export function listPrompts() {
	return axios.get(url('/api/prompts'))
}

export function createPrompt(data) {
	return axios.post(url('/api/prompts'), data)
}

export function updatePrompt(id, data) {
	return axios.put(url(`/api/prompts/${id}`), data)
}

export function deletePrompt(id) {
	return axios.delete(url(`/api/prompts/${id}`))
}

// Project templates. A project made from one is a copy, not a link.
export function listProjectTemplates() {
	return axios.get(url('/api/project-templates'))
}

/**
 * @param {{title?: string, description?: string, systemPrompt?: string, paths?: Array, projectId?: number}} data
 *   with `projectId`, the template starts as a copy of that project
 */
export function createProjectTemplate(data) {
	return axios.post(url('/api/project-templates'), data)
}

export function updateProjectTemplate(id, data) {
	return axios.put(url(`/api/project-templates/${id}`), data)
}

export function deleteProjectTemplate(id) {
	return axios.delete(url(`/api/project-templates/${id}`))
}

export function createProjectFromTemplate(id, title = null) {
	return axios.post(url(`/api/project-templates/${id}/project`), title ? { title } : {})
}

// File listing
export function listDirectory(path) {
	return axios.get(url('/api/files/list'), { params: { path } })
}

// Manual batch runs: one operation over files and folders picked in Files.
export function getBatchRunOperations() {
	return axios.get(url('/api/batch-runs/operations'))
}

export function startBatchRun({ operation, options = {}, mode = null, fileIds = [], folderIds = [] }) {
	return axios.post(url('/api/batch-runs'), { operation, options, mode, fileIds, folderIds })
}

export function listBatchRuns(limit = 20) {
	return axios.get(url('/api/batch-runs'), { params: { limit } })
}

// One run with its log, outputs and pollIntervalSeconds.
export function getBatchRun(id) {
	return axios.get(url(`/api/batch-runs/${id}`))
}

export function cancelBatchRun(id) {
	return axios.post(url(`/api/batch-runs/${id}/cancel`))
}

// Where the AIquila app shows a manual run.
export function batchRunUrl(id) {
	return generateUrl('/apps/aiquila/') + '#/cowork?run=' + id
}

// Cowork API (persistent scheduled AI tasks)
export function listCoworkers() {
	return axios.get(url('/api/coworkers'))
}

export function getCoworker(id) {
	return axios.get(url(`/api/coworkers/${id}`))
}

export function createCoworker(data) {
	return axios.post(url('/api/coworkers'), data)
}

export function updateCoworker(id, data) {
	return axios.put(url(`/api/coworkers/${id}`), data)
}

export function deleteCoworker(id) {
	return axios.delete(url(`/api/coworkers/${id}`))
}

export function pauseCoworker(id) {
	return axios.post(url(`/api/coworkers/${id}/pause`))
}

export function resumeCoworker(id) {
	return axios.post(url(`/api/coworkers/${id}/resume`))
}

export function enableCoworker(id) {
	return axios.post(url(`/api/coworkers/${id}/enable`))
}

export function disableCoworker(id) {
	return axios.post(url(`/api/coworkers/${id}/disable`))
}

export function runCoworker(id) {
	return axios.post(url(`/api/coworkers/${id}/run`))
}

export function listCoworkerTools() {
	return axios.get(url('/api/coworkers/tools'))
}

export function stopCoworker(id) {
	return axios.post(url(`/api/coworkers/${id}/stop`))
}

export function getCoworkerTriggerPolicy() {
	return axios.get(url('/api/coworkers/trigger-policy'))
}

export function createCoworkerTriggerUrl(id) {
	return axios.post(url(`/api/coworkers/${id}/trigger-url`))
}

export function deleteCoworkerTriggerUrl(id) {
	return axios.delete(url(`/api/coworkers/${id}/trigger-url`))
}

export function getCoworkerRuns(id, limit = 20) {
	return axios.get(url(`/api/coworkers/${id}/runs`), { params: { limit } })
}

// One run with its per-item log (newest 500 entries, oldest first).
export function getCoworkerRun(id, runId) {
	return axios.get(url(`/api/coworkers/${id}/runs/${runId}`))
}

export function getDashboardCoworker() {
	return axios.get(url('/api/dashboard/coworker-output'))
}

export function setDashboardCoworker(coworkerId) {
	return axios.put(url('/api/dashboard/coworker-output'), { coworkerId })
}

export function listCoworkerTemplates() {
	return axios.get(url('/api/coworkers/templates'))
}

export function createCoworkerFromTemplate(templateId, overrides = {}) {
	return axios.post(url('/api/coworkers/templates'), { templateId, ...overrides })
}

/** Admin only: publish one of your coworkers as an organization template. */
export function publishCoworkerTemplate(coworkerId) {
	return axios.post(url('/api/admin/coworker-templates'), { coworkerId })
}

/** Nextcloud TaskProcessing task types the current user can run. */
export function listTaskTypes() {
	return axios.get(generateOcsUrl('taskprocessing/tasktypes'))
}

/**
 * Schedule a TaskProcessing task. `appId` and `customId` are the caller's, so
 * the task shows up in that app's own task list.
 *
 * @param {{type: string, input: object, appId: string, customId?: string}} task
 */
export function scheduleTask(task) {
	return axios.post(generateOcsUrl('taskprocessing/schedule'), task)
}

/** @param {number} id TaskProcessing task id */
export function getTask(id) {
	return axios.get(generateOcsUrl('taskprocessing/task/{id}', { id }))
}

// Where a team's workspace appears in its members' files, or null without one.
export async function getTeamWorkspace(teamId) {
	try {
		const { data } = await axios.get(generateOcsUrl('apps/circles/teams/{teamId}/folder', { teamId }), {
			headers: { 'OCS-APIRequest': 'true' },
		})
		return '/' + data.ocs.data.mountPoint.replace(/^\/+|\/+$/g, '')
	} catch (e) {
		if (e?.response?.status === 404) {
			return null
		}
		throw e
	}
}

// Teams the user belongs to, which can own coworkers and projects.
export async function getTeams() {
	const { data } = await axios.get(generateOcsUrl('apps/circles/circles'), {
		params: { limit: 200 },
		headers: { 'OCS-APIRequest': 'true' },
	})
	return (data.ocs.data ?? [])
		.filter((circle) => circle.initiator)
		.map((circle) => ({ id: circle.id, name: circle.displayName || circle.name }))
}
