// SPDX-License-Identifier: AGPL-3.0-or-later

import { defineConfig } from '@playwright/test'
import { BASE_URL, USER_STATE } from './tests/e2e/env.js'

// End-to-end tests of the Vue frontend against the running dev stack
// (docker/installation/). See docs/dev/testing.md#frontend-e2e-tests.
export default defineConfig({
	testDir: 'tests/e2e',
	outputDir: 'tests/e2e/.results',
	globalSetup: './tests/e2e/global-setup.js',
	globalTeardown: './tests/e2e/global-teardown.js',
	// One Nextcloud, one E2E user, one app config: tests run one at a time.
	workers: 1,
	fullyParallel: false,
	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	timeout: 60_000,
	expect: { timeout: 15_000 },
	reporter: process.env.CI
		? [['list'], ['html', { outputFolder: 'tests/e2e/.report', open: 'never' }]]
		: [['list'], ['html', { outputFolder: 'tests/e2e/.report', open: 'on-failure' }]],
	use: {
		baseURL: BASE_URL,
		storageState: USER_STATE,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		video: 'retain-on-failure',
	},
	projects: [
		{ name: 'firefox', use: { browserName: 'firefox', viewport: { width: 1440, height: 900 } } },
	],
})
