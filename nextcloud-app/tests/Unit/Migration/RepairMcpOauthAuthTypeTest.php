<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Migration;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Migration\RepairMcpOauthAuthType;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RepairMcpOauthAuthTypeTest extends TestCase {
    private function server(string $authType, ?string $token = null): McpServer {
        $server = new McpServer();
        $server->setDisplayName($authType);
        $server->setAuthType($authType);
        $server->setAuthToken($token);
        return $server;
    }

    public function testRenamesOauthAndLeavesOtherServersAlone(): void {
        $broken = $this->server('oauth', 'leftover');
        $bearer = $this->server('bearer', 'encrypted');
        $mapper = $this->createMock(McpServerMapper::class);
        $mapper->method('findAll')->willReturn([$this->server('none'), $bearer, $broken, $this->server('oauth2')]);
        $mapper->expects($this->once())->method('update')->with($this->identicalTo($broken))->willReturnArgument(0);

        (new RepairMcpOauthAuthType($mapper, $this->createStub(LoggerInterface::class)))
            ->run($this->createStub(IOutput::class));

        $this->assertSame('oauth2', $broken->getAuthType());
        $this->assertNull($broken->getAuthToken());
        $this->assertSame('encrypted', $bearer->getAuthToken());
    }

    public function testAFailureDoesNotStopTheUpgrade(): void {
        $mapper = $this->createStub(McpServerMapper::class);
        $mapper->method('findAll')->willThrowException(new \RuntimeException('database gone'));
        $output = $this->createMock(IOutput::class);
        $output->expects($this->once())->method('warning')->with($this->stringContains('database gone'));

        (new RepairMcpOauthAuthType($mapper, $this->createStub(LoggerInterface::class)))->run($output);
    }
}
