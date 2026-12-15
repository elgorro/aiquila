// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import SequenceEditor from '../components/settings/SequenceEditor.vue'

// Plain stand-ins for the @nextcloud/vue components: the tests are about this
// component's logic, not the library's rendering.
const stubs = {
	NcActionButton: true,
	NcActions: true,
	NcButton: { template: '<button><slot /></button>' },
	NcCheckboxRadioSwitch: true,
	NcNoteCard: { props: ['type'], template: '<div class="note" :data-type="type"><slot /></div>' },
	NcSelect: true,
	NcTextField: true,
}

const schema = { type: 'object', properties: {} }
const annotations = { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false }
const catalog = {
	inputTypes: ['string'],
	tools: [
		{ name: 'list_files', title: 'List files', category: 'files', description: '', annotations, inputSchema: schema },
		{
			name: 'recognize_list_face_clusters',
			title: 'List face clusters',
			category: 'recognize',
			description: '',
			annotations,
			inputSchema: schema,
			optIn: 'MCP_FACE_TOOLS_ENABLED',
		},
	],
}

function mountWith(tools) {
	const sequence = {
		slug: 'faces',
		title: 'Faces',
		definition: { inputs: [], steps: tools.map((tool) => ({ tool, arguments: {} })) },
	}
	return mount(SequenceEditor, { props: { sequence, catalog }, global: { stubs } })
}

describe('SequenceEditor', () => {
	it('warns on a step whose tool needs an admin opt-in', () => {
		const wrapper = mountWith(['recognize_list_face_clusters'])
		const notes = wrapper.findAll('.seq-editor__opt-in')
		expect(notes).toHaveLength(1)
		expect(notes[0].attributes('data-type')).toBe('warning')
		expect(notes[0].text()).toContain('MCP_FACE_TOOLS_ENABLED=true')
	})

	it('shows no opt-in warning for other tools', () => {
		const wrapper = mountWith(['list_files'])
		expect(wrapper.findAll('.seq-editor__opt-in')).toHaveLength(0)
	})
})
