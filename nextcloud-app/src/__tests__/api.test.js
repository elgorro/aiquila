// SPDX-License-Identifier: AGPL-3.0-or-later

import axios from '@nextcloud/axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createProjectFromTemplate, getTeams, getTeamWorkspace, isImageMime, sendMessageStream } from '../api.js'
import logger from '../logger.js'

vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => `/index.php${path}`,
	generateOcsUrl: (path, params = {}) => '/ocs/' + path.replace(/\{(\w+)\}/g, (m, k) => params[k]),
}))
vi.mock('../logger.js', () => ({ default: { warn: vi.fn(), error: vi.fn() } }))

const frame = (event) => `data: ${JSON.stringify(event)}\n\n`

/** A response whose body arrives in exactly these chunks (strings or bytes). */
function streamOf(chunks, init) {
	const encoder = new TextEncoder()
	return new Response(new ReadableStream({
		start(controller) {
			for (const chunk of chunks) {
				controller.enqueue(typeof chunk === 'string' ? encoder.encode(chunk) : chunk)
			}
			controller.close()
		},
	}), init)
}

async function eventsFrom(chunks) {
	fetch.mockResolvedValue(streamOf(chunks))
	const events = []
	await sendMessageStream(7, 'hi', [], (e) => events.push(e))
	return events
}

beforeEach(() => {
	vi.stubGlobal('fetch', vi.fn())
	for (const fn of [axios.get, axios.post, logger.warn, logger.error]) {
		vi.mocked(fn).mockReset()
	}
})

afterEach(() => {
	vi.unstubAllGlobals()
})

describe('sendMessageStream', () => {
	it('posts the prompt and files with the request token', async () => {
		fetch.mockResolvedValue(streamOf([]))
		await sendMessageStream(7, 'hi', ['/a.txt'], () => {})

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe('/index.php/apps/aiquila/api/conversations/7/messages/stream')
		expect(options.method).toBe('POST')
		expect(options.headers).toMatchObject({ requesttoken: 'token-1', Accept: 'text/event-stream' })
		expect(JSON.parse(options.body)).toEqual({ prompt: 'hi', files: ['/a.txt'] })
	})

	it('delivers several events of one chunk in order', async () => {
		const events = [{ type: 'text_delta', text: 'a' }, { type: 'text_delta', text: 'b' }, { type: 'done' }]

		expect(await eventsFrom([events.map(frame).join('')])).toEqual(events)
	})

	it('puts events back together wherever the network cut them', async () => {
		const events = [{ type: 'text_delta', text: 'Grüße 👋\n\nzwei' }, { type: 'done' }]
		const bytes = new TextEncoder().encode(events.map(frame).join(''))

		// One byte per chunk cuts through the JSON, the blank line and every UTF-8 sequence.
		expect(await eventsFrom([...bytes].map((b) => Uint8Array.of(b)))).toEqual(events)
	})

	it.each([['CRLF', '\r\n'], ['CR', '\r'], ['LF', '\n']])('accepts %s line endings, wherever the network cut them', async (name, eol) => {
		const events = [{ type: 'text_delta', text: 'a' }, { type: 'done' }]
		const stream = events.map((e) => frame(e).replaceAll('\n', eol)).join('')

		expect(await eventsFrom([stream])).toEqual(events)
		expect(await eventsFrom([...stream])).toEqual(events)
	})

	it('does not take a CRLF split across two chunks for a blank line', async () => {
		// Read as two line endings, it would end the event after its first line.
		expect(await eventsFrom(['data: {"type":\r', '\ndata: "done"}\r\n\r', '\n'])).toEqual([{ type: 'done' }])
		expect(logger.warn).not.toHaveBeenCalled()
	})

	it('accepts data without a space after the colon', async () => {
		expect(await eventsFrom(['data:{"type":"done"}\n\n'])).toEqual([{ type: 'done' }])
	})

	it('joins the data lines of one event with a newline', async () => {
		// Joined without one, 1 and 2 would read as the number 12.
		expect(await eventsFrom(['data: {"type":"done","n":1\ndata: 2}\n\n', 'data: {"type":\ndata: "done"}\n\n'])).toEqual([{ type: 'done' }])
		expect(logger.warn).toHaveBeenCalledWith('malformed SSE event', expect.objectContaining({ data: '{"type":"done","n":1\n2}' }))
	})

	it('ignores comments and blocks without data', async () => {
		expect(await eventsFrom([': ping\n\n', 'event: x\n\n', frame({ type: 'done' })])).toEqual([{ type: 'done' }])
	})

	it('drops an event the stream ended in the middle of', async () => {
		expect(await eventsFrom([frame({ type: 'text_delta', text: 'a' }), 'data: {"type":"per'])).toEqual([{ type: 'text_delta', text: 'a' }])
	})

	it('logs malformed JSON and carries on', async () => {
		expect(await eventsFrom(['data: {nope\n\n', frame({ type: 'done' })])).toEqual([{ type: 'done' }])
		expect(logger.warn).toHaveBeenCalledWith('malformed SSE event', expect.objectContaining({ data: '{nope' }))
	})

	it('does not blame the stream when the handler throws', async () => {
		fetch.mockResolvedValue(streamOf([frame({ type: 'a' }), frame({ type: 'b' })]))
		const seen = []
		await sendMessageStream(7, 'hi', [], (e) => {
			seen.push(e.type)
			if (e.type === 'a') {
				throw new Error('bug')
			}
		})

		expect(seen).toEqual(['a', 'b'])
		expect(logger.warn).not.toHaveBeenCalled()
		expect(logger.error).toHaveBeenCalledWith('SSE event handler failed', expect.objectContaining({ type: 'a' }))
	})

	it('rejects on an HTTP error', async () => {
		fetch.mockResolvedValue(streamOf([], { status: 403 }))

		await expect(sendMessageStream(7, 'hi', [], () => {})).rejects.toThrow('HTTP 403')
	})

	it('rejects without a body', async () => {
		fetch.mockResolvedValue(new Response(null, { status: 200 }))

		await expect(sendMessageStream(7, 'hi', [], () => {})).rejects.toThrow('stream failed')
	})

	it('rejects when the connection breaks midway, after the events so far', async () => {
		let pulls = 0
		fetch.mockResolvedValue(new Response(new ReadableStream({
			pull(controller) {
				if (pulls++ === 0) {
					controller.enqueue(new TextEncoder().encode(frame({ type: 'a' })))
				} else {
					controller.error(new TypeError('network error'))
				}
			},
		})))
		const events = []

		await expect(sendMessageStream(7, 'hi', [], (e) => events.push(e))).rejects.toThrow('network error')
		expect(events).toEqual([{ type: 'a' }])
	})
})

describe('teams', () => {
	it('gives the workspace folder one leading slash', async () => {
		axios.get.mockResolvedValue({ data: { ocs: { data: { mountPoint: '/Team A/' } } } })

		expect(await getTeamWorkspace('t1')).toBe('/Team A')
		expect(axios.get.mock.calls[0][0]).toBe('/ocs/apps/circles/teams/t1/folder')
	})

	it('has no workspace on a 404, but passes other errors on', async () => {
		axios.get.mockRejectedValueOnce({ response: { status: 404 } })
		expect(await getTeamWorkspace('t1')).toBeNull()

		const failure = { response: { status: 500 } }
		axios.get.mockRejectedValueOnce(failure)
		await expect(getTeamWorkspace('t1')).rejects.toBe(failure)
	})

	it('lists only teams the user belongs to', async () => {
		axios.get.mockResolvedValue({ data: { ocs: { data: [
			{ id: '1', name: 'a', displayName: 'Team A', initiator: {} },
			{ id: '2', name: 'b', initiator: {} },
			{ id: '3', name: 'c', initiator: null },
		] } } })

		expect(await getTeams()).toEqual([{ id: '1', name: 'Team A' }, { id: '2', name: 'b' }])
	})
})

it('sends a project title only when there is one', () => {
	createProjectFromTemplate(4)
	createProjectFromTemplate(4, 'Mine')

	expect(axios.post.mock.calls.map((c) => c[1])).toEqual([{}, { title: 'Mine' }])
})

it('recognises the image types the models accept', () => {
	expect(isImageMime('image/png')).toBe(true)
	expect(isImageMime('image/svg+xml')).toBe(false)
	expect(isImageMime(undefined)).toBe(false)
})
