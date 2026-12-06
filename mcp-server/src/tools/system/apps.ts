// SPDX-License-Identifier: MIT

import { z } from 'zod';
import { fetchOCS } from '../../client/ocs.js';
import { executeOCC, formatOptInOccError } from '../../client/aiquila.js';

/**
 * Nextcloud App Management Tools
 * Provides app management via OCS Provisioning API
 */

/**
 * List all installed apps with their status
 */
export const listAppsTool = {
  name: 'list_apps',
  title: 'List Apps',
  annotations: {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'List all installed Nextcloud apps with their enabled/disabled status. Requires admin privileges',
  inputSchema: z.object({
    filter: z
      .enum(['all', 'enabled', 'disabled'])
      .optional()
      .describe('Filter apps by status: "all", "enabled", or "disabled" (default: all)'),
  }),
  handler: async (args: { filter?: string }) => {
    try {
      const queryParams: Record<string, string> = {};
      if (args.filter === 'enabled') {
        queryParams.filter = 'enabled';
      } else if (args.filter === 'disabled') {
        queryParams.filter = 'disabled';
      }

      const result = await fetchOCS<{ apps: string[] }>('/ocs/v2.php/cloud/apps', { queryParams });

      const apps = result.ocs.data.apps;
      const filterLabel = args.filter && args.filter !== 'all' ? ` (${args.filter})` : '';

      return {
        content: [
          {
            type: 'text' as const,
            text: `Nextcloud apps${filterLabel}:\n${apps.join('\n')}`,
          },
        ],
      };
    } catch (error) {
      return {
        content: [
          {
            type: 'text' as const,
            text: `Error listing apps: ${error instanceof Error ? error.message : String(error)}`,
          },
        ],
        isError: true,
      };
    }
  },
};

/**
 * Get detailed information about a specific app
 */
export const getAppInfoTool = {
  name: 'get_app_info',
  title: 'Get App Info',
  annotations: {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description: 'Get detailed information about a specific Nextcloud app. Requires admin privileges',
  inputSchema: z.object({
    appId: z.string().describe('The app ID (e.g., "tasks", "deck", "photos")'),
  }),
  handler: async (args: { appId: string }) => {
    try {
      const result = await fetchOCS<Record<string, unknown>>(
        `/ocs/v2.php/cloud/apps/${encodeURIComponent(args.appId)}`
      );

      return {
        content: [
          {
            type: 'text' as const,
            text: JSON.stringify(result.ocs.data, null, 2),
          },
        ],
      };
    } catch (error) {
      return {
        content: [
          {
            type: 'text' as const,
            text: `Error getting app info for "${args.appId}": ${error instanceof Error ? error.message : String(error)}`,
          },
        ],
        isError: true,
      };
    }
  },
};

/**
 * Enable a disabled app
 */
export const enableAppTool = {
  name: 'enable_app',
  title: 'Enable App',
  annotations: {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description: 'Enable a disabled Nextcloud app. Requires admin privileges',
  inputSchema: z.object({
    appId: z.string().describe('The app ID to enable (e.g., "tasks", "deck", "photos")'),
  }),
  handler: async (args: { appId: string }) => {
    try {
      await fetchOCS(`/ocs/v2.php/cloud/apps/${encodeURIComponent(args.appId)}`, {
        method: 'POST',
      });

      return {
        content: [
          {
            type: 'text' as const,
            text: `App "${args.appId}" has been enabled successfully.`,
          },
        ],
      };
    } catch (error) {
      return {
        content: [
          {
            type: 'text' as const,
            text: `Error enabling app "${args.appId}": ${error instanceof Error ? error.message : String(error)}`,
          },
        ],
        isError: true,
      };
    }
  },
};

/**
 * Disable an app
 */
export const disableAppTool = {
  name: 'disable_app',
  title: 'Disable App',
  annotations: {
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'Disable an enabled Nextcloud app (preserves data but removes functionality). Requires admin privileges',
  inputSchema: z.object({
    appId: z.string().describe('The app ID to disable (e.g., "tasks", "deck", "photos")'),
  }),
  handler: async (args: { appId: string }) => {
    try {
      await fetchOCS(`/ocs/v2.php/cloud/apps/${encodeURIComponent(args.appId)}`, {
        method: 'DELETE',
      });

      return {
        content: [
          {
            type: 'text' as const,
            text: `App "${args.appId}" has been disabled successfully. Data is preserved and the app can be re-enabled.`,
          },
        ],
      };
    } catch (error) {
      return {
        content: [
          {
            type: 'text' as const,
            text: `Error disabling app "${args.appId}": ${error instanceof Error ? error.message : String(error)}`,
          },
        ],
        isError: true,
      };
    }
  },
};

/**
 * Install a Nextcloud app from the App Store
 */
export const installAppTool = {
  name: 'install_app',
  title: 'Install App',
  annotations: {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: false,
    openWorldHint: true,
  },
  description:
    'Install a Nextcloud app from the App Store via occ app:install. Requires admin privileges, and off unless the AIquila app\'s occ_allowlist includes "app:install *"',
  inputSchema: z.object({
    appId: z.string().describe('App ID to install (e.g. "tasks", "calendar", "mail")'),
    keepDisabled: z.boolean().optional().describe('Install but keep the app disabled'),
  }),
  handler: async (args: { appId: string; keepDisabled?: boolean }) => {
    const occArgs = [args.appId];
    if (args.keepDisabled) occArgs.push('--keep-disabled');
    let result;
    try {
      result = await executeOCC('app:install', occArgs, 300);
    } catch (error) {
      return {
        content: [
          {
            type: 'text' as const,
            text: formatOptInOccError(error, 'install_app', 'app:install *'),
          },
        ],
        isError: true,
      };
    }
    if (!result.success) {
      const errText = result.stderr || result.stdout || 'Unknown error';
      return { content: [{ type: 'text' as const, text: errText }], isError: true };
    }
    return { content: [{ type: 'text' as const, text: result.stdout || 'App installed.' }] };
  },
};

/**
 * Remove a Nextcloud app via occ app:remove
 */
export const uninstallAppTool = {
  name: 'uninstall_app',
  title: 'Uninstall App',
  annotations: {
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'Remove a Nextcloud app via occ app:remove. Requires admin privileges, and off unless the AIquila app\'s occ_allowlist includes "app:remove *"',
  inputSchema: z.object({
    appId: z.string().describe('App ID to remove (e.g. "tasks")'),
    keepData: z.boolean().optional().describe('Keep app data after removal'),
  }),
  handler: async (args: { appId: string; keepData?: boolean }) => {
    const occArgs = [args.appId];
    if (args.keepData) occArgs.push('--keep-data');
    let result;
    try {
      result = await executeOCC('app:remove', occArgs, 120);
    } catch (error) {
      return {
        content: [
          {
            type: 'text' as const,
            text: formatOptInOccError(error, 'uninstall_app', 'app:remove *'),
          },
        ],
        isError: true,
      };
    }
    if (!result.success) {
      const errText = result.stderr || result.stdout || 'Unknown error';
      return { content: [{ type: 'text' as const, text: errText }], isError: true };
    }
    return { content: [{ type: 'text' as const, text: result.stdout || 'App removed.' }] };
  },
};

/**
 * Export all App Management tools
 */
export const appsTools = [
  listAppsTool,
  getAppInfoTool,
  enableAppTool,
  disableAppTool,
  installAppTool,
  uninstallAppTool,
];
