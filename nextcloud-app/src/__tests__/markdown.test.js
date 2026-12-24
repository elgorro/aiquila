// SPDX-License-Identifier: AGPL-3.0-or-later
// DOMPurify does not work in happy-dom.
// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed } from 'vue'

let attachCopyHandlers, renderMarkdown, resolveLanguage

function dom(html) {
	const el = document.createElement('div')
	el.innerHTML = html
	return el
}

// Loaded grammars are module state, so every test starts with none.
beforeEach(async () => {
	vi.resetModules()
	;({ attachCopyHandlers, renderMarkdown, resolveLanguage } = await import('../utils/markdown.js'))
})

afterEach(() => {
	vi.doUnmock('highlight.js/lib/languages/go')
	vi.unstubAllGlobals()
	vi.useRealTimers()
})

describe('resolveLanguage', () => {
	it.each([
		['js', 'javascript'],
		['TS', 'typescript'],
		['python title="x.py"', 'python'],
		['c++', 'cpp'],
		['klingon', null],
		['constructor', null],
		['', null],
		[undefined, null],
	])('%s is %s', (lang, expected) => {
		expect(resolveLanguage(lang)).toBe(expected)
	})
})

describe('renderMarkdown', () => {
	it('returns a string, not a promise', () => {
		expect(renderMarkdown('hi')).toBe('<p>hi</p>\n')
	})

	it('turns a single newline into a line break', () => {
		expect(dom(renderMarkdown('a\nb')).querySelectorAll('br')).toHaveLength(1)
	})

	it('renders links and GFM tables', () => {
		const el = dom(renderMarkdown('[docs](https://example.com)\n\n| a | b |\n|---|---|\n| 1 | 2 |'))

		expect(el.querySelector('a').getAttribute('href')).toBe('https://example.com')
		expect([...el.querySelectorAll('td')].map((c) => c.textContent)).toEqual(['1', '2'])
	})

	it('shows a fence as escaped plain text before its grammar has loaded', () => {
		const code = 'if (a < b && c) { x = "<b>" }'
		const el = dom(renderMarkdown('```js\n' + code + '\n```'))

		expect(el.querySelector('.code-block .code-lang').textContent).toBe('javascript')
		expect(el.querySelector('.copy-code-btn').getAttribute('data-code')).toBe(code)
		expect(el.querySelector('code').textContent).toBe(code)
		expect(el.querySelector('code').children).toHaveLength(0)
	})

	it('highlights again once the grammar has loaded', async () => {
		const html = computed(() => renderMarkdown('```js\nconst a = "<b>"\n```'))
		expect(html.value).not.toContain('hljs-')

		await vi.waitFor(() => expect(html.value).toContain('hljs-keyword'))
		expect(dom(html.value).querySelector('code').textContent).toBe('const a = "<b>"')
	})

	it('detects the language of an unlabelled fence', async () => {
		const html = computed(() => renderMarkdown('```\n{"a": 1}\n```'))

		await vi.waitFor(() => expect(html.value).toContain('hljs-'))
		expect(dom(html.value).querySelector('.code-lang').textContent).toBe('code')
	})

	it('stays plain text when the grammar cannot be loaded', async () => {
		vi.doMock('highlight.js/lib/languages/go', () => {
			throw new Error('chunk failed')
		})
		const html = computed(() => renderMarkdown('```go\nfunc main() {}\n```'))
		void html.value
		await new Promise((resolve) => setTimeout(resolve, 50))

		expect(html.value).not.toContain('hljs-')
		expect(dom(html.value).querySelector('code').textContent).toBe('func main() {}')
	})
})

describe('sanitising', () => {
	it.each([
		['<img src=x onerror=alert(1)>', '[onerror]'],
		['<script>alert(1)</script>', 'script'],
		['<svg><script>alert(1)</script></svg>', 'svg, script'],
		['<iframe src="https://evil.example"></iframe>', 'iframe'],
		['<form action="https://evil.example"><input></form>', 'form'],
		['<style>body { display: none }</style>', 'style'],
		['<p style="position:fixed">x</p>', '[style]'],
		['<p id="content" name="x">x</p>', '[id], [name]'],
		['[x](javascript:alert(1))', '[href]'],
		['<a href="java&#10;script:alert(1)">x</a>', '[href]'],
	])('%s leaves no %s', (text, selector) => {
		expect(dom(renderMarkdown('before\n\n' + text)).querySelector(selector)).toBeNull()
	})

	it('keeps harmless HTML, task lists and ordinary links', () => {
		const el = dom(renderMarkdown('H<sub>2</sub>O <a href="mailto:a@example.com">mail</a>\n\n- [x] done'))

		expect(el.querySelector('sub').textContent).toBe('2')
		expect(el.querySelector('a').getAttribute('href')).toBe('mailto:a@example.com')
		expect(el.querySelector('input[type=checkbox]').checked).toBe(true)
	})
})

describe('attachCopyHandlers', () => {
	it('copies the code exactly, entities included, and says so', async () => {
		vi.useFakeTimers()
		const writeText = vi.fn().mockResolvedValue()
		vi.stubGlobal('navigator', { clipboard: { writeText } })
		const code = '<p title="x">a &lt; b &amp;&amp; c</p>'
		const el = dom(renderMarkdown('```html\n' + code + '\n```'))
		const button = el.querySelector('button')

		attachCopyHandlers(el)
		attachCopyHandlers(el)
		button.click()
		await vi.advanceTimersByTimeAsync(0)

		expect(writeText.mock.calls).toEqual([[code]])
		expect(button.textContent).toBe('Copied!')
		await vi.advanceTimersByTimeAsync(2000)
		expect(button.textContent).toBe('Copy')
	})

	it('accepts a missing element', () => {
		expect(() => attachCopyHandlers(null)).not.toThrow()
	})
})
