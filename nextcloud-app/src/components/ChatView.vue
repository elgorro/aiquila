<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcEmptyContent v-if="!conversation" :name="t('aiquila', 'Ask Claude')">
		<template #icon>
			<ChatIcon :size="64" />
		</template>
		<template #action>
			<NcButton variant="primary" @click="$emit('newChat')">
				{{ t('aiquila', 'New chat') }}
			</NcButton>
		</template>
		{{ t('aiquila', 'Select a conversation or start a new chat') }}
	</NcEmptyContent>
	<div v-else class="chat-view">
		<div class="chat-header">
			<!--
				What the next message will actually do. The same setting means
				different things per model (some always think, Opus 5 caps effort
				with thinking off), so the resolved state is shown, not the input.
			-->
			<span
				v-if="thinkingBadge"
				class="thinking-badge"
				:class="{ 'thinking-badge--adjusted': thinkingAdjusted }"
				:title="thinkingBadgeTitle">
				{{ thinkingBadge }}
			</span>
			<ConversationModelPicker
				:conversation="conversation"
				@conversationUpdated="$emit('conversationUpdated', $event)" />
		</div>
		<div v-if="conversation.projectId && projectName" class="project-badge">
			<span class="badge-icon">📦</span>
			<span class="badge-label">{{ projectName }}</span>
			<button class="badge-remove" :title="t('aiquila', 'Detach project')" @click="detachProject">
				✕
			</button>
		</div>
		<div ref="messagesContainer" class="chat-messages" @scroll.passive="onMessagesScroll">
			<div v-if="conversation.messages.length === 0" class="empty-state">
				<pre class="ascii-art">    ╭─────────╮
    │  ☁  ☁  │
    │ AIquila │
    │  {{ dotPattern }}  │
    ╰─────────╯</pre>
				<p class="empty-hint">
					{{ t('aiquila', 'Send a message to start the conversation') }}
				</p>
			</div>
			<!-- Observed for size changes, so the list follows the reply as it
				streams in, a thinking block opens or an image finishes loading. -->
			<div ref="messagesContent">
				<MessageBubble
					v-for="msg in conversation.messages"
					:key="msg.id"
					:message="msg"
					:verbose="verbose"
					:model="conversation.model" />
				<MessageBubble
					v-if="showDraftUserMessage"
					key="draft-user"
					:message="draft.userMessage"
					:verbose="verbose"
					:model="conversation.model" />
				<div v-if="showDraft" class="message-bubble message-assistant draft-assistant">
					<div class="message-header">
						<strong>{{ t('aiquila', 'Claude') }}</strong>
					</div>
					<div v-if="draft.toolEvents.length > 0" class="draft-tool-events">
						<div v-for="(ev, i) in draft.toolEvents" :key="i" class="draft-tool-line">
							<span v-if="ev.kind === 'use'">↪ {{ t('aiquila', 'Using tool: {name}', { name: ev.name }) }}</span>
							<span v-else>← {{ t('aiquila', 'Tool result received') }}</span>
						</div>
					</div>
					<details v-if="draft.thinking.text || draft.thinking.active" class="draft-thinking" :open="draft.thinking.active">
						<summary>
							{{ draft.thinking.active
								? t('aiquila', 'Thinking…')
								: t('aiquila', 'Thought for {seconds} s', { seconds: (draft.thinking.ms / 1000).toFixed(1) }) }}
						</summary>
						<div v-if="draft.thinking.text" class="draft-thinking__text">
							{{ draft.thinking.text }}
						</div>
					</details>
					<div v-if="draft.assistantText" class="message-content" style="white-space: pre-wrap;">
						{{ draft.assistantText }}
					</div>
					<div v-else-if="!draft.thinking.active" class="chat-loading-inline">
						<NcLoadingIcon :size="20" />
						<span>{{ t('aiquila', 'Working…') }}</span>
					</div>
					<div v-if="draft.error" class="draft-error">
						{{ draft.error }}
					</div>
				</div>
				<div v-if="sending && !draft.active" class="chat-loading">
					<NcLoadingIcon :size="32" />
					<span>{{ t('aiquila', 'Working…') }}</span>
				</div>
				<div v-if="notice" class="chat-notice" :class="{ 'chat-notice-error': noticeIsError }">
					<span>{{ notice }}</span>
					<button class="notice-close" @click="notice = null">
						✕
					</button>
				</div>
			</div>
		</div>
		<div v-if="verbose && conversationTokens.total > 0" class="token-summary">
			{{ t('aiquila', 'Total: {total} tokens ({input} in / {output} out)', conversationTokens) }}
		</div>
		<div v-if="showSearch" class="search-bar">
			<input
				v-model="searchQuery"
				:placeholder="t('aiquila', 'Search messages…')"
				class="search-input"
				@keydown.escape="showSearch = false">
			<button class="search-close" @click="showSearch = false">
				✕
			</button>
		</div>
		<div v-if="showProjectPicker" class="project-picker">
			<NcSelect
				ref="projectSelect"
				:options="projectOptions"
				:placeholder="t('aiquila', 'Select a project…')"
				label="label"
				:reduce="o => o.value"
				:autoscroll="false"
				@update:modelValue="attachProject($event)" />
			<button class="picker-close" @click="showProjectPicker = false">
				✕
			</button>
		</div>
		<ConversationStatsDialog
			v-if="showStats"
			:conversationId="conversation.id"
			@close="showStats = false" />
		<ChatInput
			:disabled="sending"
			@send="onSend"
			@command="onCommand" />
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import ChatIcon from 'vue-material-design-icons/Chat.vue'
import ChatInput from './ChatInput.vue'
import ConversationModelPicker from './ConversationModelPicker.vue'
import ConversationStatsDialog from './ConversationStatsDialog.vue'
import MessageBubble from './MessageBubble.vue'
import { getConversationThinking, sendMessage, sendMessageStream, updateConversation } from '../api.js'
import logger from '../logger.js'

const DOT_PATTERNS = ['·····', '··●··', '·●●●·', '●●●●●', '·●●●·', '··●··']

/** How close to the bottom (px) still counts as "at the bottom" for autoscroll. */
const STICK_THRESHOLD_PX = 32

/** A fresh streaming draft. */
function emptyDraft(conversationId = null) {
	return {
		active: conversationId !== null,
		conversationId,
		userMessage: null,
		assistantText: '',
		toolEvents: [],
		error: null,
		thinking: { active: false, text: '', ms: 0, startedAt: 0 },
	}
}

export default {
	name: 'ChatView',
	components: {
		NcLoadingIcon,
		NcSelect,
		NcEmptyContent,
		NcButton,
		ChatIcon,
		MessageBubble,
		ChatInput,
		ConversationModelPicker,
		ConversationStatsDialog,
	},

	props: {
		conversation: {
			type: Object,
			default: null,
		},

		projects: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['conversationUpdated', 'messageSent', 'newChat'],
	data() {
		return {
			sending: false,
			verbose: false,
			dotPattern: DOT_PATTERNS[0],
			dotIndex: 0,
			dotTimer: null,
			showSearch: false,
			showStats: false,
			searchQuery: '',
			showProjectPicker: false,
			notice: null,
			noticeIsError: false,
			draft: emptyDraft(),
			thinkingState: null,
			// Follow new content only while the user is at the bottom, so
			// scrolling up to reread during a stream is not undone.
			stickToBottom: true,
		}
	},

	computed: {
		/** The draft belongs to the conversation it was sent in, not the one shown now. */
		showDraft() {
			return this.draft.active && this.draft.conversationId === this.conversation.id
		},

		/** Reopening the conversation mid-stream loads the stored message as well. */
		showDraftUserMessage() {
			const message = this.draft.userMessage
			return this.showDraft && message !== null
				&& !this.conversation.messages.some((m) => m.id === message.id)
		},

		/** Everything that can change the effective thinking state. */
		thinkingInputs() {
			const c = this.conversation
			return c ? [c.id, c.provider, c.model, c.effort, c.thinking, c.thinkingBudget].join('|') : ''
		},

		thinkingAdjusted() {
			return (this.thinkingState?.adjustments || []).length > 0
		},

		thinkingBadge() {
			const s = this.thinkingState
			if (!s || s.state === 'none') {
				return ''
			}
			let label
			if (s.state === 'budget') {
				label = t('aiquila', 'Thinking: {budget} tokens', { budget: s.budget })
			} else if (s.state === 'off') {
				label = t('aiquila', 'Thinking: off')
			} else if (s.state === 'on') {
				label = t('aiquila', 'Thinking: on')
			} else if (s.alwaysOn) {
				label = t('aiquila', 'Thinking: always on')
			} else {
				label = t('aiquila', 'Thinking: adaptive')
			}
			return s.effort ? label + ' · ' + t('aiquila', 'effort {effort}', { effort: s.effort }) : label
		},

		thinkingBadgeTitle() {
			const s = this.thinkingState
			if (!s) {
				return ''
			}
			const notes = []
			if ((s.adjustments || []).includes('thinking_always_on')) {
				notes.push(t('aiquila', '{model} always thinks; "off" has no effect. Lower /effort to make it cheaper.', { model: s.model }))
			}
			if ((s.adjustments || []).includes('effort_capped')) {
				notes.push(t('aiquila', 'With thinking off, {model} runs at most at effort "{effort}".', { model: s.model, effort: s.effort }))
			}
			if (s.mode === 'auto' && !notes.length) {
				notes.push(t('aiquila', 'Follows the default for {model}. Change it with /thinking and /effort.', { model: s.model }))
			}
			return notes.join(' ')
		},

		conversationTokens() {
			let input = 0
			let output = 0
			for (const msg of this.conversation.messages) {
				if (msg.role === 'assistant') {
					input += msg.inputTokens || 0
					output += msg.outputTokens || 0
				}
			}
			return { total: input + output, input, output }
		},

		projectName() {
			if (!this.conversation.projectId) {
				return null
			}
			const project = this.projects.find((p) => p.id === this.conversation.projectId)
			return project?.title || null
		},

		projectOptions() {
			return this.projects.map((p) => ({
				value: p.id,
				label: p.title,
			}))
		},
	},

	watch: {
		thinkingInputs: {
			handler() {
				this.refreshThinking()
			},

			immediate: true,
		},

		'conversation.id': {
			handler() {
				// Reset verbose on conversation switch (keep user preference via settings default)
				this.showSearch = false
				this.showStats = false
				this.searchQuery = ''
				this.showProjectPicker = false
				// A newly opened conversation starts at its latest message. The
				// list element only exists while a conversation is shown.
				this.stickToBottom = true
				this.$nextTick(() => {
					this.observeMessages()
					this.scrollToBottom()
				})
			},

			immediate: true,
		},

		showProjectPicker(val) {
			if (val) {
				this.$nextTick(() => {
					const input = this.$refs.projectSelect?.$el?.querySelector('input')
					if (input) {
						input.focus()
						input.click()
					}
				})
			}
		},
	},

	created() {
		// Not reactive: DOM bookkeeping for observeMessages().
		this.resizeObserver = null
		this.observedContent = null
	},

	mounted() {
		this.dotTimer = setInterval(() => {
			this.dotIndex = (this.dotIndex + 1) % DOT_PATTERNS.length
			this.dotPattern = DOT_PATTERNS[this.dotIndex]
		}, 400)
	},

	beforeUnmount() {
		if (this.dotTimer) {
			clearInterval(this.dotTimer)
			this.dotTimer = null
		}
		this.resizeObserver?.disconnect()
		this.resizeObserver = null
	},

	methods: {
		t,
		scrollToBottom() {
			const container = this.$refs.messagesContainer
			if (container) {
				container.scrollTop = container.scrollHeight
			}
		},

		/**
		 * Records whether the user is at the bottom. Runs on every scroll,
		 * including the ones scrollToBottom() causes, so the flag always
		 * reflects the position before the next content change.
		 */
		onMessagesScroll() {
			const c = this.$refs.messagesContainer
			if (c) {
				this.stickToBottom = c.scrollHeight - c.scrollTop - c.clientHeight <= STICK_THRESHOLD_PX
			}
		},

		/**
		 * Keeps the list pinned to the bottom while stickToBottom is set.
		 * Observing the content covers everything that grows it — persisted
		 * messages, the streaming draft, an opened thinking block, late-loading
		 * markdown or images — without a deep watcher on each. Observing the
		 * container covers the viewport shrinking when a bar opens below it.
		 */
		observeMessages() {
			const el = this.$refs.messagesContent || null
			if (el === this.observedContent) {
				return
			}
			this.resizeObserver?.disconnect()
			this.observedContent = el
			if (!el || typeof ResizeObserver === 'undefined') {
				return
			}
			this.resizeObserver ??= new ResizeObserver(() => {
				if (this.stickToBottom) {
					this.scrollToBottom()
				}
			})
			this.resizeObserver.observe(el)
			this.resizeObserver.observe(this.$refs.messagesContainer)
		},

		resetDraft() {
			this.draft = emptyDraft()
		},

		async refreshThinking() {
			const id = this.conversation?.id
			if (!id) {
				this.thinkingState = null
				return
			}
			try {
				const { data } = await getConversationThinking(id)
				// Ignore a late answer for a conversation that is no longer shown.
				if (this.conversation?.id === id) {
					this.thinkingState = data
				}
			} catch {
				this.thinkingState = null
			}
		},

		async onSend({ prompt, files }) {
			this.sending = true
			// Sending is a request to see the reply.
			this.stickToBottom = true
			const filePaths = files.map((f) => f.path)
			// The user can open another conversation before the reply is done.
			const conversationId = this.conversation.id
			let userMessage = null
			let assistantMessage = null
			let conversationUpdate = null

			this.draft = emptyDraft(conversationId)

			try {
				await sendMessageStream(conversationId, prompt, filePaths, (event) => {
					switch (event.type) {
						case 'user_message':
							this.draft.userMessage = event.userMessage
							userMessage = event.userMessage
							break
						case 'text_delta':
							this.draft.assistantText += event.text || ''
							break
						case 'thinking_start':
							this.draft.thinking.active = true
							this.draft.thinking.startedAt = Date.now()
							break
						case 'thinking_delta':
							this.draft.thinking.text += event.text || ''
							break
						case 'thinking_stop':
							this.draft.thinking.active = false
							this.draft.thinking.ms += event.duration_ms ?? (Date.now() - this.draft.thinking.startedAt)
							break
						case 'tool_use':
							this.draft.toolEvents.push({ kind: 'use', name: event.name })
							break
						case 'tool_result':
							this.draft.toolEvents.push({ kind: 'result', toolUseId: event.tool_use_id })
							break
						case 'error':
							this.draft.error = event.error || 'Stream error'
							break
						case 'persisted':
							assistantMessage = event.assistantMessage
							conversationUpdate = event.conversation
							break
					}
				})

				if (userMessage && assistantMessage) {
					this.$emit('messageSent', { conversationId, userMessage, assistantMessage, conversation: conversationUpdate })
					if (conversationUpdate) {
						this.$emit('conversationUpdated', conversationUpdate)
					}
				} else if (userMessage) {
					logger.warn('stream ended before the reply was stored')
					this.onReplyInterrupted(conversationId, userMessage)
				} else {
					// Nothing was stored — fall back.
					logger.warn('stream completed without any message; falling back')
					await this.sendNonStreaming(conversationId, prompt, filePaths)
				}
			} catch (err) {
				if (userMessage) {
					logger.error('stream broke off', { error: err })
					this.onReplyInterrupted(conversationId, userMessage)
					return
				}
				// Initial fetch / parse failure → fall back to non-streaming so the
				// user still gets a reply rather than a silent dead end.
				logger.error('streaming failed, falling back to non-streaming', { error: err })
				try {
					await this.sendNonStreaming(conversationId, prompt, filePaths)
				} catch (err2) {
					// Both paths are gone, so there is no reply coming. Say why —
					// this used to reset the draft and leave the message looking
					// like it vanished, which is what a blocked provider (403)
					// or an expired session looks like from the user's side.
					logger.error('non-streaming fallback also failed', { error: err2 })
					this.noticeIsError = true
					this.notice = err2.response?.data?.error
						|| t('aiquila', 'Your message could not be sent.')
				}
			} finally {
				this.resetDraft()
				this.sending = false
			}
		},

		/**
		 * The stream stopped after the server had stored the user's message.
		 * Sending it again would store it twice and pay for a second reply.
		 */
		onReplyInterrupted(conversationId, userMessage) {
			this.$emit('messageSent', { conversationId, userMessage, assistantMessage: null, conversation: null })
			this.noticeIsError = true
			this.notice = t('aiquila', 'The connection was lost before the reply was complete. Your message was saved.')
		},

		async sendNonStreaming(conversationId, prompt, filePaths) {
			const { data } = await sendMessage(conversationId, prompt, filePaths)
			this.$emit('messageSent', { ...data, conversationId })
			this.$emit('conversationUpdated', data.conversation)
		},

		onCommand({ type, args }) {
			switch (type) {
				case 'toggle-verbose':
					this.verbose = !this.verbose
					break
				case 'show-stats':
					this.showStats = true
					break
				case 'search':
					this.showSearch = true
					this.searchQuery = args || ''
					break
				case 'remove-project':
					this.detachProject()
					break
				case 'set-effort':
					this.setEffort(args || '')
					break
				case 'set-thinking':
					this.setThinking(args || '')
					break
				case 'set-thinking-budget':
					this.setThinkingBudget(args || '')
					break
				case 'set-fast':
					this.setFast(args || '')
					break
				case 'add-project':
					if (args) {
						const id = parseInt(args, 10)
						if (!isNaN(id)) {
							this.attachProject(id)
							return
						}
					}
					if (this.projects.length === 0) {
					// No projects exist — nothing to pick
						return
					}
					this.showProjectPicker = true
					break
			}
		},

		async attachProject(projectId) {
			try {
				const { data } = await updateConversation(this.conversation.id, { projectId })
				this.$emit('conversationUpdated', data)
			} catch (err) {
				logger.error('Failed to attach project', { error: err })
			} finally {
				this.showProjectPicker = false
			}
		},

		async setEffort(effort) {
			try {
				const { data } = await updateConversation(this.conversation.id, { effort })
				this.$emit('conversationUpdated', data)
				this.noticeIsError = false
				this.notice = effort === ''
					? t('aiquila', 'Effort reset to default for this conversation — applies to new messages only')
					: t('aiquila', 'Effort set to {effort} for this conversation — applies to new messages only', { effort })
			} catch (err) {
				this.noticeIsError = true
				this.notice = err.response?.data?.error || t('aiquila', 'Failed to set effort')
			}
		},

		async setThinking(value) {
			if (!['on', 'off', 'auto', ''].includes(value)) {
				this.noticeIsError = true
				this.notice = t('aiquila', 'Usage: /thinking:on, /thinking:off or /thinking:auto')
				return
			}
			try {
				const { data } = await updateConversation(this.conversation.id, { thinking: value })
				this.$emit('conversationUpdated', data)
				this.noticeIsError = false
				this.notice = value === '' || value === 'auto'
					? t('aiquila', 'Thinking reset to default for this conversation — applies to new messages only')
					: t('aiquila', 'Thinking turned {value} for this conversation — applies to new messages only', { value })
			} catch (err) {
				this.noticeIsError = true
				this.notice = err.response?.data?.error || t('aiquila', 'Failed to set thinking')
			}
		},

		async setThinkingBudget(value) {
			// "off" reads better than an empty command for "stop capping this".
			const budget = value === 'off' ? '' : value
			if (budget !== '' && !/^\d+$/.test(budget)) {
				this.noticeIsError = true
				this.notice = t('aiquila', 'Usage: /thinking-budget:8000 or /thinking-budget:off')
				return
			}
			try {
				const { data } = await updateConversation(this.conversation.id, { thinkingBudget: budget })
				this.$emit('conversationUpdated', data)
				this.noticeIsError = false
				this.notice = budget === ''
					? t('aiquila', 'Thinking budget cleared — back to adaptive thinking for this conversation')
					: t('aiquila', 'Thinking budget set to {budget} tokens for this conversation — applies to new messages only', { budget })
			} catch (err) {
				this.noticeIsError = true
				this.notice = err.response?.data?.error || t('aiquila', 'Failed to set thinking budget')
			}
		},

		async setFast(value) {
			if (!['on', 'off', ''].includes(value)) {
				this.noticeIsError = true
				this.notice = t('aiquila', 'Usage: /fast:on or /fast:off')
				return
			}
			try {
				const { data } = await updateConversation(this.conversation.id, { speedFast: value })
				this.$emit('conversationUpdated', data)
				this.noticeIsError = false
				if (value === '') {
					this.notice = t('aiquila', 'Fast mode reset to the instance default for this conversation — applies to new messages only')
				} else if (value === 'on') {
					this.notice = t('aiquila', 'Fast mode on for this conversation — roughly twice the price per token; applies to new messages only')
				} else {
					this.notice = t('aiquila', 'Fast mode off for this conversation — applies to new messages only')
				}
			} catch (err) {
				this.noticeIsError = true
				this.notice = err.response?.data?.error || t('aiquila', 'Failed to set fast mode')
			}
		},

		async detachProject() {
			try {
				const { data } = await updateConversation(this.conversation.id, { projectId: null })
				this.$emit('conversationUpdated', data)
			} catch (err) {
				logger.error('Failed to detach project', { error: err })
			}
		},
	},
}
</script>

<style scoped>
.chat-header {
	display: flex;
	justify-content: flex-end;
	align-items: center;
	gap: 8px;
	padding: 8px 12px;
	border-bottom: 1px solid var(--color-border);
}

.thinking-badge {
	font-size: 12px;
	padding: 2px 8px;
	border-radius: var(--border-radius-pill, 12px);
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	cursor: help;
}

.thinking-badge--adjusted {
	color: var(--color-warning-text, var(--color-warning));
}

.draft-thinking {
	margin: 4px 0 8px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.draft-thinking summary {
	cursor: pointer;
}

.draft-thinking__text {
	margin-top: 4px;
	padding-left: 8px;
	border-left: 2px solid var(--color-border);
	white-space: pre-wrap;
}

.chat-view {
	display: flex;
	flex-direction: column;
	height: 100%;
}

.chat-notice {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 8px 16px;
	padding: 8px 12px;
	border-radius: var(--border-radius);
	background: var(--color-primary-element-light);
	font-size: 13px;
}

.chat-notice-error {
	background: var(--color-error-hover, #fdd);
}

.notice-close {
	margin-left: auto;
	background: none;
	border: none;
	cursor: pointer;
}

.project-badge {
	display: flex;
	align-items: center;
	gap: 6px;
	padding: 6px 16px;
	background: var(--color-primary-element-light);
	border-bottom: 1px solid var(--color-border);
	font-size: 13px;
}

.badge-icon {
	font-size: 14px;
}

.badge-label {
	font-weight: 600;
}

.badge-remove {
	margin-left: auto;
	background: none;
	border: none;
	cursor: pointer;
	color: var(--color-text-lighter);
	font-size: 14px;
	padding: 0 4px;
	border-radius: 50%;
}

.badge-remove:hover {
	color: var(--color-error);
}

.chat-messages {
	flex: 1;
	overflow-y: auto;
	padding: 16px;
}

.token-summary {
	padding: 4px 16px;
	font-size: 12px;
	color: var(--color-text-lighter);
	text-align: right;
}

.chat-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 12px;
	color: var(--color-text-lighter);
}

.chat-loading-inline {
	display: flex;
	align-items: center;
	gap: 6px;
	padding: 4px 0;
	color: var(--color-text-lighter);
	font-size: 12px;
}

.draft-tool-events {
	margin: 4px 0 6px 0;
	font-size: 12px;
	color: var(--color-text-lighter);
	font-style: italic;
}

.draft-tool-line {
	padding: 1px 0;
}

.draft-error {
	margin-top: 6px;
	padding: 6px 8px;
	background: var(--color-warning-text, rgba(255, 0, 0, 0.05));
	border-left: 3px solid var(--color-error);
	font-size: 12px;
	color: var(--color-error);
}

/* Empty state with ASCII art */
.empty-state {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	height: 100%;
	opacity: 0.7;
}

.ascii-art {
	font-family: 'Menlo', 'Consolas', 'Liberation Mono', monospace;
	font-size: 18px;
	text-align: center;
	color: var(--color-text-lighter);
	line-height: 1.4;
	user-select: none;
	margin: 0;
}

.empty-hint {
	margin-top: 16px;
	color: var(--color-text-lighter);
	font-size: 15px;
}

/* Search bar */
.search-bar {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 8px 16px;
	border-top: 1px solid var(--color-border);
	background: var(--color-background-hover);
}

.search-input {
	flex: 1;
	padding: 6px 10px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	font-size: 14px;
	background: var(--color-main-background);
	color: var(--color-main-text);
}

.search-close {
	background: none;
	border: none;
	cursor: pointer;
	color: var(--color-text-lighter);
	font-size: 16px;
	padding: 4px;
}

.search-close:hover {
	color: var(--color-error);
}

.project-picker {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 8px 16px;
	border-top: 1px solid var(--color-border);
	background: var(--color-background-hover);
}

.project-picker :deep(.v-select) {
	flex: 1;
}

.picker-close {
	background: none;
	border: none;
	cursor: pointer;
	color: var(--color-text-lighter);
	font-size: 16px;
	padding: 4px;
}

.picker-close:hover {
	color: var(--color-error);
}
</style>
