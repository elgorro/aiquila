<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\SetupCheck;

use OCA\AIquila\Service\McpHealthService;
use OCA\AIquila\Service\McpServerState;
use OCA\AIquila\SetupCheck\McpServerReachable;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class McpServerReachableTest extends TestCase {
    /** @param array<string, string>|\Throwable $states state by server name */
    private function checkWith(array|\Throwable $states): SetupResult {
        $health = $this->createStub(McpHealthService::class);
        if ($states instanceof \Throwable) {
            $health->method('overview')->willThrowException($states);
        } else {
            $health->method('overview')->willReturn([
                'state' => McpServerState::worst(array_values($states)),
                'servers' => array_map(static fn (string $name, string $state): array => ['name' => $name, 'state' => $state], array_keys($states), $states),
            ]);
        }
        $l10n = $this->createStub(IL10N::class);
        $l10n->method('t')->willReturnCallback(fn (string $text, array $params = []) => $params ? vsprintf($text, $params) : $text);
        return (new McpServerReachable($health, $l10n, $this->createStub(LoggerInterface::class)))->run();
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string}> */
    public static function severities(): iterable {
        yield 'not configured' => [[], 'info'];
        yield 'ok' => [['A' => 'ok'], 'success'];
        yield 'degraded' => [['A' => 'degraded'], 'warning'];
        yield 'auth required' => [['A' => 'auth_required'], 'warning'];
        yield 'not running' => [['A' => 'not_running'], 'error'];
        yield 'unreachable' => [['A' => 'unreachable'], 'error'];
    }

    #[DataProvider('severities')]
    public function testSeverityAndDocsLink(array $states, string $severity): void {
        $result = $this->checkWith($states);
        $this->assertSame($severity, $result->getSeverity());
        $this->assertSame($severity === 'success' ? null : McpServerState::DOCS_URL, $result->getLinkToDoc());
    }

    public function testNamesOnlyTheServersThatNeedAttention(): void {
        $result = $this->checkWith(['Files' => 'ok', 'Mail' => 'auth_required', 'Wiki' => 'not_running']);
        $this->assertSame('error', $result->getSeverity());
        $this->assertSame(
            'Mail: sign-in or a new token is needed. Wiki: the host answers, but the MCP server is not running.',
            $result->getDescription(),
        );
    }

    public function testAFailureDoesNotLeakItsMessage(): void {
        $result = $this->checkWith(new \RuntimeException('https://mcp.internal.example'));
        $this->assertSame('error', $result->getSeverity());
        $this->assertStringNotContainsString('internal.example', (string)$result->getDescription());
    }
}
