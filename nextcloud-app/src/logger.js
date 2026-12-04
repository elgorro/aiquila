// SPDX-License-Identifier: AGPL-3.0-or-later

import { getLoggerBuilder } from '@nextcloud/logger'

/** App logger: honours the server's log level and tags entries with the app id. */
export default getLoggerBuilder()
	.setApp('aiquila')
	.detectUser()
	.build()
