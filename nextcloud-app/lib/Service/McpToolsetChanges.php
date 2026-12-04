<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/**
 * Offer an MCP server that appears mid-conversation on the native connector
 * path without rebuilding the conversation's cache.
 *
 * Every server in `mcp_servers` is referenced by exactly one `mcp_toolset`.
 * Those toolsets go in `tools`, which renders first in the prompt, so
 * declaring another one changes the prefix of the whole conversation. With
 * `mcp-client-2026-09-15` and `inline-tools-2026-09-15`, the toolsets a
 * conversation was first sent stay as they are, and a server enabled later
 * is listed in `mcp_servers` and offered by a `tool_addition` block that
 * carries its `mcp_toolset` by value, in a `role: "system"` message after the
 * user's turn. The conversation keeps that message (see ConversationController),
 * so later turns replay it in place, as with ToolChanges.
 *
 * A server that goes away cannot be withdrawn the same way: its toolset still
 * names it, so it would have to stay in `mcp_servers`, and the reference a
 * `tool_removal` takes for a whole toolset is not documented. The state starts
 * over instead, and that one request misses the cache.
 *
 * The state shares the conversation's `tool_state` column with ToolChanges.
 * `kind` tells them apart: each decoder refuses the other's state, so a
 * conversation that moves between the native connector and the local loop
 * starts over.
 *
 * @see https://platform.claude.com/docs/en/agents-and-tools/mcp-connector
 * @see https://platform.claude.com/docs/en/build-with-claude/mid-conversation-system-messages
 *
 * @psalm-type McpToolsetState = array{kind: 'mcp_toolsets', declared: list<string>, available: list<string>}
 */
final class McpToolsetChanges {
    public const KIND = 'mcp_toolsets';

    /**
     * Plan one turn: the toolsets to send as `tools`, the change blocks to
     * append, and the state to keep for the next turn.
     *
     * @param McpToolsetState|null $state the conversation's state, null when it has none
     * @param list<string> $servers names of the servers in this request's `mcp_servers`
     * @return array{toolsets: list<array{type: string, mcp_server_name: string}>, blocks: list<array<string, mixed>>, state: McpToolsetState, reset: bool}
     */
    public static function plan(?array $state, array $servers): array {
        $servers = array_values(array_unique($servers));
        $fresh = ['kind' => self::KIND, 'declared' => $servers, 'available' => $servers];
        if ($state === null) {
            return ['toolsets' => self::toolsets($servers), 'blocks' => [], 'state' => $fresh, 'reset' => false];
        }
        if (array_diff($state['available'], $servers) !== []) {
            return ['toolsets' => self::toolsets($servers), 'blocks' => [], 'state' => $fresh, 'reset' => true];
        }

        $blocks = [];
        $available = $state['available'];
        foreach (array_diff($servers, $state['available']) as $name) {
            $blocks[] = [
                'type' => 'tool_addition',
                'tool' => ['type' => 'tool_definition', 'definition' => self::toolset($name)],
            ];
            $available[] = $name;
        }

        $next = ['kind' => self::KIND, 'declared' => $state['declared'], 'available' => $available];
        return ['toolsets' => self::toolsets($state['declared']), 'blocks' => $blocks, 'state' => $next, 'reset' => false];
    }

    /**
     * One toolset per server, all of its tools enabled.
     *
     * @param list<string> $servers
     * @return list<array{type: string, mcp_server_name: string}>
     */
    public static function toolsets(array $servers): array {
        return array_map(self::toolset(...), $servers);
    }

    /** @return array{type: string, mcp_server_name: string} */
    private static function toolset(string $server): array {
        return ['type' => 'mcp_toolset', 'mcp_server_name' => $server];
    }

    /** @return McpToolsetState|null */
    public static function decodeState(?string $stored): ?array {
        $decoded = $stored !== null && $stored !== '' ? json_decode($stored, true) : null;
        if (!is_array($decoded) || ($decoded['kind'] ?? null) !== self::KIND
            || !is_array($decoded['declared'] ?? null) || !is_array($decoded['available'] ?? null)) {
            return null;
        }
        /** @var McpToolsetState */
        return [
            'kind' => self::KIND,
            'declared' => array_values(array_map('strval', $decoded['declared'])),
            'available' => array_values(array_map('strval', $decoded['available'])),
        ];
    }

    /** @param McpToolsetState $state */
    public static function encodeState(array $state): string {
        return (string)json_encode($state);
    }
}
