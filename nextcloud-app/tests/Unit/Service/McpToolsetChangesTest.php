<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service;

use OCA\AIquila\Service\McpToolsetChanges;
use OCA\AIquila\Service\ToolChanges;
use PHPUnit\Framework\TestCase;

class McpToolsetChangesTest extends TestCase {
    private static function addition(string $server): array {
        return ['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['type' => 'mcp_toolset', 'mcp_server_name' => $server]]];
    }

    /** Every server in mcp_servers is referenced by exactly one mcp_toolset. */
    public function testAFreshConversationDeclaresOneToolsetPerServer(): void {
        $plan = McpToolsetChanges::plan(null, ['files', 'calendar']);

        $this->assertSame([
            ['type' => 'mcp_toolset', 'mcp_server_name' => 'files'],
            ['type' => 'mcp_toolset', 'mcp_server_name' => 'calendar'],
        ], $plan['toolsets']);
        $this->assertSame([], $plan['blocks']);
        $this->assertFalse($plan['reset']);
    }

    /** A new server keeps `tools` as first sent and is offered by value. */
    public function testANewServerIsAddedByValue(): void {
        $first = McpToolsetChanges::plan(null, ['files']);
        $plan = McpToolsetChanges::plan($first['state'], ['files', 'calendar']);

        $this->assertSame($first['toolsets'], $plan['toolsets']);
        $this->assertSame([self::addition('calendar')], $plan['blocks']);
        $this->assertTrue(ToolChanges::needsInlineTools(['messages' => [['role' => 'system', 'content' => $plan['blocks']]]]));
        $this->assertFalse($plan['reset']);

        $again = McpToolsetChanges::plan($plan['state'], ['files', 'calendar']);
        $this->assertSame([], $again['blocks'], 'offered once');
        $this->assertSame($first['toolsets'], $again['toolsets']);
    }

    /** The order servers come back in does not matter. */
    public function testReorderedServersChangeNothing(): void {
        $first = McpToolsetChanges::plan(null, ['files', 'calendar']);
        $plan = McpToolsetChanges::plan($first['state'], ['calendar', 'files']);

        $this->assertSame($first['toolsets'], $plan['toolsets']);
        $this->assertSame([], $plan['blocks']);
    }

    /** A server that went away, declared first or added later, starts the state over. */
    public function testARemovedServerStartsOver(): void {
        $first = McpToolsetChanges::plan(null, ['files']);
        $added = McpToolsetChanges::plan($first['state'], ['files', 'calendar']);

        foreach ([['calendar'], ['files']] as $servers) {
            $plan = McpToolsetChanges::plan($added['state'], $servers);
            $this->assertTrue($plan['reset']);
            $this->assertSame(McpToolsetChanges::toolsets($servers), $plan['toolsets']);
            $this->assertSame([], $plan['blocks']);
            $this->assertSame($servers, $plan['state']['declared']);
        }
    }

    public function testTheStateRoundTrips(): void {
        $first = McpToolsetChanges::plan(null, ['files']);
        $state = McpToolsetChanges::plan($first['state'], ['files', 'calendar'])['state'];

        $this->assertSame($state, McpToolsetChanges::decodeState(McpToolsetChanges::encodeState($state)));
    }

    /** The two planners share a column; each refuses the other's state. */
    public function testEachPlannerRefusesTheOthersState(): void {
        $native = McpToolsetChanges::encodeState(McpToolsetChanges::plan(null, ['files'])['state']);
        $local = ToolChanges::encodeState(ToolChanges::plan(null, [['name' => 'a', 'description' => 'd', 'input_schema' => ['type' => 'object']]])['state']);

        $this->assertNull(ToolChanges::decodeState($native));
        $this->assertNull(McpToolsetChanges::decodeState($local));
        $this->assertNull(McpToolsetChanges::decodeState(null));
        $this->assertNull(McpToolsetChanges::decodeState('not json'));
    }

    public function testAnAdditionIsDescribedAsText(): void {
        $this->assertSame(
            'The tools of the MCP server calendar are available from here on.',
            ToolChanges::describe(self::addition('calendar')),
        );
    }
}
