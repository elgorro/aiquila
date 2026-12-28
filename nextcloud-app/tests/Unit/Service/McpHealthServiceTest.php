<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheck;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Service\McpClientService;
use OCA\AIquila\Service\McpHealthService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

class McpHealthServiceTest extends TestCase {
    private const NOW = 1_800_000_000;

    /** @var list<string> */
    private array $probed = [];

    /** @var array<int, McpServerCheck> */
    private array $checks = [];

    /** @param list<McpServer> $servers */
    private function service(array $servers): McpHealthService {
        $mapper = $this->createStub(McpServerMapper::class);
        $mapper->method('findAllEnabled')->willReturn($servers);
        $client = $this->createStub(McpClientService::class);
        $client->method('probe')->willReturnCallback(function (McpServer $server): void {
            $this->probed[] = $server->getDisplayName();
            $server->setLastStatus('not_running');
        });
        $time = $this->createStub(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $checks = $this->createStub(McpServerCheckMapper::class);
        $checks->method('findAllByServer')->willReturn($this->checks);
        return new McpHealthService($mapper, $checks, $client, $time);
    }

    private function server(string $name, ?string $status, ?int $checkedAt): McpServer {
        $server = new McpServer();
        $server->setDisplayName($name);
        $server->setLastStatus($status);
        $server->setId(crc32($name));
        if ($checkedAt !== null) {
            $this->checks[crc32($name)] = new McpServerCheck();
            $this->checks[crc32($name)]->setLastCheckedAt($checkedAt);
        }
        return $server;
    }

    public function testNoEnabledServerIsAStateOfItsOwn(): void {
        $this->assertSame(['state' => 'not_configured', 'servers' => []], $this->service([])->overview());
    }

    public function testARecentStateIsReportedWithoutAsking(): void {
        $overview = $this->service([
            $this->server('A', 'ok', self::NOW - 300),
            $this->server('B', 'auth_required', self::NOW - McpHealthService::MAX_AGE),
        ])->overview();

        $this->assertSame([], $this->probed);
        $this->assertSame('auth_required', $overview['state']);
        $this->assertSame([['name' => 'A', 'state' => 'ok'], ['name' => 'B', 'state' => 'auth_required']], $overview['servers']);
    }

    public function testAMissingOrOldStateIsMeasuredFirst(): void {
        $overview = $this->service([
            $this->server('new', null, null),
            $this->server('old', 'ok', self::NOW - McpHealthService::MAX_AGE - 1),
            $this->server('recent', 'ok', self::NOW),
        ])->overview();

        $this->assertSame(['new', 'old'], $this->probed);
        $this->assertSame('not_running', $overview['state']);
    }

    public function testRefreshAsksEveryEnabledServer(): void {
        $this->service([$this->server('A', 'ok', self::NOW), $this->server('B', 'ok', self::NOW)])->refresh();
        $this->assertSame(['A', 'B'], $this->probed);
    }
}
