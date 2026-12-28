<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\McpClientService;
use OCA\AIquila\Service\McpEndpointGuard;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * McpClientService with the HTTP client it creates itself, against a web
 * server on loopback (GHSA-cjj7-w487-x4fq).
 *
 * MockHttpClient follows no redirect and resolves no name, so a test that uses
 * it can pass on code that lets an MCP server steer Nextcloud into its own
 * network. Here the assertions are on the requests that reached the server.
 *
 * One server plays both sides. The guard tells hosts apart by name, so
 * `localhost` in the configured URL and `127.0.0.1` in a redirect are two
 * hosts to it, and the second one is internal.
 */
class McpClientHttpTest extends TestCase {
    /** @var resource|null */
    private static $process = null;
    private static int $port;
    private static string $log;
    private static string $output;

    public static function setUpBeforeClass(): void {
        self::$log = (string)tempnam(sys_get_temp_dir(), 'mcp-log');
        self::$output = (string)tempnam(sys_get_temp_dir(), 'mcp-out');
        // Port 0: the system picks a free one, so parallel runs do not collide.
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', dirname(__DIR__) . '/fixtures/mcp-server/router.php'],
            [['file', '/dev/null', 'r'], ['file', self::$output, 'w'], ['file', self::$output, 'a']],
            $pipes,
            null,
            ['MCP_TEST_LOG' => self::$log] + getenv(),
        );
        self::assertIsResource($process);
        self::$process = $process;

        // The server prints its address once it listens.
        $deadline = microtime(true) + 10;
        while (!preg_match('#\(http://127\.0\.0\.1:([1-9]\d*)\) started#', (string)file_get_contents(self::$output), $m)) {
            if (microtime(true) > $deadline || !proc_get_status($process)['running']) {
                self::fail('The test web server did not start: ' . file_get_contents(self::$output));
            }
            usleep(10_000);
        }
        self::$port = (int)$m[1];
    }

    public static function tearDownAfterClass(): void {
        if (self::$process !== null) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
        @unlink(self::$log);
        @unlink(self::$output);
    }

    protected function setUp(): void {
        file_put_contents(self::$log, '');
    }

    private static function url(string $host, string $path, array $query = []): string {
        return 'http://' . $host . ':' . self::$port . $path . ($query === [] ? '' : '?' . http_build_query($query));
    }

    /** @return list<array{method: string, path: string, host: string, authorization: ?string, body: string}> */
    private static function requests(string $path): array {
        $requests = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file(self::$log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
        );
        return array_values(array_filter($requests, static fn (array $r): bool => $r['path'] === $path));
    }

    /** @param array<string, list<string>>|null $dns Answers for the guard's lookups; null for real ones */
    private function service(?array $dns = null): McpClientService {
        $config = $this->createStub(IConfig::class);
        $config->method('getSystemValueBool')->willReturn(false);
        $guard = $dns === null ? new McpEndpointGuard($config) : new class($config, $dns) extends McpEndpointGuard {
            /** @param array<string, list<string>> $dns */
            public function __construct(IConfig $config, private array $dns) {
                parent::__construct($config);
            }

            protected function resolve(string $host): array {
                return $this->dns[$host] ?? [];
            }
        };
        $credentials = $this->createStub(CredentialService::class);
        $credentials->method('decryptToken')->willReturnArgument(0);
        $appManager = $this->createStub(IAppManager::class);
        $appManager->method('getAppVersion')->willReturn('0.0.0');

        return new McpClientService(
            $this->createStub(McpServerMapper::class),
            $this->createStub(LoggerInterface::class),
            $credentials,
            $this->createStub(IURLGenerator::class),
            $this->createStub(ILockingProvider::class),
            $appManager,
            $guard,
            $this->createStub(McpServerCheckMapper::class),
        );
    }

    private function server(string $url): McpServer {
        $server = new McpServer();
        $server->setId(1);
        $server->setDisplayName('Test');
        $server->setUrl($url);
        $server->setAuthType('bearer');
        $server->setAuthToken('secret');
        return $server;
    }

    /** @return iterable<string, array{0: int}> */
    public static function redirectProvider(): iterable {
        yield '307' => [307];
        yield '302, which would become a GET' => [302];
    }

    #[DataProvider('redirectProvider')]
    public function testARedirectToAnInternalAddressSendsNothingThere(int $status): void {
        $server = $this->server(self::url('localhost', '/redirect', [
            'status' => $status,
            'to' => self::url('127.0.0.1', '/internal'),
        ]));

        $error = null;
        try {
            $this->service()->listTools($server);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        $this->assertSame([], self::requests('/internal'), 'no request may reach the internal address');
        $this->assertNotEmpty(self::requests('/redirect'), 'the MCP server itself was asked');
        $this->assertStringContainsString(
            $status === 307 ? 'non-public address' : 'redirects to another address',
            (string)$error,
        );
    }

    /** The unauthenticated request that starts OAuth discovery is vetted too. */
    #[DataProvider('redirectProvider')]
    public function testTheDiscoveryProbeSendsNothingToAnInternalAddress(int $status): void {
        $server = $this->server(self::url('localhost', '/redirect', [
            'status' => $status,
            'to' => self::url('127.0.0.1', '/internal'),
        ]));

        try {
            $this->service()->discoverOAuth($server);
            $this->fail('expected discovery to find no metadata');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No valid authorization server metadata', $e->getMessage());
        }

        $this->assertSame([], self::requests('/internal'), 'no request may reach the internal address');
        $this->assertNotEmpty(self::requests('/redirect'), 'the MCP server itself was asked');
    }

    public function testA307OnTheSameServerKeepsMethodBodyAndCredentials(): void {
        $server = $this->server(self::url('localhost', '/redirect', ['status' => 307, 'to' => '/mcp']));

        $tools = $this->service()->listTools($server);

        $this->assertSame(['ping'], array_column($tools, 'name'));
        $sent = self::requests('/redirect');
        $arrived = self::requests('/mcp');
        $this->assertSame(
            ['server/discover', 'tools/list'],
            array_map(static fn (array $r): ?string => json_decode($r['body'], true)['method'] ?? null, $arrived),
        );
        $this->assertSame(['POST', 'POST'], array_column($arrived, 'method'));
        $this->assertSame(array_column($sent, 'body'), array_column($arrived, 'body'));
        $this->assertSame(['Bearer secret', 'Bearer secret'], array_column($arrived, 'authorization'));
    }

    /**
     * The guard's lookup of `localhost` gives a public address, and the name
     * leads to loopback when it is looked up again (DNS rebinding). Pinning to
     * the checked address stops that only for the name that was pinned:
     * `localhost.` is another name to the HTTP client.
     */
    public function testAHostWithATrailingDotIsRefusedBeforeConnecting(): void {
        $server = $this->server(self::url('127.0.0.1', '/challenge', ['metadata' => self::url('localhost.', '/internal')]));

        try {
            $this->service(['localhost' => ['93.184.215.14']])->discoverOAuth($server);
            $this->fail('expected discovery to find no metadata');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No valid authorization server metadata', $e->getMessage());
        }

        $this->assertNotEmpty(self::requests('/challenge'), 'the MCP server itself was asked');
        $this->assertSame([], self::requests('/internal'), 'no request may reach the internal address');
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function stateProvider(): iterable {
        yield 'tools' => ['/mcp', 'ok'];
        yield 'no tools' => ['/empty', 'degraded'];
        yield 'token refused' => ['/status?code=401', 'auth_required'];
        yield 'proxy without its server' => ['/status?code=502', 'not_running'];
        yield 'Traefik without a route' => ['/status?code=404&body=404+page+not+found%0A', 'not_running'];
        yield 'wrong path' => ['/nowhere', 'degraded'];
        yield 'server error' => ['/status?code=500&body=oops', 'degraded'];
    }

    #[DataProvider('stateProvider')]
    public function testAProbeRecordsTheState(string $path, string $state): void {
        $server = $this->server(self::url('127.0.0.1', $path));
        $this->service()->probe($server);
        $this->assertSame($state, $server->getLastStatus(), (string)$server->getLastError());
        $this->assertSame($state === 'ok', $server->getLastError() === null);
    }

    /** curl words this like a missing route; see McpClientService::transportFailure(). */
    public function testAClosedPortMeansNotRunning(): void {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string)stream_socket_get_name($socket, false);
        fclose($socket);

        $server = $this->server('http://' . $address . '/mcp');
        $this->service()->probe($server);
        $this->assertSame('not_running', $server->getLastStatus(), (string)$server->getLastError());
    }

    /** RFC 6761 §6.4: names under .invalid never resolve. */
    public function testAnUnknownHostMeansUnreachable(): void {
        $server = $this->server('http://mcp.invalid/mcp');
        $this->service()->probe($server);
        $this->assertSame('unreachable', $server->getLastStatus(), (string)$server->getLastError());
    }
}
