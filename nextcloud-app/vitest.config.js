// SPDX-License-Identifier: AGPL-3.0-or-later

import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

// Component tests for the Vue frontend. Separate from vite.config.js so the
// build's entry points and chunking don't apply here.
export default defineConfig({
	plugins: [vue()],
	define: {
		appName: JSON.stringify('aiquila'),
		appVersion: JSON.stringify('test'),
	},
	test: {
		environment: 'happy-dom',
		include: ['src/**/*.test.js'],
		setupFiles: ['src/__tests__/setup.js'],
		restoreMocks: true,
		// These import their own CSS, which only Vite's transform handles.
		server: { deps: { inline: [/@nextcloud\/(vue|dialogs)/] } },
		// A ratchet, not a target. Policy: docs/dev/ci-cd.md#coverage.
		coverage: {
			provider: 'v8',
			include: ['src/**/*.{js,vue}'],
			exclude: ['src/__tests__/**'],
			reporter: ['text-summary', 'lcov', 'json-summary'],
			reportsDirectory: 'coverage',
			thresholds: {
				statements: 33.4,
			},
		},
	},
})
