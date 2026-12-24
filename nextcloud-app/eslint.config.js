/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { recommendedJavascript } from '@nextcloud/eslint-config'

export default [
	{
		ignores: ['js/**', 'coverage/**', 'vendor/**', 'css/**', 'openapi*.json', 'composer.*', 'tests/stubs/**'],
	},
	...recommendedJavascript,
	{
		rules: {
			// App code, not a library: JSDoc where it explains something, not on every function.
			'jsdoc/require-jsdoc': 'off',
			'jsdoc/require-param': 'off',
			'jsdoc/require-param-description': 'off',
			'jsdoc/require-param-type': 'off',
		},
	},
]
