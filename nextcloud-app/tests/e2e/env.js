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

/**
 * For a Nextcloud on another machine (the UAT server): a command that runs a
 * shell command line on its Docker host, such as `ssh -i KEY root@HOST`. The
 * suite appends its docker command as one quoted argument. Split on spaces,
 * so a key path with a space does not work. Unset: docker runs locally.
 */
export const EXEC = (process.env.E2E_EXEC || '').trim().split(/\s+/).filter(Boolean)

/** The defaults are in this repository, so they are refused on a remote server. */
export const DEFAULT_USER_PASSWORD = 'E2e-User-Passw0rd!'
export const DEFAULT_ADMIN_PASSWORD = 'E2e-Admin-Passw0rd!'

export const USER = process.env.E2E_USER || 'e2euser'
export const USER_PASSWORD = process.env.E2E_USER_PASSWORD || DEFAULT_USER_PASSWORD
/** Created by the setup, in the admin group. */
export const ADMIN = process.env.E2E_ADMIN_USER || 'e2eadmin'
export const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD || DEFAULT_ADMIN_PASSWORD

/** True when BASE_URL is not this machine. */
export const REMOTE = !['localhost', '127.0.0.1', '[::1]'].includes(new URL(BASE_URL).hostname)

/** Quotes a value for a POSIX shell. */
function shellQuote(value) {
	return "'" + String(value).replaceAll("'", "'\\''") + "'"
}

/**
 * Runs docker with args and returns stdout. env is handed to the container
 * with `-e NAME` and never put on a command line: locally through docker's
 * environment, through E2E_EXEC on stdin into the remote shell.
 *
 * @param {string[]} args docker arguments after `exec`'s options
 * @param {Record<string, string>} env variables for the container
 * @param {'ignore'|'pipe'} stderr where stderr goes
 */
function dockerExec(args, env, stderr) {
	const names = Object.keys(env)
	const dockerArgs = ['exec', ...names.flatMap((k) => ['-e', k]), ...args]
	if (EXEC.length === 0) {
		return execFileSync('docker', dockerArgs, {
			encoding: 'utf8',
			env: { ...process.env, ...env },
			stdio: ['ignore', 'pipe', stderr],
		}).trim()
	}
	for (const k of names) {
		if (/[\r\n]/.test(env[k])) {
			throw new Error(`E2E: ${k} holds a line break`)
		}
	}
	const script = names.map((k) => `IFS= read -r ${k} && export ${k}`)
		.concat(['exec docker ' + dockerArgs.map(shellQuote).join(' ') + ' </dev/null'])
		.join('\n')
	return execFileSync(EXEC[0], [...EXEC.slice(1), script], {
		encoding: 'utf8',
		input: names.map((k) => env[k] + '\n').join(''),
		stdio: ['pipe', 'pipe', stderr],
	}).trim()
}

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
		return dockerExec(['-u', 'www-data', NC_CONTAINER, ...args], {}, 'ignore')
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
	try {
		return dockerExec(['-u', 'www-data', NC_CONTAINER, 'php', 'occ', ...args], env, 'pipe')
	} catch (err) {
		if (allowFail) {
			return null
		}
		throw new Error(`occ ${args.join(' ')} failed: ${err.stderr || err.message}`, { cause: err })
	}
}

/** Basic-auth headers for the app's API, as the E2E user unless told otherwise. */
export function userApiHeaders(user = USER, password = USER_PASSWORD) {
	return {
		Authorization: 'Basic ' + Buffer.from(`${user}:${password}`).toString('base64'),
		'OCS-APIRequest': 'true',
		'Content-Type': 'application/json',
		Accept: 'application/json',
	}
}
