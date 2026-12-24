// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Incremental Server-Sent Events decoder, the browser's counterpart of
 * lib/Http/SseDecoder.php.
 *
 * Follows the event stream interpretation in the WHATWG HTML standard
 * (§9.2.6): lines end in CRLF, LF or CR; one space after the field's colon is
 * dropped; repeated `data` lines join with a newline; an event the stream
 * ended in the middle of is not delivered. Only `data` is read, because our
 * events carry their type inside the JSON.
 */
export class SseDecoder {
	#tail = ''
	#afterCr = false
	#data = []

	/**
	 * @param {string} chunk decoded text, cut anywhere
	 * @return {string[]} the data of each event this chunk completed
	 */
	feed(chunk) {
		if (chunk === '') {
			return []
		}
		// A CR ends its line at once. An LF that follows in the next chunk
		// belongs to it and is not another, empty line.
		const text = this.#afterCr && chunk.startsWith('\n') ? chunk.slice(1) : chunk
		this.#afterCr = text.endsWith('\r')

		const lines = (this.#tail + text).split(/\r\n|\n|\r/)
		this.#tail = lines.pop()

		const events = []
		for (const line of lines) {
			if (line === '') {
				const data = this.#data.join('\n')
				this.#data = []
				if (data !== '') {
					events.push(data)
				}
			} else if (line === 'data') {
				this.#data.push('')
			} else if (line.startsWith('data:')) {
				this.#data.push(line.slice(line[5] === ' ' ? 6 : 5))
			}
		}
		return events
	}
}
