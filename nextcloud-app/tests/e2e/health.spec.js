// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request, test } from '@playwright/test'
import { ADMIN, ADMIN_PASSWORD, BASE_URL, ncExec, occ, userApiHeaders } from './env.js'
import { api } from './helpers.js'

// No session: request contexts inherit the config's, and its cookie would win
// over the account in the Authorization header.
test.use({ storageState: { cookies: [], origins: [] } })

/** The app's check series on /metrics, read from inside the container: only loopback is allowed. */
function scrape() {
	const metrics = ncExec(['curl', '-s', '-H', `Host: ${new URL(BASE_URL).host}`, 'http://127.0.0.1/metrics'])
	return Object.fromEntries([...(metrics ?? '').matchAll(/^nextcloud_aiquila_check_status\{check="(\w+)"\} (\d)$/gm)]
		.map(([, check, value]) => [check, value]))
}

test.describe('health checks', () => {
	test('the endpoint reports each check to an admin only', async () => {
		const { healthy, checks } = await api('GET', '/admin/health', undefined, userApiHeaders(ADMIN, ADMIN_PASSWORD))
		const status = Object.fromEntries(checks.map((c) => [c.id, c.status]))
		// The mock model is the default provider for the run.
		expect(status).toMatchObject({
			provider_configured: 'success',
			provider_reachable: 'success',
			php_extensions: 'success',
			task_providers: 'success',
			task_types: 'success',
		})
		expect(healthy).toBe(checks.every((c) => ['success', 'info'].includes(c.status)))

		await expect(api('GET', '/admin/health')).rejects.toThrow('HTTP 403')
		const anonymous = await request.newContext({ baseURL: BASE_URL, extraHTTPHeaders: { 'OCS-APIRequest': 'true', Accept: 'application/json' } })
		expect((await anonymous.get('/apps/aiquila/api/admin/health')).status()).toBe(401)
		await anonymous.dispose()
	})

	test('/metrics has the checks once the background job ran', async () => {
		// The first scrape switches the job on.
		scrape()
		const jobs = JSON.parse(occ(['background-job:list', '--class=OCA\\AIquila\\BackgroundJob\\HealthCheckJob', '--output=json']))
		expect(jobs).toHaveLength(1)
		occ(['background-job:execute', '--force-execute', String(jobs[0].id)])

		expect(scrape()).toMatchObject({ provider_configured: '1', provider_reachable: '1', task_types: '1' })
	})
})
