<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Service\McpAuthException;
use OCA\AIquila\Service\McpHttpException;
use OCA\AIquila\Service\McpRpcException;
use OCA\AIquila\Service\McpServerState;
use OCA\AIquila\Service\McpTransportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;

class McpServerStateTest extends TestCase {
    /** @return iterable<string, array{0: \Throwable, 1: string, 2: bool}> the third says whether a failed tool call counts */
    public static function errors(): iterable {
        $transport = static fn (string $kind) => new McpTransportException($kind, new TransportException('x'));
        yield 'refused' => [$transport(McpTransportException::REFUSED), 'not_running', true];
        yield 'dns' => [$transport(McpTransportException::DNS), 'unreachable', true];
        yield 'tls' => [$transport(McpTransportException::TLS), 'unreachable', true];
        yield 'timeout' => [$transport(McpTransportException::OTHER), 'unreachable', false];
        yield 'token endpoint does not answer' => [new \RuntimeException('refresh failed', 0, new TransportException('x')), 'unreachable', false];
        yield 'grant ended' => [new McpAuthException('x'), 'auth_required', true];
        yield 'HTTP 401' => [new McpHttpException(401, ''), 'auth_required', true];
        yield 'HTTP 401 with a JSON-RPC body' => [McpRpcException::fromError(['code' => -32001, 'message' => 'x'], 401), 'auth_required', true];
        yield 'HTTP 502' => [new McpHttpException(502, ''), 'not_running', true];
        yield 'HTTP 503' => [new McpHttpException(503, ''), 'not_running', true];
        yield 'HTTP 504, also from a slow tool' => [new McpHttpException(504, ''), 'not_running', false];
        yield 'Traefik without a route' => [new McpHttpException(404, "404 page not found\n"), 'not_running', true];
        yield 'another 404' => [new McpHttpException(404, 'Cannot POST /mpc'), 'degraded', false];
        yield 'HTTP 503 with a JSON-RPC body' => [McpRpcException::fromError(['code' => -32603, 'message' => 'x'], 503), 'degraded', false];
        yield 'HTTP 403' => [new McpHttpException(403, ''), 'degraded', false];
        yield 'HTTP 500' => [new McpHttpException(500, ''), 'degraded', false];
        yield 'JSON-RPC error' => [McpRpcException::fromError(['code' => -32603, 'message' => 'x']), 'degraded', false];
        yield 'invalid reply' => [new \RuntimeException('Invalid JSON in MCP response'), 'degraded', false];
        yield 'wrapped later page' => [new \RuntimeException('page 2', 0, new McpHttpException(502, '')), 'not_running', true];
    }

    #[DataProvider('errors')]
    public function testMapsAFailureToAState(\Throwable $error, string $state, bool $serverFailure): void {
        $this->assertSame($state, McpServerState::fromError($error));
        $this->assertSame($serverFailure, McpServerState::isServerFailure($error));
    }

    public function testTheOverallStateIsTheMostSevere(): void {
        $this->assertSame('not_configured', McpServerState::worst([]));
        $this->assertSame('ok', McpServerState::worst(['ok', 'ok']));
        $this->assertSame('degraded', McpServerState::worst(['ok', 'degraded']));
        $this->assertSame('auth_required', McpServerState::worst(['auth_required', 'degraded']));
        $this->assertSame('not_running', McpServerState::worst(['ok', 'not_running', 'auth_required']));
        $this->assertSame('unreachable', McpServerState::worst(['unreachable', 'not_running']));
        $this->assertSame('degraded', McpServerState::worst(['ok', 'from a later version']));
    }

    public function testTheStartMovesOnlyWhenTheStateChanges(): void {
        $server = new McpServer();
        McpServerState::apply($server, 'unreachable', 'first', 100);
        McpServerState::apply($server, 'unreachable', 'second', 400);
        $this->assertSame([100, 400, 'second'], [$server->getStatusSince(), $server->getLastCheckedAt(), $server->getLastError()]);

        McpServerState::apply($server, 'ok', null, 700);
        $this->assertSame([700, 700, null], [$server->getStatusSince(), $server->getLastCheckedAt(), $server->getLastError()]);
    }

    public function testAnErrorPageIsStoredShortAndAsValidText(): void {
        $server = new McpServer();
        McpServerState::apply($server, 'degraded', "\xff" . str_repeat('ä', 5000), 1);
        $this->assertSame(1000, mb_strlen((string)$server->getLastError(), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string)$server->getLastError(), 'UTF-8'));
    }
}
