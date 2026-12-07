// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Settings of the E2E suite, shared by the Playwright config, the global
 * setup and the specs. Defaults match docker/installation/; every value can
 * be overridden from the environment.
 */

import { execFileSync } from 'node:child_process'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

export const E2E_DIR = dirname(fileURLToPath(import.meta.url))
/** Sign-in states and the config backup. Git-ignored. */
export const STATE_DIR = join(E2E_DIR, '.state')
export const CONFIG_BACKUP = join(STATE_DIR, 'config-backup.json')
export const USER_STATE = join(STATE_DIR, 'user.json')
export const ADMIN_STATE = join(STATE_DIR, 'admin.json')

export const BASE_URL = process.env.E2E_BASE_URL || 'http://localhost:8080'
export const NC_CONTAINER = process.env.E2E_NC_CONTAINER || 'aiquila-nextcloud'

export const USER = process.env.E2E_USER || 'e2euser'
export const USER_PASSWORD = process.env.E2E_USER_PASSWORD || 'E2e-User-Passw0rd!'
/** Created by the setup, in the admin group. */
export const ADMIN = process.env.E2E_ADMIN_USER || 'e2eadmin'
export const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD || 'E2e-Admin-Passw0rd!'

/** Where Nextcloud reaches the mock model (docker/mock-llm/, profile e2e). */
export const MOCK_URL = process.env.E2E_MOCK_URL || 'http://mock-llm:8000'
export const MOCK_MODEL = 'e2e-mock'
/** What the mock answers, one word every 250 ms (docker-compose.yml). */
export const MOCK_REPLY = 'alpha bravo charlie delta echo foxtrot golf hotel india juliett'

/**
 * Runs a command in the Nextcloud container as www-data and returns stdout,
 * or null when it fails.
 *
 * @param {string[]} args the command and its arguments
 */
export function ncExec(args) {
	try {
		return execFileSync('docker', ['exec', '-u', 'www-data', NC_CONTAINER, ...args], {
			encoding: 'utf8',
			stdio: ['ignore', 'pipe', 'ignore'],
		}).trim()
	} catch {
		return null
	}
}

/**
 * Runs occ in the Nextcloud container as www-data and returns stdout.
 *
 * @param {string[]} args occ arguments
 * @param {{ env?: Record<string, string>, allowFail?: boolean }} options extra
 *   environment for the container; allowFail returns null instead of throwing
 */
export function occ(args, { env = {}, allowFail = false } = {}) {
	const envArgs = Object.keys(env).flatMap((k) => ['-e', k])
	try {
		return execFileSync('docker', ['exec', ...envArgs, '-u', 'www-data', NC_CONTAINER, 'php', 'occ', ...args], {
			encoding: 'utf8',
			env: { ...process.env, ...env },
			stdio: ['ignore', 'pipe', 'pipe'],
		}).trim()
	} catch (err) {
		if (allowFail) {
			return null
		}
		throw new Error(`occ ${args.join(' ')} failed: ${err.stderr || err.message}`, { cause: err })
	}
}

/** Basic-auth headers for the app's API, as the E2E user. */
export function userApiHeaders() {
	return {
		Authorization: 'Basic ' + Buffer.from(`${USER}:${USER_PASSWORD}`).toString('base64'),
		'OCS-APIRequest': 'true',
		'Content-Type': 'application/json',
		Accept: 'application/json',
	}
}
