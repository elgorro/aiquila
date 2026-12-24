// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, describe, expect, it, vi } from 'vitest'
import { buildFilesAppUrl, formatPageRanges, groupCitations, groupLabel, groupTooltip, openCitationSource } from '../utils/citations.js'

const t = (app, text) => text
function page(index, start, end, text) {
	return {
		type: 'page_location',
		document_index: index,
		document_title: `Doc ${index}`,
		start_page_number: start,
		end_page_number: end,
		cited_text: text,
	}
}

function failing() {
	throw new Error('no handler')
}

afterEach(() => {
	vi.unstubAllGlobals()
})

it.each([
	[[3, 4, 5, 7, 9, 10], '3–5, 7, 9–10'],
	[[2, 1, 2], '1–2'],
	[[4], '4'],
	[[undefined, NaN], '?'],
	[[], '?'],
])('formatPageRanges(%j) is %s', (pages, expected) => {
	expect(formatPageRanges(pages)).toBe(expected)
})

describe('groupCitations', () => {
	it('merges page citations per document', () => {
		const doc = { path: '/a.pdf' }
		const groups = groupCitations([page(0, 1, 2, 'x'), page(1, 5), page(0, 4, undefined, 'y')], { 0: doc })

		expect(groups).toHaveLength(2)
		expect(groups[0]).toMatchObject({ document: doc, pages: [1, 2, 4] })
		expect(groupLabel(groups[0], t)).toBe('Doc 0 p.1–2, 4')
		expect(groupTooltip(groups[0])).toBe('x\n\ny')
		expect(groups[1].document).toBeNull()
	})

	it('keeps character citations apart', () => {
		const c = { type: 'char_location', document_index: 0, document_title: 'Notes', cited_text: 'x' }

		const groups = groupCitations([c, c], undefined)

		expect(groups).toHaveLength(2)
		expect(groupLabel(groups[0], t)).toBe('Notes')
	})

	it('labels a citation without a title', () => {
		expect(groupLabel(groupCitations([{}], {})[0], t)).toBe('Document')
	})
})

describe('opening a source', () => {
	const group = { kind: 'page_location', pages: [7, 3], document: { path: '/Reports & more/a b.pdf' } }

	it('links to the file and its first cited page', () => {
		const url = new URL(buildFilesAppUrl(group), 'https://cloud.example.com')

		expect(url.searchParams.get('dir')).toBe('/Reports & more')
		expect(url.searchParams.get('openfile')).toBe('a b.pdf')
		expect(url.hash).toBe('#page=3')
	})

	it('uses / as the folder of a file at the root', () => {
		expect(buildFilesAppUrl({ kind: 'char_location', document: { path: '/a.txt' } })).toContain('dir=%2F&openfile=a.txt')
	})

	it('prefers the Viewer', () => {
		const open = vi.fn()
		vi.stubGlobal('OCA', { Viewer: { open } })
		vi.stubGlobal('open', vi.fn())

		expect(openCitationSource(group)).toBe(true)
		expect(open).toHaveBeenCalledWith({ path: group.document.path })
		expect(window.open).not.toHaveBeenCalled()
	})

	it('opens Files when the Viewer fails', () => {
		vi.stubGlobal('OCA', { Viewer: { open: vi.fn().mockImplementation(failing) } })
		vi.stubGlobal('open', vi.fn())

		expect(openCitationSource(group)).toBe(true)
		expect(window.open).toHaveBeenCalledWith(buildFilesAppUrl(group), '_blank', 'noopener')
	})

	it('does nothing for an unknown document', () => {
		expect(openCitationSource({ document: null })).toBe(false)
		expect(buildFilesAppUrl({ document: null })).toBeNull()
	})
})
