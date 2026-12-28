<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Command;

use OCA\AIquila\Command\McpAddCommand;
use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ aiquila:mcp:add: register an MCP server.
 */
class McpAddCommandTest extends TestCase {
    private const SERVER = ['--name' => 'Test', '--url' => 'https://mcp.example/mcp'];

    private ?McpServer $saved = null;

    private function tester(): CommandTester {
        $mapper = $this->createStub(McpServerMapper::class);
        $mapper->method('insert')->willReturnCallback(function (McpServer $server): McpServer {
            $server->setId(7);
            return $this->saved = $server;
        });
        return new CommandTester(new McpAddCommand($mapper));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function authTypes(): array {
        return [
            'default' => [[], 'none'],
            'none' => [['--auth' => 'none'], 'none'],
            'bearer' => [['--auth' => 'bearer', '--token' => 'secret'], 'bearer'],
            'oauth2' => [['--auth' => 'oauth2'], 'oauth2'],
            'oauth, the former name' => [['--auth' => 'oauth'], 'oauth2'],
        ];
    }

    /** @param array<string, string> $options */
    #[DataProvider('authTypes')]
    public function testSavesAnAuthTypeTheAppKnows(array $options, string $expected): void {
        $tester = $this->tester();

        $this->assertSame(0, $tester->execute(self::SERVER + $options));

        $this->assertNotNull($this->saved);
        $this->assertSame($expected, $this->saved->getAuthType());
        $this->assertSame('Test', $this->saved->getDisplayName());
        $this->assertSame('https://mcp.example/mcp', $this->saved->getUrl());
        $this->assertTrue($this->saved->getIsEnabled());
        $this->assertStringContainsString('id=7', $tester->getDisplay());
        // Only an OAuth server needs the browser afterwards.
        $this->assertSame($expected === 'oauth2', str_contains($tester->getDisplay(), 'Authenticate'));
    }

    public function testIgnoresATokenForAnOauthServer(): void {
        $this->assertSame(0, $this->tester()->execute(self::SERVER + ['--auth' => 'oauth2', '--token' => 'secret']));
        $this->assertNull($this->saved?->getAuthToken());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function invalid(): array {
        return [
            'no name' => [['--url' => 'https://mcp.example/mcp'], '--name and --url are required'],
            'no url' => [['--name' => 'Test'], '--name and --url are required'],
            'unknown auth type' => [self::SERVER + ['--auth' => 'basic'], 'none, bearer, oauth2'],
            'bearer without a token' => [self::SERVER + ['--auth' => 'bearer'], '--token is required'],
        ];
    }

    /** @param array<string, string> $options */
    #[DataProvider('invalid')]
    public function testRejectsInvalidOptions(array $options, string $message): void {
        $tester = $this->tester();
        $this->assertSame(1, $tester->execute($options));
        $this->assertStringContainsString($message, $tester->getDisplay());
        $this->assertNull($this->saved);
    }
}
