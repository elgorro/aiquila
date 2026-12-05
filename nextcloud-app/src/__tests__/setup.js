// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount } from '@vue/test-utils'
import { afterEach, vi } from 'vitest'

// A component left mounted keeps its window listeners and timers into the next test.
enableAutoUnmount(afterEach)

// The real @nextcloud/l10n reads translations from the server page. Here a
// string comes back as written, with its {placeholders} and %n filled in.
vi.mock('@nextcloud/l10n', async (importOriginal) => {
	const fill = (text, vars = {}) => text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? String(vars[k]) : m))
	return {
		// @nextcloud/vue uses the rest (getLanguage, …) to register its own strings.
		...(await importOriginal()),
		translate: (app, text, vars) => fill(text, vars),
		translatePlural: (app, one, many, count, vars) => fill(count === 1 ? one : many, vars).replace('%n', String(count)),
		// Numbers and money format the same on every machine.
		getCanonicalLocale: () => 'en-US',
	}
})

vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => `/index.php${path}`,
}))
