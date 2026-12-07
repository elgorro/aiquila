// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Puts back the app config global-setup.js replaced, then drops the backup.
 * The E2E user and its data stay, for looking at after a failed run; the
 * next run resets them.
 */

import { existsSync, readFileSync, rmSync } from 'node:fs'
import { CONFIG_BACKUP, occ } from './env.js'

export default async function globalTeardown() {
	if (process.env.E2E_KEEP_CONFIG === '1' || !existsSync(CONFIG_BACKUP)) {
		return
	}
	const backup = JSON.parse(readFileSync(CONFIG_BACKUP, 'utf8'))
	for (const [key, value] of Object.entries(backup)) {
		if (value === null) {
			occ(['config:app:delete', 'aiquila', key])
		} else {
			occ(['config:app:set', 'aiquila', key, `--value=${value}`])
		}
	}
	rmSync(CONFIG_BACKUP)
}
