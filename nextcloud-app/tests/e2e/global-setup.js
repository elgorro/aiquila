// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Prepares the running dev stack for the suite:
 *
 * 1. checks that Nextcloud is up, AIquila is enabled and the mock model answers;
 * 2. points the "local" provider at the mock model, after saving the values it
 *    replaces (global-teardown.js puts them back);
 * 3. creates the E2E user and an E2E admin, or resets them: known password,
 *    English, no first-run wizard; the user without conversations or projects, with the
 *    AIquila widgets on its dashboard;
 * 4. signs both in and saves the sessions.
 */

import { firefox, request } from '@playwright/test'
import { existsSync, mkdirSync, writeFileSync } from 'node:fs'
import {
	ADMIN,
	ADMIN_PASSWORD,
	ADMIN_STATE,
	BASE_URL,
	CONFIG_BACKUP,
	DEFAULT_ADMIN_PASSWORD,
	DEFAULT_USER_PASSWORD,
	MOCK_MODEL,
	MOCK_URL,
	ncExec,
	occ,
	REMOTE,
	STATE_DIR,
	USER,
	USER_PASSWORD,
	USER_STATE,
	userApiHeaders,
} from './env.js'

/** App config the suite overrides for the run, with the value it sets. */
export const OVERRIDES = {
	provider: 'local',
	local_base_url: MOCK_URL,
	model_local: MOCK_MODEL,
	local_auth_mode: 'none',
	// The mock is on the Docker network, a private address.
	local_allow_local_address: 'yes',
}

function fail(message) {
	throw new Error(`E2E setup: ${message}`)
}

async function checkStack() {
	// The setup gives e2eadmin admin rights with this password: on a server
	// others can reach, the public default would be an open admin account.
	if (REMOTE && (USER_PASSWORD === DEFAULT_USER_PASSWORD || ADMIN_PASSWORD === DEFAULT_ADMIN_PASSWORD)) {
		fail(`${BASE_URL} is not local: set E2E_USER_PASSWORD and E2E_ADMIN_PASSWORD (for the UAT server: eval "$(aiquila-hetzner uat credentials)")`)
	}
	const api = await request.newContext()
	try {
		const res = await api.get(`${BASE_URL}/status.php`).catch(() => null)
		if (!res?.ok() || !(await res.json()).installed) {
			fail(`no installed Nextcloud at ${BASE_URL}. Start the dev stack: cd docker/installation && make up`)
		}
	} finally {
		await api.dispose()
	}
	if (occ(['app:list', '--enabled', '--output=json']).indexOf('"aiquila"') === -1) {
		fail('the aiquila app is not enabled in the dev stack')
	}
	// The mock answers inside the Docker network; ask from the Nextcloud container.
	if (ncExec(['curl', '-fsS', '-o', '/dev/null', `${MOCK_URL}/health`]) === null) {
		fail(`the mock model at ${MOCK_URL} does not answer. Start it: cd docker/installation && docker compose --profile e2e up -d mock-llm`)
	}
}

/**
 * Saves the values OVERRIDES replaces, then sets them. A backup left by a run
 * that never reached its teardown is kept: it holds the real values, while the
 * config now holds the mock's.
 */
function overrideConfig() {
	mkdirSync(STATE_DIR, { recursive: true })
	if (!existsSync(CONFIG_BACKUP)) {
		const backup = {}
		for (const key of Object.keys(OVERRIDES)) {
			// null: the key was unset, and teardown deletes it again.
			backup[key] = occ(['config:app:get', 'aiquila', key], { allowFail: true })
		}
		writeFileSync(CONFIG_BACKUP, JSON.stringify(backup, null, 2))
	}
	for (const [key, value] of Object.entries(OVERRIDES)) {
		occ(['config:app:set', 'aiquila', key, `--value=${value}`])
	}
}

/**
 * Creates an account, or resets its password, and makes it English (the
 * specs find elements by their English names) with no first-run wizard.
 */
function ensureAccount(user, password, displayName, groups = []) {
	if (occ(['user:info', user], { allowFail: true }) === null) {
		occ(['user:add', '--password-from-env', '--display-name', displayName, ...groups.flatMap((g) => ['--group', g]), user], { env: { OC_PASS: password } })
	} else {
		occ(['user:resetpassword', '--password-from-env', user], { env: { OC_PASS: password } })
		for (const group of groups) {
			occ(['group:adduser', group, user], { allowFail: true })
		}
	}
	occ(['user:setting', user, 'core', 'lang', 'en'])
	occ(['user:setting', user, 'core', 'locale', 'en_US'])
	// The wizard shows until 'show' holds a version at least the installed one.
	occ(['user:setting', user, 'firstrunwizard', 'show', '99.0.0'])
}

async function resetUser() {
	ensureAccount(USER, USER_PASSWORD, 'E2E User')
	// An account of its own rather than the stack's admin, whose language and
	// settings are the developer's.
	ensureAccount(ADMIN, ADMIN_PASSWORD, 'E2E Admin', ['admin'])
	// The provider the user picked in an earlier run's settings test.
	occ(['user:setting', USER, 'aiquila', 'user_provider', '--delete'], { allowFail: true })
	occ(['user:setting', USER, 'dashboard', 'layout', 'aiquila_usage,aiquila_conversations'])

	const api = await request.newContext({ baseURL: BASE_URL, extraHTTPHeaders: userApiHeaders() })
	try {
		const res = await api.get('/apps/aiquila/api/conversations')
		if (!res.ok()) {
			fail(`listing ${USER}'s conversations: HTTP ${res.status()} ${await res.text()}`)
		}
		for (const conv of await res.json()) {
			await api.delete(`/apps/aiquila/api/conversations/${conv.id}`)
		}
		const projects = await api.get('/apps/aiquila/api/projects')
		for (const project of projects.ok() ? await projects.json() : []) {
			await api.delete(`/apps/aiquila/api/projects/${project.id}`)
		}
	} finally {
		await api.dispose()
	}
}

async function signIn(user, password, statePath) {
	const browser = await firefox.launch()
	try {
		const page = await browser.newPage({ baseURL: BASE_URL })
		await page.goto('/login')
		await page.locator('#user').fill(user)
		await page.locator('#password').fill(password)
		await page.locator('button[type=submit]').click()
		await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 30_000 })
		await page.context().storageState({ path: statePath })
	} finally {
		await browser.close()
	}
}

export default async function globalSetup() {
	await checkStack()
	overrideConfig()
	await resetUser()
	await signIn(USER, USER_PASSWORD, USER_STATE)
	await signIn(ADMIN, ADMIN_PASSWORD, ADMIN_STATE)
}
