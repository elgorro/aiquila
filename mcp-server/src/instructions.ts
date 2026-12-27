// SPDX-License-Identifier: MIT

/**
 * The `instructions` of the `server/discover` result (MCP 2026-07-28,
 * Discovery › DiscoverResult) and of the `initialize` result: guidance for the
 * model on using the server, for what the tool descriptions cannot say one by
 * one. Clients may put it in the context of every conversation, so keep it short.
 *
 * It is a constant on purpose. Both results are served without a token under
 * MCP_LAZY_AUTH, and `server/discover` is cached as `public` (cache-hints.ts),
 * so it must say nothing about the instance, its configuration or its users.
 *
 * docs/dev/mcp-server-architecture.md shows the text: update it there too.
 */
export const SERVER_INSTRUCTIONS = [
  "AIquila gives access to a Nextcloud account: files and the account's Nextcloud apps. Every tool acts as that account, with its permissions.",
  "- File paths start at the account's Nextcloud root, e.g. /Documents/report.pdf.",
  '- To find something when you do not know which app holds it, start with unified_search, then use the tools of that app.',
  '- Before working with relative dates such as "tomorrow", call get_local_time. It returns the server\'s clock and time zone, which may differ from the user\'s.',
  '- Tools are listed only for apps enabled for the account, and an administrator can limit them further. If a tool is missing, say that the feature is not available here.',
  '- Tools that delete, overwrite, send or share act at once: the server asks for no confirmation and cannot undo them. Be sure the user wants the action first.',
].join('\n');
