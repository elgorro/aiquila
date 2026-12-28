<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheck;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\McpClientService;
use OCA\AIquila\Service\McpSignInException;
use OCA\AIquila\Service\McpEndpointGuard;
use OCP\IConfig;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Psr\Log\LoggerInterface;

/**
 * Endpoint guard with a DNS table instead of real lookups. A host not in the
 * table resolves to a public address, so tests that are not about the guard
 * see it pass everything.
 */
class StubDnsEndpointGuard extends McpEndpointGuard {
    /** @param array<string, list<string>> $dns */
    public function __construct(IConfig $config, public array $dns = []) {
        parent::__construct($config);
    }

    protected function resolve(string $host): array {
        return $this->dns[$host] ?? ['93.184.215.14'];
    }
}

/**
 * Testable subclass that lets us stub HTTP responses.
 */
class TestableMcpClientService extends McpClientService {
    /** @var array Queued responses for jsonRpc calls */
    private array $responses = [];
    private int $callIndex = 0;

    /** Captured calls: [['method' => ..., 'params' => ...], ...] */
    public array $capturedCalls = [];

    public function __construct(McpServerMapper $mapper, LoggerInterface $logger, CredentialService $credentials, IURLGenerator $urlGenerator, ILockingProvider $locking, IAppManager $appManager, McpEndpointGuard $guard, McpServerCheckMapper $checks) {
        parent::__construct($mapper, $logger, $credentials, $urlGenerator, $locking, $appManager, $guard, $checks);
    }

    /** Expose the protected JSON-RPC body builder for assertions. */
    public function exposeRequestBody(string $method, array $params, int $id): array {
        return $this->buildRequestBody($method, $params, $id);
    }

    /**
     * Queue a response for the next jsonRpc call.
     */
    public function queueResponse(array $result): void {
        $this->responses[] = ['result' => $result, 'error' => null];
    }

    /**
     * Queue an exception for the next jsonRpc call.
     */
    public function queueError(\Throwable $error): void {
        $this->responses[] = ['result' => null, 'error' => $error];
    }

    /**
     * Override initialize to skip real HTTP but still track calls.
     */
    public function initialize(McpServer $server): void {
        // consume one response for the initialize call
        $this->consumeResponse('initialize', []);
    }

    /**
     * Override listTools to use queued responses.
     */
    public function listTools(McpServer $server): array {
        $this->initialize($server);
        $result = $this->consumeResponse('tools/list', []);
        return $result['tools'] ?? [];
    }

    /**
     * Override callTool to use queued responses.
     */
    public function callTool(McpServer $server, string $name, array $args, ?array $inputSchema = null): array {
        $this->initialize($server);
        try {
            return $this->consumeResponse('tools/call', ['name' => $name, 'arguments' => $args]);
        } catch (\Throwable $e) {
            return [
                'content' => [
                    ['type' => 'text', 'text' => 'Tool execution error: ' . $e->getMessage()],
                ],
                'isError' => true,
            ];
        }
    }

    private function consumeResponse(string $method, array $params): array {
        $this->capturedCalls[] = ['method' => $method, 'params' => $params];

        if ($this->callIndex >= count($this->responses)) {
            return [];
        }

        $entry = $this->responses[$this->callIndex++];
        if ($entry['error'] !== null) {
            throw $entry['error'];
        }
        return $entry['result'];
    }
}

class McpClientServiceTest extends TestCase {
    /** @var array<int, McpServer> */
    private array $rows = [];
    private McpServerMapper $mapper;
    private LoggerInterface $logger;
    private CredentialService $credentials;
    private IURLGenerator $urlGenerator;
    private ILockingProvider $locking;
    private IAppManager $appManager;
    private StubDnsEndpointGuard $guard;
    private McpServerCheckMapper $checks;
    /** @var list<bool> whether each recorded check changed the state */
    private array $recorded = [];
    /** Nextcloud's allow_local_remote_servers system value. */
    private bool $allowLocalRemoteServers = false;
    private TestableMcpClientService $service;

    /**
     * Canned responses keyed by "METHOD url", answered without being captured.
     *
     * @var array<string, array{0: int, 1: mixed, 2?: array<string, string>}>
     */
    private array $routes = [];

    /** @var list<string> Every request the mock client saw, as "METHOD url". */
    private array $discoveryLog = [];

    /** @var array<string, array<string, mixed>> Options of the last request to each "METHOD url". */
    private array $requestOptions = [];

    /** Base URL the stub URL generator builds Nextcloud links on. */
    private string $ncBase = 'https://nc.example/apps/aiquila';

    protected function setUp(): void {
        $this->checks = $this->createStub(McpServerCheckMapper::class);
        $this->checks->method('record')->willReturnCallback(function (int $id, bool $changed): void {
            $this->recorded[] = $changed;
        });
        $this->checks->method('findByServer')->willReturnCallback(function (int $id): ?McpServerCheck {
            if ($this->recorded === []) {
                return null;
            }
            $check = new McpServerCheck();
            $check->setLastCheckedAt(time());
            return $check;
        });
        $this->mapper = $this->createStub(McpServerMapper::class);
        // The row of each server makeServer() built, as the database holds it.
        $this->rows = [];
        $this->mapper->method('findById')->willReturnCallback(
            fn(int $id) => $this->rows[$id] ?? throw new DoesNotExistException('no row ' . $id)
        );
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->credentials = $this->createStub(CredentialService::class);
        $this->locking = $this->createStub(ILockingProvider::class);
        $this->appManager = $this->createStub(IAppManager::class);
        $this->appManager->method('getAppVersion')->willReturn('9.8.7');
        $config = $this->createStub(IConfig::class);
        $config->method('getSystemValueBool')->willReturnCallback(
            fn(string $key, bool $default = false) => $key === 'allow_local_remote_servers' ? $this->allowLocalRemoteServers : $default
        );
        $this->guard = new StubDnsEndpointGuard($config);

        // Default: encrypt/decrypt pass through for test simplicity
        $this->credentials->method('encryptToken')
            ->willReturnCallback(fn(?string $v) => $v);
        $this->credentials->method('decryptToken')
            ->willReturnCallback(fn(?string $v) => $v);

        $this->urlGenerator = $this->createStub(IURLGenerator::class);
        $this->urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
            fn(string $route, array $params = []) => match ($route) {
                McpClientService::CALLBACK_ROUTE => $this->ncBase . '/api/admin/mcp-servers/' . $params['id'] . '/oauth/callback',
                McpClientService::SHARED_CALLBACK_ROUTE => $this->ncBase . '/api/admin/mcp-servers/oauth/callback',
                McpClientService::CLIENT_METADATA_ROUTE => $this->ncBase . '/oauth/mcp-client',
            }
        );
        $this->urlGenerator->method('getAbsoluteURL')->willReturnCallback(
            fn(string $url) => 'https://nc.example' . $url
        );

        $this->buildService();
    }

    private function buildService(): void {
        $this->service = new TestableMcpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
    }

    private function makeServer(int $id = 1, string $name = 'Test Server', string $url = 'http://localhost:3339/mcp'): McpServer {
        $server = new McpServer();
        // Use reflection to set the ID since it's from the parent Entity class
        $ref = new \ReflectionClass($server);
        $parent = $ref->getParentClass();
        $idProp = $parent->getProperty('id');
        $idProp->setValue($server, $id);

        $server->setDisplayName($name);
        $server->setUrl($url);
        $server->setAuthType('none');
        $server->setIsEnabled(true);
        $server->setCreatedAt(time());
        $server->setUpdatedAt(time());
        $this->rows[$id] = $server;
        return $server;
    }

    /**
     * Regression: an empty `params` used to be sent as `[]`, which json_encodes
     * to a JSON array rather than an object. The MCP SDK rejects that with
     * -32700 "Invalid JSON-RPC message", so tools/list always failed and no MCP
     * tools ever reached the chat.
     */
    public function testParameterlessRequestOmitsParams(): void {
        $body = $this->service->exposeRequestBody('tools/list', [], 42);

        $this->assertArrayNotHasKey('params', $body);
        $this->assertSame('2.0', $body['jsonrpc']);
        $this->assertSame('tools/list', $body['method']);
        $this->assertSame(42, $body['id']);
        $this->assertStringNotContainsString('"params":[]', json_encode($body));
    }

    public function testRequestWithParamsEncodesThemAsAnObject(): void {
        $body = $this->service->exposeRequestBody('tools/call', ['name' => 'list_files', 'arguments' => ['path' => '/']], 7);

        $this->assertSame(['name' => 'list_files', 'arguments' => ['path' => '/']], $body['params']);
        $this->assertStringContainsString('"params":{"name":"list_files"', json_encode($body));
    }

    /**
     * Regression: MCP clients must acknowledge the initialize response before
     * sending requests such as tools/list. The notification must not include a
     * JSON-RPC request ID and must reuse any session ID returned by initialize.
     */
    public function testListToolsCompletesInitializationHandshakeBeforeListingTools(): void {
        $server = $this->makeServer(1, 'Test Server', 'https://mcp.example/mcp');
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);

        $captured = [];
        $responses = [
            new MockResponse(
                json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'result' => ['protocolVersion' => '2025-03-26'],
                ]),
                [
                    'http_code' => 200,
                    'response_headers' => [
                        'content-type' => ['application/json'],
                        'mcp-session-id' => ['session-123'],
                    ],
                ]
            ),
            new MockResponse('', ['http_code' => 202]),
            new MockResponse(
                json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 2,
                    'result' => [
                        'tools' => [
                            ['name' => 'list_files', 'description' => 'List files'],
                        ],
                    ],
                ]),
                [
                    'http_code' => 200,
                    'response_headers' => ['content-type' => ['application/json']],
                ]
            ),
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, &$responses): MockResponse {
            $captured[] = [
                'method' => $method,
                'url' => $url,
                'options' => $options,
            ];
            return array_shift($responses);
        });

        $ref = new \ReflectionProperty(McpClientService::class, 'httpClient');
        $ref->setValue($service, $client);
        $this->onLegacyLeg($service);

        $tools = $service->listTools($server);

        $this->assertCount(1, $tools);
        $this->assertCount(3, $captured);

        $initializeBody = $this->requestBody($captured[0]['options']);
        $this->assertSame('initialize', $initializeBody['method']);
        $this->assertArrayHasKey('id', $initializeBody);

        $initializedBody = $this->requestBody($captured[1]['options']);
        $this->assertSame('notifications/initialized', $initializedBody['method']);
        $this->assertArrayNotHasKey('id', $initializedBody);
        $this->assertSame('session-123', $this->headerValue($captured[1]['options'], 'Mcp-Session-Id'));

        $toolsBody = $this->requestBody($captured[2]['options']);
        $this->assertSame('tools/list', $toolsBody['method']);
        $this->assertArrayHasKey('id', $toolsBody);
        $this->assertSame('session-123', $this->headerValue($captured[2]['options'], 'Mcp-Session-Id'));
    }

    /**
     * Regression: Streamable HTTP servers may answer initialize with an SSE
     * stream. The Mcp-Session-Id on that response must still be captured and
     * sent on every subsequent request.
     */
    public function testSessionIdFromSseInitializeResponseIsReused(): void {
        $server = $this->makeServer(1, 'Test Server', 'https://mcp.example/mcp');
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);

        $captured = [];
        $results = [
            ['protocolVersion' => '2025-03-26'],
            null,
            ['tools' => [['name' => 'list_files']]],
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, &$results): MockResponse {
            $captured[] = $options;
            $result = array_shift($results);
            if ($result === null) {
                return new MockResponse('', ['http_code' => 202]);
            }
            $headers = ['content-type' => ['text/event-stream']];
            if (count($captured) === 1) {
                $headers['mcp-session-id'] = ['sse-session-456'];
            }
            return new MockResponse(
                "event: message\ndata: " . json_encode([
                    'jsonrpc' => '2.0',
                    'id' => $this->requestBody($options)['id'],
                    'result' => $result,
                ]) . "\n\n",
                ['http_code' => 200, 'response_headers' => $headers]
            );
        });

        $ref = new \ReflectionProperty(McpClientService::class, 'httpClient');
        $ref->setValue($service, $client);
        $this->onLegacyLeg($service);

        $tools = $service->listTools($server);

        $this->assertCount(1, $tools);
        $this->assertCount(3, $captured);
        $this->assertNull($this->headerValue($captured[0], 'Mcp-Session-Id'));
        $this->assertSame('notifications/initialized', $this->requestBody($captured[1])['method']);
        $this->assertSame('sse-session-456', $this->headerValue($captured[1], 'Mcp-Session-Id'));
        $this->assertSame('tools/list', $this->requestBody($captured[2])['method']);
        $this->assertSame('sse-session-456', $this->headerValue($captured[2], 'Mcp-Session-Id'));
    }

    /**
     * A JSON-answering fake server: initialize, the initialized notification,
     * then each tools/list request is answered by $page with its params.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $page params => JSON-RPC response members
     * @param list<array<string, mixed>> $listParams collects each tools/list request's params
     */
    private function pagingService(\Closure $page, array &$listParams): McpClientService {
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($page, &$listParams): MockResponse {
            $body = $this->requestBody($options);
            if (!isset($body['id'])) {
                return new MockResponse('', ['http_code' => 202]);
            }
            $members = $body['method'] === 'initialize'
                ? ['result' => ['protocolVersion' => '2025-06-18']]
                : $page($listParams[] = $body['params'] ?? []);
            return new MockResponse(
                json_encode(['jsonrpc' => '2.0', 'id' => $body['id']] + $members),
                ['http_code' => 200, 'response_headers' => ['content-type' => ['application/json']]]
            );
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);
        return $service;
    }

    /** MCP Pagination: nextCursor is followed until absent, an empty string included. */
    public function testListToolsReadsEveryPage(): void {
        $params = [];
        $service = $this->pagingService(fn (array $p): array => ['result' => match ($p['cursor'] ?? null) {
            null => ['tools' => [['name' => 'a']], 'nextCursor' => 'opaque=='],
            'opaque==' => ['tools' => [['name' => 'b']], 'nextCursor' => ''],
            '' => ['tools' => [['name' => 'c']]],
        }], $params);

        $tools = $service->listTools($this->makeServer());

        $this->assertSame(['a', 'b', 'c'], array_column($tools, 'name'));
        $this->assertSame([[], ['cursor' => 'opaque=='], ['cursor' => '']], $params);
    }

    public function testAnInvalidCursorOnALaterPageFailsTheList(): void {
        $params = [];
        $service = $this->pagingService(fn (array $p): array => isset($p['cursor'])
            ? ['error' => ['code' => -32602, 'message' => 'Invalid cursor']]
            : ['result' => ['tools' => [['name' => 'a']], 'nextCursor' => 'x']], $params);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIs('tools/list page 2: JSON-RPC error -32602: Invalid cursor');
        $service->listTools($this->makeServer());
    }

    public function testAServerThatKeepsPagingIsCutOff(): void {
        $params = [];
        $n = 0;
        $service = $this->pagingService(function () use (&$n): array {
            return ['result' => ['tools' => [], 'nextCursor' => 'c' . ++$n]];
        }, $params);

        try {
            $service->listTools($this->makeServer());
            $this->fail('expected the list to fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('more than ' . McpClientService::MAX_TOOL_PAGES . ' pages', $e->getMessage());
        }
        $this->assertCount(McpClientService::MAX_TOOL_PAGES, $params);

        $looping = $this->pagingService(fn (): array => ['result' => ['tools' => [], 'nextCursor' => 'same']], $params);
        $this->expectExceptionMessageIsOrContains('the same cursor twice');
        $looping->listTools($this->makeServer());
    }

    public function testTestConnectionSuccess(): void {
        $server = $this->makeServer();

        // Queue: initialize + tools/list
        $this->service->queueResponse([]); // initialize
        $this->service->queueResponse([
            'tools' => [
                ['name' => 'list_files', 'description' => 'List files'],
                ['name' => 'read_file', 'description' => 'Read a file'],
            ],
        ]);

        $this->mapper->method('update')->willReturn($server);

        $result = $this->service->testConnection($server);
        $this->assertTrue($result['success']);
        $this->assertEquals(2, $result['tool_count']);
        $this->assertStringContainsString('2 tools', $result['message']);
    }

    public function testTestConnectionFailure(): void {
        $server = $this->makeServer();

        // Queue: initialize ok, tools/list throws
        $this->service->queueResponse([]); // initialize
        $this->service->queueError(new \RuntimeException('Connection refused'));

        $this->mapper->method('update')->willReturn($server);

        $result = $this->service->testConnection($server);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Connection refused', $result['message']);
    }

    public function testGetAllToolsFromMultipleServers(): void {
        $server1 = $this->makeServer(1, 'Server A');
        $server2 = $this->makeServer(2, 'Server B');

        $this->mapper->method('findAllEnabled')->willReturn([$server1, $server2]);
        $this->mapper->method('update')->willReturnArgument(0);

        // Server A: initialize + tools/list
        $this->service->queueResponse([]); // init A
        $this->service->queueResponse([
            'tools' => [
                ['name' => 'list_files', 'description' => 'List files', 'inputSchema' => ['type' => 'object']],
            ],
        ]);
        // Server B: initialize + tools/list
        $this->service->queueResponse([]); // init B
        $this->service->queueResponse([
            'tools' => [
                ['name' => 'create_note', 'description' => 'Create a note', 'inputSchema' => ['type' => 'object']],
            ],
        ]);

        $result = $this->service->getAllTools();

        $this->assertCount(2, $result['tools']);
        $this->assertEquals('list_files', $result['tools'][0]['name']);
        $this->assertEquals('create_note', $result['tools'][1]['name']);

        // Verify mapping
        $this->assertEquals(1, $result['mapping']['list_files']['serverId']);
        $this->assertEquals(2, $result['mapping']['create_note']['serverId']);
    }

    public function testGetAllToolsHandlesServerFailure(): void {
        $server1 = $this->makeServer(1, 'Good Server');
        $server2 = $this->makeServer(2, 'Bad Server');

        $this->mapper->method('findAllEnabled')->willReturn([$server1, $server2]);
        $this->mapper->method('update')->willReturnArgument(0);

        // Server 1 succeeds
        $this->service->queueResponse([]);
        $this->service->queueResponse([
            'tools' => [['name' => 'list_files', 'description' => 'List files']],
        ]);
        // Server 2 fails on initialize
        $this->service->queueError(new \RuntimeException('Unreachable'));

        $result = $this->service->getAllTools();

        // Only tools from server 1
        $this->assertCount(1, $result['tools']);
        $this->assertEquals('list_files', $result['tools'][0]['name']);
    }

    public function testExecuteToolResolvesMapping(): void {
        $this->mapper = $this->createMock(McpServerMapper::class);
        $this->buildService();

        $server = $this->makeServer(1, 'Test');

        $this->mapper->expects($this->once())->method('findById')->with(1)->willReturn($server);

        // Queue: initialize + tools/call
        $this->service->queueResponse([]);
        $this->service->queueResponse([
            'content' => [['type' => 'text', 'text' => 'file1.txt\nfile2.txt']],
        ]);

        $mapping = [
            'list_files' => ['serverId' => 1, 'originalName' => 'list_files'],
        ];

        $result = $this->service->executeTool('list_files', ['path' => '/'], $mapping);
        $this->assertArrayHasKey('content', $result);
        $this->assertFalse($result['isError'] ?? false);
    }

    /**
     * What json_decode(..., true) makes of an MCP tools/list reply whose
     * schemas hold empty objects: `{}` arrives as `[]`. getAllTools() must
     * hand providers the objects back, or `"properties": []` reaches them and
     * a validating gateway rejects the whole request.
     */
    public function testGetAllToolsKeepsEmptySchemaObjectsAsObjects(): void {
        $server = $this->makeServer(1, 'Browser');

        $this->mapper->method('findAllEnabled')->willReturn([$server]);
        $this->mapper->method('update')->willReturnArgument(0);

        $decoded = json_decode('{"tools":['
            . '{"name":"browser_close","inputSchema":{"type":"object","properties":{},"additionalProperties":false}},'
            . '{"name":"scrape","inputSchema":{"type":"object","properties":{"url":{"type":"string"},"headers":{"type":"object","additionalProperties":{}}},"required":["url"]}},'
            . '{"name":"bare","inputSchema":{}},'
            . '{"name":"missing"}'
            . ']}', true);
        $this->service->queueResponse([]);
        $this->service->queueResponse($decoded);

        $result = $this->service->getAllTools();

        $this->assertSame(
            '[{"type":"object","properties":{},"additionalProperties":false},'
            . '{"type":"object","properties":{"url":{"type":"string"},"headers":{"type":"object","additionalProperties":{}}},"required":["url"]},'
            . '{"type":"object","properties":{}},'
            . '{"type":"object","properties":{}}]',
            json_encode(array_column($result['tools'], 'input_schema'))
        );
        // The mapping carries the same schema, for executeTool() to conform arguments to.
        $this->assertSame(
            json_encode($result['tools'][1]['input_schema']),
            json_encode($result['mapping']['scrape']['inputSchema'] ?? null)
        );
    }

    /**
     * MCP CallToolRequest `params.arguments` is an object. An argument-less
     * call (the model sent `{}`, decoded to `[]`) must go out as `{}`: the
     * TypeScript SDK rejects `[]` with "expected record, received array".
     */
    public function testCallToolSendsEmptyArgumentsAsAnObject(): void {
        $bodies = [];
        $service = $this->liveService([['content' => [['type' => 'text', 'text' => '12:00']]]], $bodies);

        $result = $service->callTool($this->makeServer(1, 'Test', 'https://mcp.example/mcp'), 'get_local_time', []);

        $this->assertFalse($result['isError'] ?? false);
        $this->assertCount(3, $bodies);
        $this->assertStringContainsString('"params":{"name":"get_local_time","arguments":{}}', $bodies[2]);
    }

    /**
     * Nested objects lose their shape the same way. executeTool() conforms the
     * arguments to the tool's input schema from the mapping: `[]` becomes `{}`
     * where the schema wants an object, and stays `[]` where it wants an array.
     */
    public function testExecuteToolRestoresNestedObjectsFromTheInputSchema(): void {
        $this->mapper = $this->createStub(McpServerMapper::class);
        $this->mapper->method('findById')->willReturn($this->makeServer(1, 'Test', 'https://mcp.example/mcp'));
        $bodies = [];
        $service = $this->liveService([['content' => []]], $bodies);

        $mapping = [
            'search' => [
                'serverId' => 1,
                'originalName' => 'search',
                'inputSchema' => json_decode('{"type":"object","properties":{'
                    . '"filters":{"type":"object","additionalProperties":{"type":"object"}},'
                    . '"tags":{"type":"array","items":{"type":"string"}},'
                    . '"options":{"$ref":"#/$defs/options"}},'
                    . '"$defs":{"options":{"type":["object","null"]}}}', true),
            ],
        ];
        $args = json_decode('{"filters":{"owner":{}},"tags":[],"options":{}}', true);

        $service->executeTool('search', $args, $mapping);

        $this->assertStringContainsString(
            '"arguments":{"filters":{"owner":{}},"tags":[],"options":{}}',
            $bodies[2] ?? ''
        );
    }

    /**
     * A mapping without a schema still sends a top-level object.
     */
    public function testExecuteToolWithoutSchemaStillSendsAnObject(): void {
        $this->mapper = $this->createStub(McpServerMapper::class);
        $this->mapper->method('findById')->willReturn($this->makeServer(1, 'Test', 'https://mcp.example/mcp'));
        $bodies = [];
        $service = $this->liveService([['content' => []]], $bodies);

        $service->executeTool('status', [], ['status' => ['serverId' => 1, 'originalName' => 'system_status']]);

        $this->assertStringContainsString('"params":{"name":"system_status","arguments":{}}', $bodies[2] ?? '');
    }

    public function testExecuteToolUnknownTool(): void {
        $result = $this->service->executeTool('unknown_tool', [], []);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('Unknown tool', $result['content'][0]['text']);
    }

    public function testGetAllToolsReturnsEmptyWhenNoServers(): void {
        $this->mapper->method('findAllEnabled')->willReturn([]);

        $result = $this->service->getAllTools();

        $this->assertEmpty($result['tools']);
        $this->assertEmpty($result['mapping']);
    }

    public function testInitiateOAuthGeneratesPkceAndReturnsUrl(): void {
        $server = $this->oauthServer([]);
        $server->setOauthClientId('existing-client-id');

        $url = $this->service->initiateOAuth($server);

        $this->assertStringStartsWith('https://cloud.example/authorize?', $url);
        $this->assertStringContainsString('client_id=existing-client-id', $url);
        $this->assertStringContainsString('code_challenge_method=S256', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertNotNull($server->getOauthCodeVerifier());
        $this->assertNotNull($server->getOauthState());
    }

    /** The browser navigates to this URL, so a javascript: one would run as the admin. */
    public function testInitiateOAuthRefusesANonHttpAuthorizationEndpoint(): void {
        $server = $this->oauthServer(['authorization_endpoint' => 'javascript:alert(1)//']);
        $server->setOauthClientId('existing-client-id');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('not an http(s) URL');
        $this->service->initiateOAuth($server);
    }

    public function testCompleteOAuthStoresTokens(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthClientId('test-client');
        $server->setOauthCodeVerifier('test-verifier');
        $server->setOauthState('test-state');
        $server->setOauthMetadata(json_encode([
            'token_endpoint' => 'http://localhost:3339/token',
        ]));

        $this->mapper->method('update')->willReturnArgument(0);

        // Verify state mismatch throws
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('state mismatch');
        $this->service->completeOAuth($server, 'auth-code', 'wrong-state');
    }

    public function testCompleteOAuthRejectsInvalidState(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthState('correct-state');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('state mismatch');
        $this->service->completeOAuth($server, 'code', 'wrong-state');
    }

    public function testIsTokenExpired(): void {
        $server = $this->makeServer();

        // No expiry set — should be expired
        $this->assertTrue($this->service->isTokenExpired($server));

        // Set expiry in the past
        $server->setOauthTokenExpiresAt(time() - 100);
        $this->assertTrue($this->service->isTokenExpired($server));

        // Set expiry within 60s buffer
        $server->setOauthTokenExpiresAt(time() + 30);
        $this->assertTrue($this->service->isTokenExpired($server));

        // Set expiry well in the future
        $server->setOauthTokenExpiresAt(time() + 3600);
        $this->assertFalse($this->service->isTokenExpired($server));
    }

    /**
     * Regression (#457): MCP servers may gate RFC 7591 dynamic client
     * registration behind an initial access token, answering 401 without an
     * `Authorization` header. The registration token configured on the server
     * entry has to be sent, or "Authorize" never reaches the consent screen.
     */
    public function testRegisterOAuthClientSendsRegistrationTokenWhenSet(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthMetadata(json_encode(['registration_endpoint' => 'https://mcp.example/register']));
        $server->setOauthRegistrationToken('reg-secret');

        $captured = [];
        $this->injectHttpClient($captured);

        $clientId = $this->service->registerOAuthClient($server, 'https://nc.example/callback');

        $this->assertSame('generated-client', $clientId);
        $this->assertSame(['Authorization' => 'Bearer reg-secret'], $captured[0]['headers'] ?? null);
    }

    public function testRegisterOAuthClientOmitsHeaderWhenNoRegistrationToken(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthMetadata(json_encode(['registration_endpoint' => 'https://mcp.example/register']));

        $captured = [];
        $this->injectHttpClient($captured);

        $this->service->registerOAuthClient($server, 'https://nc.example/callback');

        $this->assertSame([], $captured[0]['headers']);
    }

    public function testRegisterOAuthClientExplainsGatedRegistration(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthMetadata(json_encode(['registration_endpoint' => 'https://mcp.example/register']));

        $captured = [];
        $this->injectHttpClient($captured, 401);

        $this->expectException(McpSignInException::class);
        $this->expectExceptionMessageMatches('/requires a registration token/');
        $this->service->registerOAuthClient($server, 'https://nc.example/callback');
    }

    /**
     * Swap the service's own HttpClient for a mock and record the request
     * options each call was made with.
     *
     * @param array<int, array<string, mixed>> $captured
     */
    private function injectHttpClient(array &$captured, int $status = 200): void {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $status) {
            $captured[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $this->authHeader($options),
            ];
            return new MockResponse(
                json_encode(['client_id' => 'generated-client']),
                ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]
            );
        });

        $ref = new \ReflectionProperty(McpClientService::class, 'httpClient');
        $ref->setValue($this->service, $client);
    }

    /**
     * The real service on a mock MCP server: it answers initialize, accepts
     * the initialized notification, then returns $results in order. Each
     * request body is recorded as the exact bytes sent, since decoding them
     * would hide the `{}` / `[]` difference under test.
     *
     * @param list<array<string, mixed>> $results
     * @param list<string> $bodies
     */
    private function liveService(array $results, array &$bodies): McpClientService {
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        array_unshift($results, ['protocolVersion' => '2025-03-26'], null);

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$bodies, &$results): MockResponse {
            $raw = $options['body'] ?? '';
            $bodies[] = is_string($raw) ? $raw : (string)json_encode($options['json'] ?? null);
            $result = array_shift($results);
            if ($result === null) {
                return new MockResponse('', ['http_code' => 202]);
            }
            return new MockResponse(
                (string)json_encode(['jsonrpc' => '2.0', 'id' => $this->requestBody($options)['id'], 'result' => $result]),
                ['http_code' => 200, 'response_headers' => ['content-type' => ['application/json']]]
            );
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);
        return $service;
    }

    /**
     * Put servers 1–20 on the legacy (handshake) leg, as if server/discover
     * had already failed, for tests about that leg alone. The probe itself
     * is covered by the 2026-07-28 tests.
     */
    private function onLegacyLeg(McpClientService $service): void {
        (new \ReflectionProperty(McpClientService::class, 'eras'))->setValue(
            $service,
            array_fill(1, 20, McpClientService::ERA_LEGACY),
        );
    }

    /**
     * Decode a JSON request body from the MockHttpClient options.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function requestBody(array $options): array {
        if (isset($options['json']) && is_array($options['json'])) {
            return $options['json'];
        }

        $body = $options['body'] ?? null;
        if (is_array($body)) {
            return $body;
        }

        $decoded = is_string($body) ? json_decode($body, true) : null;
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /**
     * Read a request header from either associative or "Name: value" form.
     *
     * @param array<string, mixed> $options
     */
    private function headerValue(array $options, string $name): ?string {
        foreach ($options['headers'] ?? [] as $key => $value) {
            if (!is_int($key) && strcasecmp((string)$key, $name) === 0) {
                return is_array($value) ? ($value[0] ?? null) : (string)$value;
            }

            $line = is_int($key) ? (string)$value : '';
            $prefix = $name . ':';
            if ($line !== '' && strncasecmp($line, $prefix, strlen($prefix)) === 0) {
                return trim(substr($line, strlen($prefix)));
            }
        }

        return null;
    }

    /**
     * MockHttpClient normalises headers into `$options['headers']` as a list of
     * "Name: value" strings, so pull the Authorization one back out in the shape
     * the caller passed it.
     *
     * @return array<string, string>
     */
    private function authHeader(array $options): array {
        foreach ($options['headers'] ?? [] as $key => $value) {
            $line = is_int($key) ? $value : $key . ': ' . (is_array($value) ? ($value[0] ?? '') : $value);
            if (stripos($line, 'authorization:') === 0) {
                return ['Authorization' => trim(substr($line, strlen('authorization:')))];
            }
        }
        return [];
    }

    // --- Client registration without DCR (MCP 2026-07-28 "Client Registration") ---

    /**
     * Route every request through $handler and record method, URL, form/JSON
     * body and Authorization header.
     *
     * @param array<int, array<string, mixed>> $captured
     * @param callable(string, string): array<string, mixed> $handler (method, url) → JSON body
     */
    private function injectResponder(array &$captured, callable $handler): void {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $handler) {
            $this->discoveryLog[] = $method . ' ' . $url;
            $this->requestOptions[$method . ' ' . $url] = $options;
            if (isset($this->routes[$method . ' ' . $url])) {
                return $this->routeResponse($this->routes[$method . ' ' . $url]);
            }
            if ($method === 'GET' && str_contains($url, '/.well-known/')) {
                return new MockResponse('not found', ['http_code' => 404]);
            }
            $body = $options['body'] ?? '';
            $parsed = [];
            if (is_string($body) && $body !== '') {
                $json = json_decode($body, true);
                if (is_array($json)) {
                    $parsed = $json;
                } else {
                    parse_str($body, $parsed);
                }
            }
            $captured[] = [
                'method' => $method,
                'url' => $url,
                'body' => $parsed,
                'authorization' => $this->headerValue($options, 'Authorization'),
            ];
            return new MockResponse(
                (string)json_encode($handler($method, $url)),
                ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]
            );
        });

        $ref = new \ReflectionProperty(McpClientService::class, 'httpClient');
        $ref->setValue($this->service, $client);
    }

    /**
     * An OAuth server entry whose authorization server metadata is both cached
     * and served by discovery: the probe gets a bare 401, the path-based
     * protected resource metadata names the issuer, and the issuer's RFC 8414
     * well-known URI returns the metadata.
     *
     * @param array<string, mixed> $metadata
     */
    private function oauthServer(array $metadata): McpServer {
        $server = $this->makeServer(7, 'Cloud', 'https://cloud.example/apps/mcp/mcp');
        $server->setAuthType('oauth2');
        $metadata += [
            'issuer' => 'https://cloud.example',
            'authorization_endpoint' => 'https://cloud.example/authorize',
            'token_endpoint' => 'https://cloud.example/token',
        ];
        $server->setOauthMetadata((string)json_encode($metadata));
        $this->mapper->method('update')->willReturnArgument(0);

        $issuer = (string)$metadata['issuer'];
        $this->routes = [
            'POST https://cloud.example/apps/mcp/mcp' => [401, ''],
            'GET https://cloud.example/.well-known/oauth-protected-resource/apps/mcp/mcp' => [200, [
                'resource' => 'https://cloud.example/apps/mcp/mcp',
                'authorization_servers' => [$issuer],
            ]],
            'GET ' . rtrim($issuer, '/') . '/.well-known/oauth-authorization-server' => [200, $metadata],
        ];
        $unused = [];
        $this->injectResponder($unused, fn() => []);
        return $server;
    }

    /** @param array{0: int, 1: mixed, 2?: array<string, string>} $route */
    private function routeResponse(array $route): MockResponse {
        $headers = ['content-type' => 'application/json'];
        foreach ($route[2] ?? [] as $name => $value) {
            $headers[strtolower($name)] = $value;
        }
        return new MockResponse(
            is_string($route[1]) ? $route[1] : (string)json_encode($route[1]),
            ['http_code' => $route[0], 'response_headers' => $headers]
        );
    }

    /** @return array<string, string> */
    private function authorizeQuery(string $url): array {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        return $query;
    }

    public function testPreRegisteredClientComesFirst(): void {
        $server = $this->oauthServer([
            'client_id_metadata_document_supported' => true,
            'registration_endpoint' => 'https://cloud.example/register',
        ]);
        $server->setOauthStaticClientId('admin-registered');

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'should-not-register']);

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertSame([], $captured, 'no registration request');
        $this->assertSame('admin-registered', $query['client_id']);
        $this->assertSame($this->ncBase . '/api/admin/mcp-servers/oauth/callback', $query['redirect_uri']);
        $this->assertSame('admin-registered', $server->getOauthClientId());
        $this->assertSame('https://cloud.example', $server->getOauthClientIssuer());
    }

    /**
     * "Authorization Server Binding": pre-registered credentials from another
     * issuer SHOULD be surfaced as an error, not used.
     */
    public function testPreRegisteredClientFromAnotherIssuerIsRefused(): void {
        $server = $this->oauthServer(['issuer' => 'https://other-as.example']);
        $server->setOauthStaticClientId('admin-registered');
        $server->setOauthClientId('admin-registered');
        $server->setOauthClientIssuer('https://cloud.example');

        $this->expectException(McpSignInException::class);
        $this->expectExceptionMessageMatches('/registered with https:\/\/cloud\.example.*https:\/\/other-as\.example/');
        $this->service->initiateOAuth($server);
    }

    public function testClientMetadataDocumentIsPreferredOverRegistration(): void {
        $server = $this->oauthServer([
            'client_id_metadata_document_supported' => true,
            'token_endpoint_auth_methods_supported' => ['none'],
            'registration_endpoint' => 'https://cloud.example/register',
        ]);

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'should-not-register']);

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertSame([], $captured);
        $this->assertSame($this->ncBase . '/oauth/mcp-client', $query['client_id']);
        $this->assertSame($this->ncBase . '/api/admin/mcp-servers/oauth/callback', $query['redirect_uri']);
        $this->assertNull($server->getOauthClientIssuer(), 'a metadata document URL is portable');
    }

    /** draft-ietf-oauth-client-id-metadata-document §3: the client_id must be https. */
    public function testClientMetadataDocumentNeedsHttps(): void {
        $this->ncBase = 'http://nc.local/apps/aiquila';
        $server = $this->oauthServer([
            'client_id_metadata_document_supported' => true,
            'registration_endpoint' => 'https://cloud.example/register',
        ]);

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'registered']);

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertSame('https://cloud.example/register', $captured[0]['url']);
        $this->assertSame('registered', $query['client_id']);
        $this->assertSame('http://nc.local/apps/aiquila/api/admin/mcp-servers/7/oauth/callback', $query['redirect_uri']);
    }

    public function testClientMetadataDocumentNeedsPublicClientSupport(): void {
        $server = $this->oauthServer([
            'client_id_metadata_document_supported' => true,
            'token_endpoint_auth_methods_supported' => ['private_key_jwt'],
            'registration_endpoint' => 'https://cloud.example/register',
        ]);

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'registered']);

        $this->service->initiateOAuth($server);

        $this->assertSame('registered', $server->getOauthClientId());
    }

    public function testRegistrationSendsApplicationType(): void {
        $server = $this->oauthServer(['registration_endpoint' => 'https://cloud.example/register']);
        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'registered']);

        $this->service->registerOAuthClient($server, 'https://nc.example/callback');
        $this->service->registerOAuthClient($server, 'http://localhost:8080/callback');

        $this->assertSame('web', $captured[0]['body']['application_type']);
        $this->assertSame('native', $captured[1]['body']['application_type']);
        $this->assertSame('https://cloud.example', $server->getOauthClientIssuer());
    }

    public function testNoRegistrationPathExplainsWhatToConfigure(): void {
        $server = $this->oauthServer([]);

        $this->expectException(McpSignInException::class);
        $this->expectExceptionMessageMatches('/neither Client ID Metadata Documents nor dynamic client registration.*client ID/');
        $this->service->initiateOAuth($server);
    }

    /** "Authorization Server Binding": MUST NOT reuse a registration from another issuer. */
    public function testRegisteredClientIsNotReusedWithAnotherIssuer(): void {
        $server = $this->oauthServer([
            'issuer' => 'https://new-as.example',
            'registration_endpoint' => 'https://new-as.example/register',
        ]);
        $server->setOauthClientId('old-client');
        $server->setOauthClientIssuer('https://cloud.example');

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'new-client']);

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertCount(1, $captured);
        $this->assertSame('new-client', $query['client_id']);
        $this->assertSame('https://new-as.example', $server->getOauthClientIssuer());
    }

    public function testRegisteredClientIsReusedWithTheSameIssuer(): void {
        $server = $this->oauthServer(['registration_endpoint' => 'https://cloud.example/register']);
        $server->setOauthClientId('old-client');

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'new-client']);

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertSame([], $captured);
        $this->assertSame('old-client', $query['client_id']);
        // A row registered before the binding was recorded adopts the issuer.
        $this->assertSame('https://cloud.example', $server->getOauthClientIssuer());
    }

    /** A client left from a metadata document is not used as a registration. */
    public function testFormerMetadataDocumentClientIsReplacedByRegistration(): void {
        $server = $this->oauthServer(['registration_endpoint' => 'https://cloud.example/register']);
        $server->setOauthClientId($this->ncBase . '/oauth/mcp-client');

        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'registered']);

        $this->service->initiateOAuth($server);

        $this->assertSame('registered', $server->getOauthClientId());
    }

    /** RFC 6749 §2.3.1: HTTP Basic with form-urlencoded parts, and no client_id in the body. */
    public function testConfidentialClientUsesBasicAuthAtTokenEndpoint(): void {
        $server = $this->oauthServer([]);
        $server->setOauthStaticClientId('my client');
        $server->setOauthStaticClientSecret('s3cr:et');
        $server->setOauthClientId('my client');
        $server->setOauthState('st');
        $server->setOauthFlowIssuer('https://cloud.example');
        $server->setOauthCodeVerifier('verifier');

        $captured = [];
        $this->injectResponder($captured, fn() => ['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 60]);

        $this->service->completeOAuth($server, 'the-code', 'st');

        $this->assertSame('Basic ' . base64_encode('my+client:s3cr%3Aet'), $captured[0]['authorization']);
        $this->assertArrayNotHasKey('client_id', $captured[0]['body']);
        $this->assertArrayNotHasKey('client_secret', $captured[0]['body']);
        $this->assertSame($this->ncBase . '/api/admin/mcp-servers/oauth/callback', $captured[0]['body']['redirect_uri']);
        $this->assertSame('at', $server->getOauthAccessToken());
    }

    public function testConfidentialClientFallsBackToClientSecretPost(): void {
        $server = $this->oauthServer(['token_endpoint_auth_methods_supported' => ['client_secret_post']]);
        $server->setOauthStaticClientId('cid');
        $server->setOauthStaticClientSecret('secret');
        $server->setOauthClientId('cid');
        $server->setOauthRefreshToken('rt');

        $captured = [];
        $this->injectResponder($captured, fn() => ['access_token' => 'at2']);

        $this->service->refreshOAuthToken($server);

        $this->assertNull($captured[0]['authorization']);
        $this->assertSame('cid', $captured[0]['body']['client_id']);
        $this->assertSame('secret', $captured[0]['body']['client_secret']);
        $this->assertSame('refresh_token', $captured[0]['body']['grant_type']);
    }

    // --- Token revocation (RFC 7009) ---

    /** RFC 7009 §2.1: refresh token first, with a hint and the client's authentication. */
    public function testRevokeSendsRefreshThenAccessTokenToTheRevocationEndpoint(): void {
        $server = $this->oauthServer(['revocation_endpoint' => 'https://cloud.example/revoke']);
        $server->setOauthClientId('dcr-client');
        $server->setOauthAccessToken('at');
        $server->setOauthRefreshToken('rt');

        $captured = [];
        $this->injectResponder($captured, fn() => []);

        $this->service->revokeOAuthTokens($server);

        $this->assertCount(2, $captured);
        $this->assertSame('https://cloud.example/revoke', $captured[0]['url']);
        $this->assertSame(['token' => 'rt', 'token_type_hint' => 'refresh_token', 'client_id' => 'dcr-client'], $captured[0]['body']);
        $this->assertSame(['token' => 'at', 'token_type_hint' => 'access_token', 'client_id' => 'dcr-client'], $captured[1]['body']);
        // Revocation never rewrites the row's tokens; the caller drops them.
        $this->assertSame('rt', $server->getOauthRefreshToken());
    }

    /** RFC 8414 §2: revocation_endpoint_auth_methods_supported defaults to client_secret_basic. */
    public function testRevokeAuthenticatesAConfidentialClientPerRevocationMethods(): void {
        $server = $this->oauthServer([
            'revocation_endpoint' => 'https://cloud.example/revoke',
            'token_endpoint_auth_methods_supported' => ['client_secret_post'],
        ]);
        $server->setOauthStaticClientId('cid');
        $server->setOauthStaticClientSecret('secret');
        $server->setOauthClientId('cid');
        $server->setOauthRefreshToken('rt');

        $captured = [];
        $this->injectResponder($captured, fn() => []);

        $this->service->revokeOAuthTokens($server);

        $this->assertCount(1, $captured);
        $this->assertSame('Basic ' . base64_encode('cid:secret'), $captured[0]['authorization']);
        $this->assertArrayNotHasKey('client_secret', $captured[0]['body']);
    }

    public function testRevokeWithoutRevocationEndpointSendsNothing(): void {
        $server = $this->oauthServer([]);
        $server->setOauthClientId('dcr-client');
        $server->setOauthRefreshToken('rt');

        $captured = [];
        $this->injectResponder($captured, fn() => []);

        $this->service->revokeOAuthTokens($server);

        $this->assertSame([], $captured);
    }

    /** Best effort: a failure is logged, never thrown, and the lock is released. */
    public function testRevokeFailureDoesNotThrow(): void {
        $locking = $this->createMock(ILockingProvider::class);
        $locking->expects($this->once())->method('acquireLock');
        $locking->expects($this->once())->method('releaseLock');
        [$service, $server] = $this->refreshableServer(
            fn() => throw new \RuntimeException('connection refused'),
            null,
            $locking,
        );
        $server->setOauthMetadata((string)json_encode($this->asMetadata('https://cloud.example') + [
            'revocation_endpoint' => 'https://cloud.example/revoke',
        ]));

        $service->revokeOAuthTokens($server);

        $this->assertSame('old-rt', $server->getOauthRefreshToken());
    }

    /** A refresh that ran meanwhile stored a newer token: that one is revoked. */
    public function testRevokeUsesTheNewestTokensFromTheRow(): void {
        $server = $this->oauthServer(['revocation_endpoint' => 'https://cloud.example/revoke']);
        $server->setOauthClientId('dcr-client');
        $server->setOauthRefreshToken('rt');
        $before = clone $server;
        $server->setOauthRefreshToken('rotated-rt');

        $captured = [];
        $this->injectResponder($captured, fn() => []);

        $this->service->revokeOAuthTokens($before);

        $this->assertSame('rotated-rt', $captured[0]['body']['token']);
    }

    /**
     * A process that waited for the refresh lock while the admin changed the
     * URL or the grant was dropped must not spend the old refresh token, nor
     * ask for a token for the old resource (RFC 8707 §2).
     */
    public function testWaitingRefreshDoesNotRefreshADroppedGrant(): void {
        $requests = 0;
        [$service, $server] = $this->refreshableServer(function () use (&$requests) {
            $requests++;
            return $this->json(200, ['access_token' => 'unexpected']);
        });
        $server->setOauthTokenExpiresAt(time() - 10);
        $stale = clone $server;
        $server->setUrl('https://new.example/mcp');
        $server->setOauthAccessToken(null);
        $server->setOauthRefreshToken(null);

        try {
            $service->refreshOAuthToken($stale);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sign in again', $e->getMessage());
        }
        $this->assertSame(0, $requests);
    }

    public function testPublicPreRegisteredClientSendsClientId(): void {
        $server = $this->oauthServer([]);
        $server->setOauthStaticClientId('public-client');
        $server->setOauthClientId('public-client');
        $server->setOauthState('st');
        $server->setOauthFlowIssuer('https://cloud.example');
        $server->setOauthCodeVerifier('verifier');

        $captured = [];
        $this->injectResponder($captured, fn() => ['access_token' => 'at']);

        $this->service->completeOAuth($server, 'the-code', 'st');

        $this->assertNull($captured[0]['authorization']);
        $this->assertSame('public-client', $captured[0]['body']['client_id']);
    }

    public function testRegisteredClientKeepsPerServerRedirectUri(): void {
        $server = $this->oauthServer([]);
        $server->setOauthClientId('dcr-client');
        $server->setOauthState('st');
        $server->setOauthFlowIssuer('https://cloud.example');
        $server->setOauthCodeVerifier('verifier');

        $captured = [];
        $this->injectResponder($captured, fn() => ['access_token' => 'at']);

        $this->service->completeOAuth($server, 'the-code', 'st');

        $this->assertSame($this->ncBase . '/api/admin/mcp-servers/7/oauth/callback', $captured[0]['body']['redirect_uri']);
    }

    public function testCompleteOAuthRejectsMissingStoredState(): void {
        $server = $this->oauthServer([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('state mismatch');
        $this->service->completeOAuth($server, 'code', '');
    }

    /**
     * MCP 2026-07-28 "Client ID Metadata Documents": client_id, client_name and
     * redirect_uris, client_id equal to the document URL; draft §4.1 no secret.
     */
    public function testClientMetadataDocument(): void {
        $doc = $this->service->getClientMetadataDocument();

        $this->assertSame($this->ncBase . '/oauth/mcp-client', $doc['client_id']);
        $this->assertNotSame('', $doc['client_name']);
        $this->assertSame([$this->ncBase . '/api/admin/mcp-servers/oauth/callback'], $doc['redirect_uris']);
        $this->assertSame(['none'], $doc['token_endpoint_auth_methods_supported']);
        $this->assertArrayNotHasKey('client_secret', $doc);
    }

    // --- Authorization server discovery (RFC 9728; MCP 2026-07-28 "Authorization Server Discovery") ---

    private const MCP_URL = 'https://mcp.example/tenant/mcp';

    /**
     * A server entry with nothing cached, routed through $this->routes.
     *
     * @param array<string, array{0: int, 1: mixed, 2?: array<string, string>}> $routes
     */
    private function discoveryServer(array $routes): McpServer {
        $server = $this->makeServer(9, 'Remote', self::MCP_URL);
        $server->setAuthType('oauth2');
        $this->mapper->method('update')->willReturnArgument(0);
        $this->routes = $routes;
        $unused = [];
        $this->injectResponder($unused, fn() => []);
        return $server;
    }

    /** @return array<string, mixed> */
    private function asMetadata(string $issuer): array {
        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
        ];
    }

    /** @return list<string> GET requests to well-known URIs, in order */
    private function wellKnownRequests(): array {
        return array_values(array_filter(
            $this->discoveryLog,
            fn(string $r) => str_starts_with($r, 'GET ') && str_contains($r, '/.well-known/')
        ));
    }

    /**
     * The challenge's resource_metadata URL is used instead of the well-known
     * URIs, and the authorization server it names may live on another host
     * under a path (e.g. a Nextcloud app). Its scope is authoritative.
     */
    public function testDiscoveryFollowsResourceMetadataFromChallenge(): void {
        $issuer = 'https://cloud.example/index.php/apps/oauth';
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', [
                'WWW-Authenticate' => 'Bearer realm="mcp", resource_metadata="https://mcp.example/prm.json", scope="files mail"',
            ]],
            'GET https://mcp.example/prm.json' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => [$issuer],
                'scopes_supported' => ['files', 'mail', 'calendar'],
            ]],
            'GET https://cloud.example/.well-known/oauth-authorization-server/index.php/apps/oauth' => [200, $this->asMetadata($issuer)],
        ]);

        $metadata = $this->service->discoverOAuth($server);

        $this->assertSame($issuer, $metadata['issuer']);
        $this->assertSame('files mail', $server->getOauthScope());
        $this->assertSame(self::MCP_URL, json_decode((string)$server->getOauthResourceMetadata(), true)['resource']);
        $this->assertSame([
            'GET https://cloud.example/.well-known/oauth-authorization-server/index.php/apps/oauth',
        ], $this->wellKnownRequests(), 'no well-known protected resource lookup when the challenge names one');
    }

    /** Without a challenge: path-based well-known URI first, then the root. */
    public function testDiscoveryFallsBackToPathBasedThenRootResourceMetadata(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => []]],
            'GET https://mcp.example/.well-known/oauth-protected-resource' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://auth.example'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $this->service->discoverOAuth($server);

        $this->assertSame([
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp',
            'GET https://mcp.example/.well-known/oauth-protected-resource',
            'GET https://auth.example/.well-known/oauth-authorization-server',
        ], $this->wellKnownRequests());
        $this->assertNull($server->getOauthScope(), 'no challenge scope and no scopes_supported');
    }

    /** Issuer with a path: RFC 8414 insertion, OIDC insertion, then OIDC appending. */
    public function testIssuerWithPathTriesAllThreeEndpointsInOrder(): void {
        $issuer = 'https://auth.example/tenant1';
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', ['WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example/prm"']],
            'GET https://mcp.example/prm' => [200, ['resource' => self::MCP_URL, 'authorization_servers' => [$issuer]]],
            'GET https://auth.example/tenant1/.well-known/openid-configuration' => [200, $this->asMetadata($issuer)],
        ]);

        $this->service->discoverOAuth($server);

        $this->assertSame([
            'GET https://auth.example/.well-known/oauth-authorization-server/tenant1',
            'GET https://auth.example/.well-known/openid-configuration/tenant1',
            'GET https://auth.example/tenant1/.well-known/openid-configuration',
        ], $this->wellKnownRequests());
    }

    /** Issuer without a path: RFC 8414, then OIDC discovery. */
    public function testIssuerWithoutPathFallsBackToOpenIdConfiguration(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', ['WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example/prm"']],
            'GET https://mcp.example/prm' => [200, ['resource' => self::MCP_URL, 'authorization_servers' => ['https://auth.example']]],
            'GET https://auth.example/.well-known/openid-configuration' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $metadata = $this->service->discoverOAuth($server);

        $this->assertSame('https://auth.example', $metadata['issuer']);
        $this->assertSame([
            'GET https://auth.example/.well-known/oauth-authorization-server',
            'GET https://auth.example/.well-known/openid-configuration',
        ], $this->wellKnownRequests());
    }

    /** RFC 8414 §3.3: metadata whose issuer differs MUST NOT be used. */
    public function testIssuerMismatchIsRejected(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', ['WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example/prm"']],
            'GET https://mcp.example/prm' => [200, ['resource' => self::MCP_URL, 'authorization_servers' => ['https://auth.example']]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://honest.example')],
            'GET https://auth.example/.well-known/openid-configuration' => [200, $this->asMetadata('https://auth.example/')],
        ]);

        try {
            $this->service->discoverOAuth($server);
            $this->fail('metadata with a different issuer was used');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No valid authorization server metadata', $e->getMessage());
        }
        $this->assertNull($server->getOauthMetadata());
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public static function movedServerProvider(): iterable {
        foreach ([301, 302, 303, 307, 308] as $status) {
            yield $status . ' on the same host' => [$status, 'https://mcp.example'];
            yield $status . ' to a new host' => [$status, 'https://new.example'];
        }
    }

    /** A moved server: the error names the address to enter, and nothing is saved (#1268). */
    #[\PHPUnit\Framework\Attributes\DataProvider('movedServerProvider')]
    public function testAFailureBehindARedirectNamesTheNewAddress(int $status, string $origin): void {
        $this->guard->dns['new.example'] = ['93.184.215.16'];
        $document = [200, ['resource' => $origin . '/mcp', 'authorization_servers' => [$origin . '/']]];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [$status, '', ['Location' => $origin . '/mcp']],
            'POST ' . $origin . '/mcp' => [401, '', [
                'WWW-Authenticate' => 'Bearer resource_metadata="' . $origin . '/.well-known/oauth-protected-resource/mcp"',
            ]],
            'GET ' . $origin . '/.well-known/oauth-protected-resource/mcp' => $document,
            'GET ' . $origin . '/.well-known/oauth-protected-resource' => $document,
        ]);

        $error = $this->discoveryError($server);

        $this->assertSame(
            'The MCP server ' . ($status < 307 ? 'redirects to ' : 'publishes itself as ') . $origin
            . '/mcp. If you trust it, enter that address as the server URL.',
            $error->publicMessage,
        );
        $this->assertStringContainsString('Tried: https://mcp.example/.well-known/', $error->getMessage(), 'the log keeps the detail');
        $this->assertSame(self::MCP_URL, $server->getUrl());
        $this->assertNull($server->getOauthMetadata());
    }

    /** The root document may describe another MCP server on the host. */
    public function testTheRedirectTargetIsNamedBeforeAPublishedResource(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [301, '', ['Location' => '/moved']],
            'GET https://mcp.example/.well-known/oauth-protected-resource' => [200, ['resource' => 'https://mcp.example/other']],
        ]);

        $this->assertStringContainsString('redirects to https://mcp.example/moved.', $this->discoveryError($server)->publicMessage);
    }

    /** @return iterable<string, array{0: mixed, 1: string|null}> */
    public static function publishedResourceProvider(): iterable {
        yield 'credentials and query are left out' => ['https://user:pw@mcp.example/new?token=x', 'https://mcp.example/new'];
        yield 'not http' => ['javascript://mcp.example/%0aalert(1)', null];
        yield 'not a URL' => ['somewhere else', null];
        yield 'not a string' => [['https://mcp.example/new'], null];
        yield 'missing' => [null, null];
        yield 'the entered address with a query' => [self::MCP_URL . '?a=1', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publishedResourceProvider')]
    public function testOnlyAUsefulPublishedAddressIsNamed(mixed $resource, ?string $named): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource' => [200, ['resource' => $resource]],
        ]);

        $this->assertSame(
            $named === null
                ? 'No valid authorization server metadata found for this MCP server.'
                : 'The MCP server publishes itself as ' . $named . '. If you trust it, enter that address as the server URL.',
            $this->discoveryError($server)->publicMessage,
        );
    }

    /** A document for another resource does not stop discovery at the origin. */
    public function testAnotherResourceDoesNotFailAWorkingFallback(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource' => [200, ['resource' => 'https://mcp.example/other']],
            'GET https://mcp.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://mcp.example')],
        ]);

        $this->assertSame('https://mcp.example', $this->service->discoverOAuth($server)['issuer']);
    }

    private function discoveryError(McpServer $server): McpSignInException {
        try {
            $this->service->discoverOAuth($server);
        } catch (McpSignInException $e) {
            return $e;
        }
        $this->fail('discovery must fail');
    }

    /** A later endpoint with the right issuer is still used after a mismatch. */
    public function testIssuerMismatchMovesOnToTheNextEndpoint(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', ['WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example/prm"']],
            'GET https://mcp.example/prm' => [200, ['resource' => self::MCP_URL, 'authorization_servers' => ['https://auth.example']]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://attacker.example')],
            'GET https://auth.example/.well-known/openid-configuration' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $this->assertSame('https://auth.example', $this->service->discoverOAuth($server)['issuer']);
    }

    /** RFC 9728 §3.3: metadata for another resource MUST NOT be used. */
    public function testResourceMetadataForAnotherResourceIsIgnored(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', ['WWW-Authenticate' => 'Bearer resource_metadata="https://evil.example/prm"']],
            'GET https://evil.example/prm' => [200, ['resource' => 'https://evil.example/mcp', 'authorization_servers' => ['https://evil.example']]],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => 'HTTPS://MCP.example/tenant/mcp/',
                'authorization_servers' => ['https://auth.example'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $this->assertSame('https://auth.example', $this->service->discoverOAuth($server)['issuer']);
        $this->assertNotContains('GET https://evil.example/.well-known/oauth-authorization-server', $this->discoveryLog);
    }

    /** Scope Selection Strategy: all of scopes_supported when the challenge has none, sent on authorize. */
    public function testScopeFallsBackToScopesSupportedAndIsSent(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', ['WWW-Authenticate' => 'Bearer error="invalid_token"']],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://auth.example'],
                'scopes_supported' => ['mcp:tools', 'mcp:files'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);
        $server->setOauthStaticClientId('pre');

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertSame('mcp:tools mcp:files', $query['scope']);
        $this->assertSame('https://auth.example/authorize', strtok($this->service->initiateOAuth($server), '?'));
    }

    public function testNoScopeIsSentWhenNoneIsKnown(): void {
        $server = $this->oauthServer([]);
        $server->setOauthStaticClientId('pre');

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertArrayNotHasKey('scope', $query);
    }

    /** A server without protected resource metadata is its own authorization server at its origin. */
    public function testServerWithoutResourceMetadataUsesItsOrigin(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://mcp.example')],
        ]);

        $this->assertSame('https://mcp.example', $this->service->discoverOAuth($server)['issuer']);
        $this->assertNull($server->getOauthResourceMetadata());
    }

    public function testResourceMetadataWithoutAuthorizationServersFails(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, ['resource' => self::MCP_URL]],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/lists no authorization_servers/');
        $this->service->discoverOAuth($server);
    }

    /** MUST NOT assume tokens from one authorization server are accepted by another. */
    public function testIssuerChangeDropsTokens(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://new-as.example'],
            ]],
            'GET https://new-as.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://new-as.example')],
        ]);
        $server->setOauthMetadata((string)json_encode($this->asMetadata('https://old-as.example')));
        $server->setOauthAccessToken('old-at');
        $server->setOauthRefreshToken('old-rt');
        $server->setOauthTokenExpiresAt(time() + 3600);

        $this->service->discoverOAuth($server);

        $this->assertNull($server->getOauthAccessToken());
        $this->assertNull($server->getOauthRefreshToken());
        $this->assertNull($server->getOauthTokenExpiresAt());
    }

    public function testSameIssuerKeepsTokens(): void {
        $server = $this->oauthServer([]);
        $server->setOauthAccessToken('at');

        $this->service->discoverOAuth($server);

        $this->assertSame('at', $server->getOauthAccessToken());
    }

    /**
     * RFC 9110 §11.6.1 / RFC 6750 §3: several challenges per field or per
     * field line, case-insensitive scheme and parameter names, quoted-string
     * escapes, and a token68 credential before the Bearer challenge.
     */
    public function testParseBearerChallenge(): void {
        $this->assertSame(
            ['realm' => 'a, "b"', 'resource_metadata' => 'https://x/prm'],
            McpClientService::parseBearerChallenge([
                'Basic YWxhZGRpbjpvcGVuc2VzYW1l==, bearer Realm="a, \\"b\\"", RESOURCE_METADATA="https://x/prm"',
            ])
        );
        $this->assertSame(
            ['resource_metadata' => 'https://x/prm', 'scope' => 'one two'],
            McpClientService::parseBearerChallenge([
                'Newauth realm="apps", type=1',
                'Bearer resource_metadata="https://x/prm", scope="one two"',
            ])
        );
        $this->assertSame(['error' => 'invalid_token'], McpClientService::parseBearerChallenge(['Bearer error=invalid_token']));
        $this->assertSame([], McpClientService::parseBearerChallenge(['Bearer']));
        $this->assertNull(McpClientService::parseBearerChallenge(['Basic realm="x"']));
        $this->assertNull(McpClientService::parseBearerChallenge([]));
    }

    public function testGetOAuthBaseUrl(): void {
        $server = $this->makeServer(1, 'Test', 'http://localhost:3339/mcp');
        $this->assertEquals('http://localhost:3339', $this->service->getOAuthBaseUrl($server));

        $server->setUrl('http://example.com');
        $this->assertEquals('http://example.com', $this->service->getOAuthBaseUrl($server));
    }

    // --- Resource indicators (RFC 8707; MCP 2026-07-28 "Resource Parameter Implementation") ---

    /** MUST be included in authorization requests. */
    public function testAuthorizationRequestSendsResource(): void {
        $server = $this->oauthServer([]);
        $server->setOauthStaticClientId('cid');

        $query = $this->authorizeQuery($this->service->initiateOAuth($server));

        $this->assertSame('https://cloud.example/apps/mcp/mcp', $query['resource']);
    }

    /** MUST be included in token requests; RFC 8707 §2.2. */
    public function testCodeExchangeSendsResource(): void {
        $server = $this->oauthServer([]);
        $server->setOauthClientId('dcr-client');
        $server->setOauthState('st');
        $server->setOauthFlowIssuer('https://cloud.example');
        $server->setOauthCodeVerifier('verifier');

        $captured = [];
        $this->injectResponder($captured, fn() => ['access_token' => 'at']);

        $this->service->completeOAuth($server, 'the-code', 'st');

        $this->assertSame('authorization_code', $captured[0]['body']['grant_type']);
        $this->assertSame('https://cloud.example/apps/mcp/mcp', $captured[0]['body']['resource']);
    }

    /** RFC 8707 §2.2: a refresh request may name the resource too, and MCP asks for it on every token request. */
    public function testRefreshSendsResource(): void {
        $server = $this->oauthServer([]);
        $server->setOauthClientId('dcr-client');
        $server->setOauthRefreshToken('rt');

        $captured = [];
        $this->injectResponder($captured, fn() => ['access_token' => 'at2']);

        $this->service->refreshOAuthToken($server);

        $this->assertSame('refresh_token', $captured[0]['body']['grant_type']);
        $this->assertSame('https://cloud.example/apps/mcp/mcp', $captured[0]['body']['resource']);
    }

    /**
     * "Canonical Server URI": lowercase scheme and host, no fragment (RFC 8707
     * §2), no trailing slash; path, port and query kept.
     */
    public function testResourceUriIsCanonical(): void {
        $cases = [
            'HTTPS://MCP.Example.COM/mcp/' => 'https://mcp.example.com/mcp',
            'https://mcp.example.com:8443/Tenant/MCP#frag' => 'https://mcp.example.com:8443/Tenant/MCP',
            'https://mcp.example.com/' => 'https://mcp.example.com',
            'https://mcp.example.com/mcp/?tenant=a#x' => 'https://mcp.example.com/mcp?tenant=a',
        ];
        foreach ($cases as $url => $expected) {
            $server = $this->makeServer(1, 'Test', $url);
            $this->assertSame($expected, $this->service->getResourceUri($server), $url);
        }
    }

    /** With Protected Resource Metadata, its `resource` (RFC 9728 §3.3) is the identifier. */
    public function testResourceUriPrefersResourceMetadata(): void {
        $server = $this->makeServer(1, 'Test', 'https://mcp.example.com/mcp');
        $server->setOauthResourceMetadata((string)json_encode([
            'resource' => 'https://mcp.example.com',
            'authorization_servers' => ['https://auth.example'],
        ]));

        $this->assertSame('https://mcp.example.com', $this->service->getResourceUri($server));
    }

    // ── RFC 9207 / MCP 2026-07-28 "Authorization Response Validation" ──

    /**
     * A sign-in waiting for its callback, started against https://cloud.example.
     *
     * @param array<string, mixed> $metadata
     * @param list<array<string, mixed>> $captured
     */
    private function pendingSignIn(array $metadata, array &$captured): McpServer {
        $server = $this->oauthServer($metadata);
        $server->setOauthClientId('dcr-client');
        $this->service->initiateOAuth($server);
        $this->injectResponder($captured, fn() => ['access_token' => 'at']);
        return $server;
    }

    /** MUST record the issuer from the validated metadata before redirecting. */
    public function testInitiateOAuthRecordsTheIssuer(): void {
        $server = $this->oauthServer(['authorization_response_iss_parameter_supported' => true]);
        $server->setOauthClientId('dcr-client');

        $this->service->initiateOAuth($server);

        $this->assertSame('https://cloud.example', $server->getOauthFlowIssuer());
        $this->assertTrue($server->getOauthFlowIssRequired());
    }

    /** Row 1: supported, iss present and equal → proceed to the token request. */
    public function testIssSupportedAndMatchingProceeds(): void {
        $captured = [];
        $server = $this->pendingSignIn(['authorization_response_iss_parameter_supported' => true], $captured);

        $this->service->completeOAuth($server, 'the-code', (string)$server->getOauthState(), 'https://cloud.example');

        $this->assertSame('the-code', $captured[0]['body']['code']);
        $this->assertSame('at', $server->getOauthAccessToken());
        $this->assertNull($server->getOauthFlowIssuer());
        $this->assertNull($server->getOauthState());
    }

    /** Row 1: simple string comparison, RFC 3986 §6.2.1 — no normalization. */
    public static function nonIdenticalIssuers(): array {
        return [
            'trailing slash' => ['https://cloud.example/'],
            'host case' => ['https://CLOUD.example'],
            'scheme case' => ['HTTPS://cloud.example'],
            'default port' => ['https://cloud.example:443'],
            'percent-encoding' => ['https://cloud%2Eexample'],
            'other issuer' => ['https://attacker.example'],
            'empty' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonIdenticalIssuers')]
    public function testIssMismatchIsRejectedBeforeTheTokenRequest(string $iss): void {
        $captured = [];
        $server = $this->pendingSignIn(['authorization_response_iss_parameter_supported' => true], $captured);
        $state = (string)$server->getOauthState();

        try {
            $this->service->completeOAuth($server, 'the-code', $state, $iss);
            $this->fail('mismatched iss was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('issuer mismatch', $e->getMessage());
        }

        $this->assertSame([], $captured, 'no token request');
        // A forged response must not cancel the real sign-in.
        $this->assertSame($state, $server->getOauthState());
    }

    /** Row 2: supported, iss absent → reject. */
    public function testIssSupportedButAbsentIsRejected(): void {
        $captured = [];
        $server = $this->pendingSignIn(['authorization_response_iss_parameter_supported' => true], $captured);

        try {
            $this->service->completeOAuth($server, 'the-code', (string)$server->getOauthState());
            $this->fail('response without iss was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('without iss', $e->getMessage());
        }
        $this->assertSame([], $captured);
    }

    /** Row 3: not advertised, iss present → still compared. */
    public function testIssNotAdvertisedButPresentIsCompared(): void {
        $captured = [];
        $server = $this->pendingSignIn([], $captured);
        $state = (string)$server->getOauthState();

        try {
            $this->service->completeOAuth($server, 'the-code', $state, 'https://attacker.example');
            $this->fail('mismatched iss was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('issuer mismatch', $e->getMessage());
        }
        $this->assertSame([], $captured);

        $this->service->completeOAuth($server, 'the-code', $state, 'https://cloud.example');
        $this->assertSame('the-code', $captured[0]['body']['code']);
    }

    /** Row 4: not advertised, iss absent → proceed. */
    public function testIssNotAdvertisedAndAbsentProceeds(): void {
        $captured = [];
        $server = $this->pendingSignIn(['authorization_response_iss_parameter_supported' => false], $captured);

        $this->service->completeOAuth($server, 'the-code', (string)$server->getOauthState());

        $this->assertSame('the-code', $captured[0]['body']['code']);
    }

    /** Error responses: on a mismatch the client MUST NOT act on or display `error`. */
    public function testErrorResponseWithMismatchedIssIsNotActedOn(): void {
        $captured = [];
        $server = $this->pendingSignIn([], $captured);
        $state = (string)$server->getOauthState();

        try {
            $this->service->completeOAuth($server, '', $state, 'https://attacker.example', 'access_denied');
            $this->fail('mismatched error response was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('issuer mismatch', $e->getMessage());
            $this->assertStringNotContainsString('access_denied', $e->getMessage());
        }
        $this->assertSame([], $captured);
        $this->assertSame($state, $server->getOauthState(), 'the pending sign-in survives');
    }

    /** An error from the expected issuer ends the flow without a token request. */
    public function testErrorResponseFromTheExpectedIssuerEndsTheFlow(): void {
        $captured = [];
        $server = $this->pendingSignIn(['authorization_response_iss_parameter_supported' => true], $captured);

        try {
            $this->service->completeOAuth($server, '', (string)$server->getOauthState(), 'https://cloud.example', 'access_denied');
            $this->fail('error response was not reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('access_denied', $e->getMessage());
        }
        $this->assertSame([], $captured);
        $this->assertNull($server->getOauthState());
        $this->assertNull($server->getOauthFlowIssuer());
    }

    /** RFC 6749 §4.1.2: a success response carries a code; an empty one is never sent on. */
    public function testResponseWithoutCodeIsRejected(): void {
        $captured = [];
        $server = $this->pendingSignIn([], $captured);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('without an authorization code');
        try {
            $this->service->completeOAuth($server, '', (string)$server->getOauthState());
        } finally {
            $this->assertSame([], $captured);
        }
    }

    /** A flow without a recorded issuer (started before the upgrade) is not completed. */
    public function testFlowWithoutRecordedIssuerIsRejected(): void {
        $server = $this->oauthServer([]);
        $server->setOauthState('st');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('No issuer recorded');
        $this->service->completeOAuth($server, 'code', 'st');
    }

    /** The code goes only to the token endpoint of the issuer the request was sent to. */
    public function testCodeIsNotSentToAnotherIssuersTokenEndpoint(): void {
        $captured = [];
        $server = $this->pendingSignIn([], $captured);
        $server->setOauthMetadata((string)json_encode([
            'issuer' => 'https://other.example',
            'token_endpoint' => 'https://other.example/token',
        ]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('changed during sign-in');
        try {
            $this->service->completeOAuth($server, 'the-code', (string)$server->getOauthState(), 'https://cloud.example');
        } finally {
            $this->assertSame([], $captured);
        }
    }

    // --- Token refresh: transient vs terminal errors, concurrency, 401 (RFC 6749 §5.2, RFC 6750 §3.1) ---

    /**
     * An OAuth server with a refresh token, a real service and a scripted
     * HTTP client. $handler gets (method, url, Authorization) and returns a
     * MockResponse or throws.
     */
    private function refreshableServer(callable $handler, ?McpServerMapper $mapper = null, ?ILockingProvider $locking = null): array {
        $mapper ??= $this->mapper;
        $server = $this->makeServer(7, 'Cloud', 'https://cloud.example/apps/mcp/mcp');
        $server->setAuthType('oauth2');
        $server->setOauthMetadata((string)json_encode($this->asMetadata('https://cloud.example')));
        $server->setOauthClientId('cid');
        $server->setOauthAccessToken('old-at');
        $server->setOauthRefreshToken('old-rt');
        $server->setOauthTokenExpiresAt(time() + 3600);

        $service = new McpClientService($mapper, $this->logger, $this->credentials, $this->urlGenerator, $locking ?? $this->locking, $this->appManager, $this->guard, $this->checks);
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($handler) {
            return $handler($method, $url, $this->headerValue($options, 'Authorization'));
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);
        return [$service, $server];
    }

    private function json(int $status, array $body): MockResponse {
        return new MockResponse((string)json_encode($body), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /** The MCP server must not steer a request into Nextcloud's network with a redirect. */
    public function testMcpRequestsDoNotFollowARedirectToAnInternalAddress(): void {
        $urls = [];
        [$service, $server] = $this->refreshableServer(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;
            return new MockResponse('', ['http_code' => 307, 'response_headers' => ['location' => 'http://127.0.0.1:8080/admin']]);
        });

        try {
            $service->listTools($server);
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-public address', $e->getMessage());
        }
        $this->assertSame(['https://cloud.example/apps/mcp/mcp'], $urls);
    }

    /** The request sent again after a 401 is vetted like the first one. */
    public function testTheRetryAfterARefreshDoesNotFollowARedirectToAnInternalAddress(): void {
        $urls = [];
        [$service, $server] = $this->refreshableServer(function (string $method, string $url, ?string $auth) use (&$urls): MockResponse {
            $urls[] = $url;
            if (str_ends_with($url, '/token')) {
                return $this->json(200, ['access_token' => 'new-at', 'refresh_token' => 'new-rt', 'expires_in' => 3600]);
            }
            return str_contains((string)$auth, 'new-at')
                ? new MockResponse('', ['http_code' => 307, 'response_headers' => ['location' => 'http://127.0.0.1:8080/admin']])
                : new MockResponse('', ['http_code' => 401]);
        });

        try {
            $service->listTools($server);
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-public address', $e->getMessage());
        }
        $this->assertNotContains('http://127.0.0.1:8080/admin', $urls);
    }

    /** MockHttpClient follows no redirect itself, so the option the real client obeys is checked too. */
    public function testTheDiscoveryProbeDoesNotFollowARedirectToAnInternalAddress(): void {
        [$service, $server] = $this->refreshableServer(fn() => new MockResponse(''));
        $posts = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$posts): MockResponse {
            if ($method !== 'POST') {
                return new MockResponse('', ['http_code' => 404]);
            }
            $posts[] = [$url, $options['max_redirects']];
            return new MockResponse('', ['http_code' => 307, 'response_headers' => ['location' => 'http://127.0.0.1:8080/admin']]);
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);

        try {
            $service->discoverOAuth($server);
        } catch (\RuntimeException) {
            // No metadata anywhere: only the requests matter here.
        }
        $this->assertSame([['https://cloud.example/apps/mcp/mcp', 0]], $posts);
    }

    /** RFC 6749 §5.2: only an error that invalidates the grant ends it; a 503 is transient. */
    public function testTransientRefreshFailureKeepsTokens(): void {
        [$service, $server] = $this->refreshableServer(fn() => $this->json(503, ['error' => 'temporarily_unavailable']));

        try {
            $service->refreshOAuthToken($server);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }

        $this->assertSame('old-rt', $server->getOauthRefreshToken());
        $this->assertSame('old-at', $server->getOauthAccessToken());
        $this->assertNotSame('auth_required', $server->getLastStatus());
    }

    public function testTransportFailureDuringRefreshKeepsTokens(): void {
        [$service, $server] = $this->refreshableServer(fn() => new MockResponse('', ['error' => 'Connection timed out']));

        $this->expectException(\RuntimeException::class);
        try {
            $service->refreshOAuthToken($server);
        } finally {
            $this->assertSame('old-rt', $server->getOauthRefreshToken());
            $this->assertNotSame('auth_required', $server->getLastStatus());
        }
    }

    public function testInvalidGrantEndsTheGrant(): void {
        [$service, $server] = $this->refreshableServer(fn() => $this->json(400, ['error' => 'invalid_grant']));

        $this->expectException(\RuntimeException::class);
        try {
            $service->refreshOAuthToken($server);
        } finally {
            $this->assertNull($server->getOauthRefreshToken());
            $this->assertNull($server->getOauthAccessToken());
            $this->assertSame('auth_required', $server->getLastStatus());
        }
    }

    /**
     * Refresh tokens are single-use (OAuth 2.1 §4.3.1, RFC 9700 §4.14.2). A
     * process that waited for the lock uses the token the winner stored
     * rather than spending the old refresh token again.
     */
    public function testWaitingProcessAdoptsTokenStoredByAnotherRefresh(): void {
        $stored = $this->makeServer(7, 'Cloud', 'https://cloud.example/apps/mcp/mcp');
        $stored->setOauthAccessToken('winner-at');
        $stored->setOauthRefreshToken('winner-rt');
        $stored->setOauthTokenExpiresAt(time() + 3600);
        $mapper = $this->createStub(McpServerMapper::class);
        $mapper->method('findById')->willReturn($stored);

        $locking = $this->createMock(ILockingProvider::class);
        $attempts = 0;
        $locking->method('acquireLock')->willReturnCallback(function () use (&$attempts) {
            if ($attempts++ === 0) {
                throw new LockedException('aiquila/mcp-oauth-refresh/7');
            }
        });
        $locking->expects($this->once())->method('releaseLock')->with('aiquila/mcp-oauth-refresh/7', ILockingProvider::LOCK_EXCLUSIVE);

        $requests = 0;
        [$service, $server] = $this->refreshableServer(function () use (&$requests) {
            $requests++;
            return $this->json(200, ['access_token' => 'unexpected']);
        }, $mapper, $locking);
        $server->setOauthTokenExpiresAt(time() - 10);

        $service->refreshOAuthToken($server);

        $this->assertSame(0, $requests);
        $this->assertSame(2, $attempts);
        $this->assertSame('winner-at', $server->getOauthAccessToken());
        $this->assertSame('winner-rt', $server->getOauthRefreshToken());
    }

    public function testLockIsReleasedWhenRefreshFails(): void {
        $locking = $this->createMock(ILockingProvider::class);
        $locking->expects($this->once())->method('acquireLock');
        $locking->expects($this->once())->method('releaseLock');
        [$service, $server] = $this->refreshableServer(fn() => $this->json(400, ['error' => 'invalid_grant']), null, $locking);

        $this->expectException(\RuntimeException::class);
        $service->refreshOAuthToken($server);
    }

    /** RFC 6750 §3.1: a 401 means the token is no longer valid, whatever its stored expiry. */
    public function testUnauthorizedResponseRefreshesAndRetriesOnce(): void {
        $this->mapper->method('update')->willReturnArgument(0);
        $seen = [];
        [$service, $server] = $this->refreshableServer(function (string $method, string $url, ?string $auth) use (&$seen) {
            $seen[] = $url . ' ' . $auth;
            if ($url === 'https://cloud.example/token') {
                return $this->json(200, ['access_token' => 'new-at', 'refresh_token' => 'new-rt', 'expires_in' => 3600]);
            }
            if ($auth === 'Bearer old-at') {
                return new MockResponse('', ['http_code' => 401, 'response_headers' => ['www-authenticate' => 'Bearer error="invalid_token"']]);
            }
            return $this->json(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => [['name' => 't']]]]);
        });
        $this->markInitialized($service, $server);

        $tools = $service->listTools($server);

        $this->assertCount(1, $tools);
        $this->assertSame([
            'https://cloud.example/apps/mcp/mcp Bearer old-at',
            'https://cloud.example/token ',
            'https://cloud.example/apps/mcp/mcp Bearer new-at',
        ], array_map(fn(string $s) => preg_replace('/ Basic .*$/', ' ', $s), $seen));
        $this->assertSame('new-rt', $server->getOauthRefreshToken());
    }

    public function testSecondUnauthorizedResponseEndsTheGrant(): void {
        $this->mapper->method('update')->willReturnArgument(0);
        [$service, $server] = $this->refreshableServer(function (string $method, string $url) {
            if ($url === 'https://cloud.example/token') {
                return $this->json(200, ['access_token' => 'new-at', 'expires_in' => 3600]);
            }
            return new MockResponse('', ['http_code' => 401]);
        });
        $this->markInitialized($service, $server);

        try {
            $service->listTools($server);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Sign in again', $e->getMessage());
        }
        $this->assertSame('auth_required', $server->getLastStatus());
        $this->assertNull($server->getOauthAccessToken());
    }

    /** A 403 (insufficient_scope) is not an invalid token: no refresh, tokens kept. */
    public function testForbiddenResponseDoesNotRefresh(): void {
        $requests = [];
        [$service, $server] = $this->refreshableServer(function (string $method, string $url) use (&$requests) {
            $requests[] = $url;
            return $this->json(403, ['error' => 'insufficient_scope']);
        });
        $this->markInitialized($service, $server);

        $this->expectException(\RuntimeException::class);
        try {
            $service->listTools($server);
        } finally {
            $this->assertSame(['https://cloud.example/apps/mcp/mcp'], $requests);
            $this->assertSame('old-at', $server->getOauthAccessToken());
            $this->assertSame('old-rt', $server->getOauthRefreshToken());
        }
    }

    // --- SSE parsing (WHATWG HTML "Interpreting an event stream"; MCP Streamable HTTP) ---

    public function testSseDataWithoutSpaceAfterColon(): void {
        $this->assertSame(['{"a":1}'], McpClientService::parseSseEvents("data:{\"a\":1}\n\n"));
    }

    public function testSseMultiLineDataIsJoinedWithLineFeed(): void {
        $this->assertSame(["{\n\"a\": 1\n}"], McpClientService::parseSseEvents("data: {\ndata: \"a\": 1\ndata: }\n\n"));
    }

    public function testSseAcceptsCrLfAndBareCrLineEndings(): void {
        $this->assertSame(['one', 'two'], McpClientService::parseSseEvents("data: one\r\n\r\ndata: two\r\r"));
    }

    public function testSseSkipsCommentsBomAndNonMessageEvents(): void {
        $stream = "\u{FEFF}: keep-alive\n\nevent: ping\ndata: x\n\nid: 5\nretry: 10\ndata: y\n\ndata: unfinished";
        $this->assertSame(['y'], McpClientService::parseSseEvents($stream));
    }

    /** The response is the message whose id matches, wherever it sits in the stream. */
    public function testSseResponseIsMatchedById(): void {
        $server = $this->makeServer(1, 'Test Server', 'https://mcp.example/mcp');
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        $this->markInitialized($service, $server);

        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $id = $this->requestBody($options)['id'];
            $events = [
                // A server request that happens to reuse our id
                ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'roots/list'],
                ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progress' => 1]],
                ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => [['name' => 'right']]]],
                ['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => ['data' => 'late']],
            ];
            $body = '';
            foreach ($events as $event) {
                $body .= 'data:' . json_encode($event) . "\n\n";
            }
            return new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => ['text/event-stream']]]);
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);

        $this->assertSame([['name' => 'right']], $service->listTools($server));
    }

    public function testSseStreamWithoutTheResponseFails(): void {
        $server = $this->makeServer(1, 'Test Server', 'https://mcp.example/mcp');
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        $this->markInitialized($service, $server);

        $client = new MockHttpClient(fn() => new MockResponse(
            'data: ' . json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/progress']) . "\n\n",
            ['http_code' => 200, 'response_headers' => ['content-type' => ['text/event-stream']]]
        ));
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('No response to request');
        $service->listTools($server);
    }

    private function markInitialized(McpClientService $service, McpServer $server): void {
        (new \ReflectionProperty(McpClientService::class, 'initialized'))->setValue($service, [$server->getId() => true]);
    }

    // --- Protocol version negotiation (MCP lifecycle "Version Negotiation"; transports "Protocol Version Header") ---

    /**
     * Run listTools() against a server that answers initialize with
     * $negotiated and every other request with one tool.
     *
     * @return list<array<string, mixed>> request options, in order
     */
    private function handshake(string $negotiated, ?\Throwable &$error = null): array {
        $server = $this->makeServer(1, 'Test Server', 'https://mcp.example/mcp');
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $negotiated): MockResponse {
            $captured[] = $options;
            $body = $this->requestBody($options);
            if (!isset($body['id'])) {
                return new MockResponse('', ['http_code' => 202]);
            }
            $result = $body['method'] === 'initialize' ? ['protocolVersion' => $negotiated] : ['tools' => [['name' => 't']]];
            return new MockResponse(
                (string)json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => $result]),
                ['http_code' => 200, 'response_headers' => ['content-type' => ['application/json']]]
            );
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);
        try {
            $service->listTools($server);
        } catch (\Throwable $e) {
            $error = $e;
        }
        return $captured;
    }

    /** The client offers the latest revision it supports and reports the installed app version. */
    public function testInitializeOffersLatestSupportedVersionAndAppVersion(): void {
        $captured = $this->handshake('2025-06-18');

        $params = $this->requestBody($captured[0])['params'];
        $this->assertSame('2025-06-18', $params['protocolVersion']);
        $this->assertSame(['name' => 'aiquila-nextcloud', 'version' => '9.8.7'], $params['clientInfo']);
        $this->assertNull($this->headerValue($captured[0], 'MCP-Protocol-Version'));
    }

    /** 2025-06-18+: MUST send MCP-Protocol-Version on every request after initialize. */
    public function testNegotiatedVersionIsSentOnSubsequentRequests(): void {
        $captured = $this->handshake('2025-06-18');

        $this->assertCount(3, $captured);
        $this->assertSame('2025-06-18', $this->headerValue($captured[1], 'MCP-Protocol-Version'));
        $this->assertSame('2025-06-18', $this->headerValue($captured[2], 'MCP-Protocol-Version'));
    }

    /** A server that falls back to 2025-03-26 predates the header. */
    public function testLegacyVersionSendsNoHeader(): void {
        $captured = $this->handshake('2025-03-26');

        $this->assertCount(3, $captured);
        $this->assertNull($this->headerValue($captured[2], 'MCP-Protocol-Version'));
    }

    /** If the client does not support the server's version, it SHOULD disconnect. */
    public function testUnsupportedNegotiatedVersionFails(): void {
        $error = null;
        $captured = $this->handshake('2099-01-01', $error);

        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertStringContainsString('2099-01-01', $error->getMessage());
        $this->assertCount(1, $captured, 'nothing is sent after the rejected initialize');
    }

    // --- Session restart (MCP transports, "Session Management") ---

    /**
     * Run listTools() then callTool() against a stateful server. Each
     * `initialize` opens session "s<n>"; $endedSessions lists the session IDs
     * the server answers with 404, as a server that ended them MUST.
     *
     * @param list<string> $endedSessions
     * @return list<array<string, mixed>> request options, in order
     */
    private function statefulRun(array $endedSessions, ?array &$toolResult = null, ?\Throwable &$error = null, bool $withSession = true): array {
        $server = $this->makeServer(1, 'Test Server', 'https://mcp.example/mcp');
        $service = new McpClientService($this->mapper, $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        $captured = [];
        $opened = 0;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, &$opened, &$endedSessions, $withSession): MockResponse {
            $captured[] = $options;
            $body = $this->requestBody($options);
            $session = $this->headerValue($options, 'Mcp-Session-Id');
            // "sN" ends session N for tools/call; "init:sN" ends it already
            // at notifications/initialized.
            $method = $body['method'] ?? '';
            $key = ($method === 'notifications/initialized' ? 'init:' : '') . ($session ?? '-');
            if (($method === 'tools/call' || str_starts_with($key, 'init:'))
                && in_array($key, $endedSessions, true)) {
                return new MockResponse('Session not found', ['http_code' => 404]);
            }
            if (!isset($body['id'])) {
                return new MockResponse('', ['http_code' => 202]);
            }
            $headers = ['content-type' => ['application/json']];
            if ($body['method'] === 'initialize') {
                $opened++;
                if ($withSession) {
                    $headers['mcp-session-id'] = ['s' . $opened];
                }
                $result = ['protocolVersion' => '2025-06-18'];
            } elseif ($body['method'] === 'tools/list') {
                $result = ['tools' => [['name' => 't']]];
            } else {
                $result = ['content' => [['type' => 'text', 'text' => 'ok']]];
            }
            return new MockResponse(
                (string)json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => $result]),
                ['http_code' => 200, 'response_headers' => $headers]
            );
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        $this->onLegacyLeg($service);
        try {
            $service->listTools($server);
            $toolResult = $service->callTool($server, 't', []);
        } catch (\Throwable $e) {
            $error = $e;
        }
        return $captured;
    }

    /** @return list<string> "method@session" for each request */
    private function trace(array $captured): array {
        return array_map(
            fn(array $o) => ($this->requestBody($o)['method'] ?? '?') . '@' . ($this->headerValue($o, 'Mcp-Session-Id') ?? '-'),
            $captured
        );
    }

    /** A 404 to a request with a session ID MUST start a new session; the request is resent once. */
    public function testEndedSessionIsRestartedAndRequestRetried(): void {
        $captured = $this->statefulRun(['s1'], $result);

        $this->assertSame([
            'initialize@-',
            'notifications/initialized@s1',
            'tools/list@s1',
            'tools/call@s1',
            'initialize@-',
            'notifications/initialized@s2',
            'tools/call@s2',
        ], $this->trace($captured));
        $this->assertNull($this->headerValue($captured[4], 'MCP-Protocol-Version'), 'the new initialize starts from scratch');
        $this->assertSame('2025-06-18', $this->headerValue($captured[6], 'MCP-Protocol-Version'));
        $this->assertArrayNotHasKey('isError', $result);
        $this->assertSame('ok', $result['content'][0]['text']);
    }

    /** A 404 to a request without a session ID is an ordinary error, not a session restart. */
    public function testNotFoundWithoutSessionIsNotRetried(): void {
        $captured = $this->statefulRun(['-'], $result, $error, false);

        $this->assertNull($error);
        $this->assertSame(
            ['initialize@-', 'notifications/initialized@-', 'tools/list@-', 'tools/call@-'],
            $this->trace($captured)
        );
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('HTTP 404', $result['content'][0]['text']);
    }

    /** A second 404 after restarting the session fails instead of looping. */
    public function testSecondNotFoundAfterRestartFails(): void {
        $captured = $this->statefulRun(['s1', 's2'], $result);

        $this->assertSame([
            'initialize@-',
            'notifications/initialized@s1',
            'tools/list@s1',
            'tools/call@s1',
            'initialize@-',
            'notifications/initialized@s2',
            'tools/call@s2',
        ], $this->trace($captured));
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('HTTP 404', $result['content'][0]['text']);
    }

    /** A 404 to notifications/initialized of the new session is a hard failure. */
    public function testNotFoundDuringReinitializationFails(): void {
        $captured = $this->statefulRun(['s1', 'init:s2'], $result);

        $this->assertSame([
            'initialize@-',
            'notifications/initialized@s1',
            'tools/list@s1',
            'tools/call@s1',
            'initialize@-',
            'notifications/initialized@s2',
        ], $this->trace($captured));
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('during initialization', $result['content'][0]['text']);
    }

    // --- Endpoints taken from the MCP server's responses (SSRF, CWE-918) ---

    /** @return list<string> Requests the mock client saw to $host */
    private function requestsTo(string $host): array {
        return array_values(array_filter(
            $this->discoveryLog,
            fn(string $r) => parse_url(substr($r, strpos($r, ' ') + 1), PHP_URL_HOST) === $host
        ));
    }

    /**
     * A challenge whose resource_metadata points at a cloud metadata service
     * is not followed; discovery goes on with the well-known URIs.
     */
    public function testChallengeResourceMetadataOnALinkLocalAddressIsNotRequested(): void {
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, '', [
                'WWW-Authenticate' => 'Bearer resource_metadata="http://169.254.169.254/latest/meta-data/"',
            ]],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://auth.example'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $metadata = $this->service->discoverOAuth($server);

        $this->assertSame('https://auth.example', $metadata['issuer']);
        $this->assertSame([], $this->requestsTo('169.254.169.254'));
    }

    /** An authorization server whose name resolves into a private range is never contacted. */
    public function testAuthorizationServerResolvingToAPrivateAddressIsNotRequested(): void {
        $this->guard->dns['idp.internal'] = ['10.0.0.5'];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://idp.internal'],
            ]],
            'GET https://idp.internal/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://idp.internal')],
        ]);

        try {
            $this->service->discoverOAuth($server);
            $this->fail('discovery must not accept an authorization server it refused to contact');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No valid authorization server metadata', $e->getMessage());
        }
        $this->assertSame([], $this->requestsTo('idp.internal'));
    }

    /** A name with one public and one private address is refused as a whole. */
    public function testAuthorizationServerWithAnyPrivateAddressIsNotRequested(): void {
        $this->guard->dns['split.example'] = ['93.184.215.14', '127.0.0.1'];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://split.example', 'https://auth.example'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $metadata = $this->service->discoverOAuth($server);

        $this->assertSame('https://auth.example', $metadata['issuer'], 'falls through to the next authorization server');
        $this->assertSame([], $this->requestsTo('split.example'));
    }

    /** allow_local_remote_servers lifts the restriction, as it does for Nextcloud's own client. */
    public function testAllowLocalRemoteServersPermitsAPrivateAuthorizationServer(): void {
        $this->allowLocalRemoteServers = true;
        $this->guard->dns['idp.internal'] = ['10.0.0.5'];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://idp.internal'],
            ]],
            'GET https://idp.internal/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://idp.internal')],
        ]);

        $this->assertSame('https://idp.internal', $this->service->discoverOAuth($server)['issuer']);
    }

    /**
     * The host the admin configured is trusted whatever it resolves to: an MCP
     * server on the internal network may be its own authorization server.
     */
    public function testTheConfiguredHostIsTrustedEvenWhenPrivate(): void {
        $this->guard->dns['mcp.example'] = ['192.168.1.20'];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://mcp.example'],
            ]],
            'GET https://mcp.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://mcp.example')],
        ]);

        $this->assertSame('https://mcp.example', $this->service->discoverOAuth($server)['issuer']);
    }

    /**
     * A vetted request is pinned to the address that was checked, so a second
     * DNS answer cannot redirect it (DNS rebinding), and is not redirected
     * behind the guard's back.
     */
    public function testAVettedRequestIsPinnedAndDoesNotFollowRedirectsByItself(): void {
        $this->guard->dns['auth.example'] = ['93.184.215.14'];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://auth.example'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $this->service->discoverOAuth($server);

        $options = $this->requestOptions['GET https://auth.example/.well-known/oauth-authorization-server'];
        $this->assertSame(0, $options['max_redirects']);
        $this->assertSame(['auth.example' => '93.184.215.14'], $options['resolve']);
    }

    /** A metadata redirect is followed only when its target passes the guard too. */
    public function testMetadataRedirectsAreVettedHopByHop(): void {
        $this->guard->dns['cdn.example'] = ['93.184.215.15'];
        $server = $this->discoveryServer([
            'POST ' . self::MCP_URL => [401, ''],
            'GET https://mcp.example/.well-known/oauth-protected-resource/tenant/mcp' => [302, '', [
                'Location' => 'http://127.0.0.1:8080/prm',
            ]],
            'GET https://mcp.example/.well-known/oauth-protected-resource' => [301, '', [
                'Location' => 'https://cdn.example/prm.json',
            ]],
            'GET https://cdn.example/prm.json' => [200, [
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://auth.example'],
            ]],
            'GET https://auth.example/.well-known/oauth-authorization-server' => [200, $this->asMetadata('https://auth.example')],
        ]);

        $this->assertSame('https://auth.example', $this->service->discoverOAuth($server)['issuer']);
        $this->assertSame([], $this->requestsTo('127.0.0.1'), 'the loopback redirect is refused');
        $this->assertSame(['GET https://cdn.example/prm.json'], $this->requestsTo('cdn.example'));
    }

    public function testRegistrationEndpointOnAPrivateAddressIsRefused(): void {
        $server = $this->oauthServer(['registration_endpoint' => 'http://10.1.2.3/register']);
        $captured = [];
        $this->injectResponder($captured, fn() => ['client_id' => 'never']);

        try {
            $this->service->registerOAuthClient($server, 'https://nc.example/callback');
            $this->fail('registration must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-public address', $e->getMessage());
        }
        $this->assertSame([], $captured);
        $this->assertNull($server->getOauthClientId());
    }

    public function testTokenEndpointOnAPrivateAddressGetsNoRefreshToken(): void {
        $requests = [];
        [$service, $server] = $this->refreshableServer(function (string $method, string $url) use (&$requests) {
            $requests[] = $method . ' ' . $url;
            return $this->json(200, ['access_token' => 'new-at']);
        });
        $server->setOauthMetadata((string)json_encode(
            ['token_endpoint' => 'http://[::1]:9000/token'] + $this->asMetadata('https://cloud.example')
        ));

        try {
            $service->refreshOAuthToken($server);
            $this->fail('the refresh must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-public address', $e->getMessage());
        }
        $this->assertSame([], $requests, 'the refresh token is never sent');
        $this->assertSame('old-rt', $server->getOauthRefreshToken());
    }

    public function testRevocationEndpointOnAPrivateAddressGetsNoTokens(): void {
        $server = $this->oauthServer(['revocation_endpoint' => 'http://169.254.169.254/revoke']);
        $server->setOauthClientId('dcr-client');
        $server->setOauthAccessToken('at');
        $server->setOauthRefreshToken('rt');
        $captured = [];
        $this->injectResponder($captured, fn() => []);

        $this->service->revokeOAuthTokens($server);

        $this->assertSame([], $captured);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function locationProvider(): iterable {
        yield 'absolute' => ['https://a.example/x/y', 'https://b.example/z', 'https://b.example/z'];
        yield 'scheme-relative' => ['https://a.example/x/y', '//b.example/z', 'https://b.example/z'];
        yield 'path-absolute' => ['https://a.example:8443/x/y', '/z', 'https://a.example:8443/z'];
        yield 'relative' => ['https://a.example/x/y', 'z.json', 'https://a.example/x/z.json'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locationProvider')]
    public function testResolveReference(string $base, string $location, string $expected): void {
        $this->assertSame($expected, McpClientService::resolveReference($base, $location));
    }

    // --- MCP 2026-07-28: the modern leg ---

    /**
     * A fake MCP server. $handler gets each request's decoded body and its
     * headers (lower-cased names) and returns [HTTP status, JSON-RPC members]
     * or [status, members, raw body]; every request is recorded.
     *
     * @param \Closure(array<string, mixed>, array<string, string>): array $handler
     * @param list<array{body: array<string, mixed>, raw: string, headers: array<string, string>}> $captured
     */
    private function fakeMcpServer(\Closure $handler, array &$captured, ?LoggerInterface $logger = null): McpClientService {
        $service = new McpClientService($this->mapper, $logger ?? $this->logger, $this->credentials, $this->urlGenerator, $this->locking, $this->appManager, $this->guard, $this->checks);
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($handler, &$captured): MockResponse {
            $headers = [];
            foreach ($options['headers'] ?? [] as $line) {
                [$name, $value] = explode(':', (string)$line, 2);
                $headers[strtolower($name)] = trim($value);
            }
            $raw = is_string($options['body'] ?? null) ? $options['body'] : (string)json_encode($options['json'] ?? null);
            $body = $this->requestBody($options);
            $captured[] = ['body' => $body, 'raw' => $raw, 'headers' => $headers];
            $answer = $handler($body, $headers);
            [$status, $members] = $answer;
            if ($members === null) {
                return new MockResponse($answer[2] ?? '', ['http_code' => $status]);
            }
            $payload = ['jsonrpc' => '2.0'] + (isset($body['id']) ? ['id' => $body['id']] : []) + $members;
            return new MockResponse(
                $answer[2] ?? (string)json_encode($payload),
                ['http_code' => $status, 'response_headers' => ['content-type' => ['application/json'], 'mcp-session-id' => ['should-not-be-echoed']]]
            );
        });
        (new \ReflectionProperty(McpClientService::class, 'httpClient'))->setValue($service, $client);
        return $service;
    }

    /** A modern-only server: answers server/discover, rejects initialize, serves $methods. */
    private function modernOnly(array $methods = []): \Closure {
        return function (array $body, array $headers) use ($methods): array {
            $method = $body['method'];
            if ($method === 'initialize') {
                // Lifecycle: a modern-only server SHOULD name its versions in the error.
                return [400, ['error' => ['code' => -32022, 'message' => 'Unsupported protocol version',
                    'data' => ['supported' => ['2026-07-28'], 'requested' => '2025-06-18']]]];
            }
            if ($method === 'server/discover') {
                return [200, ['result' => ['resultType' => 'complete', 'supportedVersions' => ['2026-07-28'],
                    'capabilities' => ['tools' => new \stdClass()], 'ttlMs' => 0, 'cacheScope' => 'public']]];
            }
            if (isset($methods[$method])) {
                return $methods[$method]($body, $headers);
            }
            return [404, ['error' => ['code' => -32601, 'message' => 'Method not found']]];
        };
    }

    /** A legacy server whose transport refuses a request before initialize, as the SDK does. */
    private function legacyOnly(array $tools = []): \Closure {
        return function (array $body) use ($tools): array {
            return match ($body['method']) {
                'initialize' => [200, ['result' => ['protocolVersion' => '2025-06-18']]],
                'notifications/initialized' => [202, null],
                'tools/list' => [200, ['result' => ['tools' => $tools]]],
                default => [400, ['error' => ['code' => -32000, 'message' => 'Bad Request: Server not initialized']]],
            };
        };
    }

    /**
     * Acceptance for 2026-07-28: a server that rejects `initialize` is reached
     * through server/discover and every later request carries the envelope.
     * Discovery; Overview › Request Metadata; Streamable HTTP › Standard
     * Request Headers.
     */
    public function testServerThatRejectsInitializeListsAndCallsTools(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => fn () => [200, ['result' => ['resultType' => 'complete', 'tools' => [['name' => 'get_weather', 'inputSchema' => ['type' => 'object']]]]]],
            'tools/call' => fn () => [200, ['result' => ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'sunny']]]]],
        ]), $captured);
        $server = $this->makeServer();

        $this->assertSame(['get_weather'], array_column($service->listTools($server), 'name'));
        $result = $service->callTool($server, 'get_weather', ['city' => 'Bern']);

        $this->assertSame('sunny', $result['content'][0]['text']);
        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame(['server/discover', 'tools/list', 'tools/call'], array_map(fn ($c) => $c['body']['method'], $captured));
        $this->assertSame(McpClientService::ERA_MODERN, $service->getEra($server));
        $this->assertSame('2026-07-28', $service->getProtocolVersion($server));

        foreach ($captured as $request) {
            $meta = $request['body']['params']['_meta'];
            $this->assertSame('2026-07-28', $meta['io.modelcontextprotocol/protocolVersion']);
            $this->assertSame(['name' => 'aiquila-nextcloud', 'version' => '9.8.7'], $meta['io.modelcontextprotocol/clientInfo']);
            $this->assertStringContainsString('"io.modelcontextprotocol\/clientCapabilities":{}', $request['raw']);
            // MCP-Protocol-Version MUST equal the _meta version; Mcp-Method is required on all requests.
            $this->assertSame('2026-07-28', $request['headers']['mcp-protocol-version']);
            $this->assertSame($request['body']['method'], $request['headers']['mcp-method']);
            // No sessions in 2026-07-28: a session ID the server sends is not echoed.
            $this->assertArrayNotHasKey('mcp-session-id', $request['headers']);
        }
        $this->assertArrayNotHasKey('mcp-name', $captured[1]['headers']);
        $this->assertSame('get_weather', $captured[2]['headers']['mcp-name']);
        $this->assertSame(['city' => 'Bern'], $captured[2]['body']['params']['arguments']);
    }

    /** Lifecycle › Backward Compatibility: the result is cached, the probe runs once. */
    public function testDiscoveryRunsOncePerServer(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => fn () => [200, ['result' => ['tools' => []]]],
        ]), $captured);
        $server = $this->makeServer();

        $service->listTools($server);
        $service->listTools($server);

        $this->assertSame(['server/discover', 'tools/list', 'tools/list'], array_map(fn ($c) => $c['body']['method'], $captured));
    }

    /**
     * A legacy server answers the probe with an error that is not a modern
     * one, and the client falls back to the handshake (Streamable HTTP ›
     * Backward Compatibility). Legacy requests carry no `_meta` envelope.
     */
    public function testLegacyServerFallsBackToInitialize(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->legacyOnly([['name' => 'a']]), $captured);
        $server = $this->makeServer();

        $this->assertSame(['a'], array_column($service->listTools($server), 'name'));

        $this->assertSame(
            ['server/discover', 'initialize', 'notifications/initialized', 'tools/list'],
            array_map(fn ($c) => $c['body']['method'], $captured)
        );
        $this->assertSame(McpClientService::ERA_LEGACY, $service->getEra($server));
        $this->assertSame('2025-06-18', $service->getProtocolVersion($server));
        $this->assertArrayNotHasKey('_meta', $captured[1]['body']['params']);
        $this->assertArrayNotHasKey('params', $captured[3]['body']);
        $this->assertArrayNotHasKey('mcp-method', $captured[3]['headers']);
        $this->assertSame('2025-06-18', $captured[3]['headers']['mcp-protocol-version']);
        $this->assertSame('should-not-be-echoed', $captured[3]['headers']['mcp-session-id']);
    }

    /**
     * Anything but a DiscoverResult naming 2026-07-28 falls back: a non-JSON
     * 404, method not found, a result for other versions, a 200 that is not
     * JSON-RPC at all.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('legacyProbeAnswers')]
    public function testProbeFallsBackOnAnythingButADiscoverResult(array $answer): void {
        $captured = [];
        $legacy = $this->legacyOnly();
        $service = $this->fakeMcpServer(
            fn (array $body, array $headers) => $body['method'] === 'server/discover' ? $answer : $legacy($body, $headers),
            $captured
        );
        $server = $this->makeServer();

        $service->listTools($server);

        $this->assertSame('initialize', $captured[1]['body']['method']);
        $this->assertSame(McpClientService::ERA_LEGACY, $service->getEra($server));
    }

    public static function legacyProbeAnswers(): array {
        return [
            'router 404' => [[404, null, 'Cannot POST /mcp']],
            'method not found' => [[200, ['error' => ['code' => -32601, 'message' => 'Method not found']]]],
            'other versions' => [[200, ['result' => ['supportedVersions' => ['2025-06-18']]]]],
            'not JSON-RPC' => [[200, null, '<html>hello</html>']],
            'unsupported, legacy in common' => [[400, ['error' => ['code' => -32022, 'message' => 'Unsupported',
                'data' => ['supported' => ['2025-06-18']]]]]],
        ];
    }

    /**
     * Lifecycle: on UnsupportedProtocolVersion the client SHOULD pick a
     * version from `data.supported` or surface an error. Nothing in common:
     * no initialize is attempted.
     */
    public function testUnsupportedVersionWithNothingInCommonIsReported(): void {
        $captured = [];
        $service = $this->fakeMcpServer(fn () => [400, ['error' => ['code' => -32022, 'message' => 'Unsupported protocol version',
            'data' => ['supported' => ['2027-03-01'], 'requested' => '2026-07-28']]]], $captured);

        try {
            $service->listTools($this->makeServer());
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('supports protocol versions 2027-03-01', $e->getMessage());
            $this->assertStringContainsString('2026-07-28, 2025-06-18, 2025-03-26', $e->getMessage());
        }
        $this->assertCount(1, $captured);
    }

    /** A later -32022 means the server changed: the next request probes again. */
    public function testUnsupportedVersionOnALaterRequestProbesAgain(): void {
        $captured = [];
        $calls = 0;
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => function () use (&$calls) {
                return ++$calls === 1
                    ? [400, ['error' => ['code' => -32022, 'message' => 'Unsupported', 'data' => ['supported' => ['2026-07-28']]]]]
                    : [200, ['result' => ['tools' => []]]];
            },
        ]), $captured);
        $server = $this->makeServer();

        try {
            $service->listTools($server);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 400: JSON-RPC error -32022', $e->getMessage());
        }
        $this->assertNull($service->getEra($server));
        $service->listTools($server);

        $this->assertSame(
            ['server/discover', 'tools/list', 'server/discover', 'tools/list'],
            array_map(fn ($c) => $c['body']['method'], $captured)
        );
    }

    /**
     * Streamable HTTP › Custom Headers from Tool Parameters: annotated
     * parameters go into Mcp-Param-{Name}, encoded per Value Encoding; a
     * missing or null value sends no header.
     */
    public function testAnnotatedParametersAreMirroredIntoHeaders(): void {
        $schema = ['type' => 'object', 'properties' => [
            'region' => ['type' => 'string', 'x-mcp-header' => 'Region'],
            'greeting' => ['type' => 'string', 'x-mcp-header' => 'Greeting'],
            'limit' => ['type' => 'integer', 'x-mcp-header' => 'Limit'],
            'note' => ['type' => ['string', 'null'], 'x-mcp-header' => 'Note'],
            'absent' => ['type' => 'string', 'x-mcp-header' => 'Absent'],
            'options' => ['type' => 'object', 'properties' => [
                'dryRun' => ['type' => 'boolean', 'x-mcp-header' => 'Dry-Run'],
            ]],
        ]];
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => fn () => [200, ['result' => ['tools' => [['name' => 'query', 'inputSchema' => $schema]]]]],
            'tools/call' => fn () => [200, ['result' => ['content' => []]]],
        ]), $captured);
        $server = $this->makeServer();
        $this->mapper->method('findAllEnabled')->willReturn([$server]);

        $tools = $service->getAllTools();
        $service->executeTool('query', [
            'region' => 'us-west1',
            'greeting' => 'Hello, 世界',
            'limit' => 42,
            'note' => null,
            'options' => ['dryRun' => false],
        ], $tools['mapping']);

        $headers = end($captured)['headers'];
        $this->assertSame('us-west1', $headers['mcp-param-region']);
        $this->assertSame('=?base64?SGVsbG8sIOS4lueVjA==?=', $headers['mcp-param-greeting']);
        $this->assertSame('42', $headers['mcp-param-limit']);
        $this->assertSame('false', $headers['mcp-param-dry-run']);
        $this->assertArrayNotHasKey('mcp-param-note', $headers);
        $this->assertArrayNotHasKey('mcp-param-absent', $headers);
    }

    /**
     * Tools › x-mcp-header: a client MUST exclude a tool whose annotations
     * break the constraints from tools/list, and SHOULD log a warning.
     */
    public function testToolsWithInvalidHeaderAnnotationsAreLeftOut(): void {
        $tool = fn (string $name, array $properties) => ['name' => $name, 'inputSchema' => ['type' => 'object', 'properties' => $properties]];
        $tools = [
            $tool('ok', ['a' => ['type' => 'string', 'x-mcp-header' => 'A']]),
            $tool('number', ['a' => ['type' => 'number', 'x-mcp-header' => 'A']]),
            $tool('empty', ['a' => ['type' => 'string', 'x-mcp-header' => '']]),
            $tool('space', ['a' => ['type' => 'string', 'x-mcp-header' => 'Bad Name']]),
            $tool('duplicate', ['a' => ['type' => 'string', 'x-mcp-header' => 'Same'], 'b' => ['type' => 'string', 'x-mcp-header' => 'same']]),
            $tool('items', ['a' => ['type' => 'array', 'items' => ['type' => 'string', 'x-mcp-header' => 'A']]]),
            $tool('anyOf', ['a' => ['anyOf' => [['type' => 'string', 'x-mcp-header' => 'A']]]]),
            ['name' => 'defs', 'inputSchema' => ['type' => 'object', '$defs' => ['x' => ['type' => 'string', 'x-mcp-header' => 'A']]]],
        ];
        $logger = $this->createStub(LoggerInterface::class);
        $warned = [];
        $logger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$warned): void {
            $warned[] = $context['tool'];
        });
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => fn () => [200, ['result' => ['tools' => $tools]]],
        ]), $captured, $logger);

        $this->assertSame(['ok'], array_column($service->listTools($this->makeServer()), 'name'));
        $this->assertSame(['number', 'empty', 'space', 'duplicate', 'items', 'anyOf', 'defs'], $warned);
    }

    /** The annotation is a Streamable HTTP feature: a legacy server's tools are kept as they are. */
    public function testLegacyServerToolsAreNotCheckedForHeaderAnnotations(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->legacyOnly([
            ['name' => 'number', 'inputSchema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'number', 'x-mcp-header' => 'A']]]],
        ]), $captured);

        $this->assertCount(1, $service->listTools($this->makeServer()));
    }

    /**
     * Streamable HTTP: on HeaderMismatch (-32020) the client SHOULD call
     * tools/list for the tool's current inputSchema and retry.
     */
    public function testHeaderMismatchRefetchesTheSchemaAndRetries(): void {
        $schema = ['type' => 'object', 'properties' => ['region' => ['type' => 'string', 'x-mcp-header' => 'Region']]];
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => fn () => [200, ['result' => ['tools' => [['name' => 'query', 'inputSchema' => $schema]]]]],
            'tools/call' => fn (array $body, array $headers) => isset($headers['mcp-param-region'])
                ? [200, ['result' => ['content' => [['type' => 'text', 'text' => 'done']]]]]
                : [400, ['error' => ['code' => -32020, 'message' => 'Header mismatch: Mcp-Param-Region missing']]],
        ]), $captured);

        // Called with a stale schema that has no annotation.
        $result = $service->callTool($this->makeServer(), 'query', ['region' => 'eu'], ['type' => 'object']);

        $this->assertSame('done', $result['content'][0]['text']);
        $this->assertSame(
            ['server/discover', 'tools/call', 'tools/list', 'tools/call'],
            array_map(fn ($c) => $c['body']['method'], $captured)
        );
        $this->assertSame('eu', $captured[3]['headers']['mcp-param-region']);
    }

    /**
     * MRTR: inputRequests this client declared no capability for cannot be
     * answered; the call ends as a tool error rather than a protocol failure.
     */
    public function testInputRequiredWithInputRequestsIsAToolError(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/call' => fn () => [200, ['result' => ['resultType' => 'input_required',
                'inputRequests' => ['login' => ['method' => 'elicitation/create', 'params' => ['message' => 'Name?']]],
                'requestState' => 'opaque']]],
        ]), $captured);

        $result = $service->callTool($this->makeServer(), 'deploy', []);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('asked for user input', $result['content'][0]['text']);
        $this->assertCount(2, $captured);
    }

    /**
     * MRTR: without inputRequests the client MAY retry at once; requestState
     * is echoed exactly and the retry gets a new id.
     */
    public function testInputRequiredWithOnlyRequestStateIsRetriedWithIt(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/call' => fn (array $body) => isset($body['params']['requestState'])
                ? [200, ['result' => ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'done']]]]]
                : [200, ['result' => ['resultType' => 'input_required', 'requestState' => 'state-1']]],
        ]), $captured);

        $result = $service->callTool($this->makeServer(), 'deploy', ['x' => 1]);

        $this->assertSame('done', $result['content'][0]['text']);
        $this->assertCount(3, $captured);
        $this->assertSame('state-1', $captured[2]['body']['params']['requestState']);
        $this->assertSame(['x' => 1], $captured[2]['body']['params']['arguments']);
        $this->assertNotSame($captured[1]['body']['id'], $captured[2]['body']['id']);
    }

    /** MRTR retries that keep asking end after a few rounds. */
    public function testInputRequiredRetriesAreBounded(): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/call' => fn () => [200, ['result' => ['resultType' => 'input_required', 'requestState' => 'again']]],
        ]), $captured);

        $result = $service->callTool($this->makeServer(), 'deploy', []);

        $this->assertTrue($result['isError']);
        $this->assertCount(1 + 1 + 3, $captured);
    }

    /**
     * Overview › Result Responses: an unrecognized resultType MUST be
     * considered invalid, and input_required is only allowed on tools/call,
     * prompts/get and resources/read.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidResultTypes')]
    public function testInvalidResultTypeOnToolsListFails(string $resultType): void {
        $captured = [];
        $service = $this->fakeMcpServer($this->modernOnly([
            'tools/list' => fn () => [200, ['result' => ['resultType' => $resultType, 'tools' => []]]],
        ]), $captured);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('resultType "' . $resultType . '"');
        $service->listTools($this->makeServer());
    }

    public static function invalidResultTypes(): array {
        return ['unknown' => ['partial'], 'input_required on tools/list' => ['input_required']];
    }

    /** Streamable HTTP › Value Encoding, the spec's own examples. */
    #[\PHPUnit\Framework\Attributes\DataProvider('headerValues')]
    public function testHeaderValueEncoding(string $value, string $expected): void {
        $this->assertSame($expected, \OCA\AIquila\Service\McpRequestHeaders::encodeValue($value));
    }

    public static function headerValues(): array {
        return [
            'plain' => ['us-west1', 'us-west1'],
            'inner space' => ['Hello World', 'Hello World'],
            'non-ASCII' => ['Hello, 世界', '=?base64?SGVsbG8sIOS4lueVjA==?='],
            'padded' => [' padded ', '=?base64?IHBhZGRlZCA=?='],
            'newline' => ["line1\nline2", '=?base64?bGluZTEKbGluZTI=?='],
            'sentinel' => ['=?base64?literal?=', '=?base64?PT9iYXNlNjQ/bGl0ZXJhbD89?='],
        ];
    }

    /** Mcp-Name comes from params.uri for resources/read and is encoded like any value. */
    public function testMcpNameSourcesAndEncoding(): void {
        $headers = \OCA\AIquila\Service\McpRequestHeaders::class;
        $this->assertSame('file:///a.txt', $headers::name('resources/read', ['uri' => 'file:///a.txt']));
        $this->assertSame('greet', $headers::name('prompts/get', ['name' => 'greet']));
        $this->assertSame('=?base64?d8OkcnRl?=', $headers::name('tools/call', ['name' => 'wärte']));
        $this->assertNull($headers::name('tools/list', []));
    }

    // --- State recording ---

    /** The caller's error handling must not turn an ended grant into an ordinary error. */
    public function testAnEndedGrantStaysAuthRequiredForTheCaller(): void {
        [$service, $server] = $this->refreshableServer(fn(string $method, string $url) => $url === 'https://cloud.example/token'
            ? $this->json(400, ['error' => 'invalid_grant'])
            : new MockResponse('', ['http_code' => 401]));

        $this->assertFalse($service->testConnection($server)['success']);

        $this->assertSame('auth_required', $server->getLastStatus());
        $this->assertStringContainsString('Sign in again', (string)$server->getLastError());
    }

    /** MCP_LAZY_AUTH: the tool list is public, calling the tools is not. */
    public function testAPublicToolListDoesNotHideAMissingSignIn(): void {
        [$service, $server] = $this->refreshableServer(fn() => $this->json(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => [['name' => 't']]]]));
        $this->markInitialized($service, $server);
        $server->setOauthAccessToken(null);

        $result = $service->testConnection($server);

        $this->assertFalse($result['success']);
        $this->assertSame(1, $result['tool_count']);
        $this->assertSame('auth_required', $server->getLastStatus());
        $this->assertSame(1, $server->getToolCount());
    }

    /** Every chat lists the tools, so an unchanged state must not cost a write each time. */
    public function testAnUnchangedStateIsNotWrittenOnEveryConnection(): void {
        $mapper = $this->createMock(McpServerMapper::class);
        $mapper->expects($this->exactly(2))->method('update')->willReturnArgument(0);
        $tools = [['name' => 't']];
        [$service, $server] = $this->refreshableServer(function () use (&$tools) {
            return $this->json(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => $tools]]);
        }, $mapper);
        $this->markInitialized($service, $server);

        $service->listTools($server);
        $service->listTools($server);
        $this->assertSame('ok', $server->getLastStatus());

        $tools = [];
        $service->listTools($server);
        $this->assertSame('degraded', $server->getLastStatus());
        $this->assertSame(0, $server->getToolCount());
        $this->assertSame([true, true], $this->recorded);
    }

    public function testAFailedToolCallCountsOnlyWhenTheServerIsGone(): void {
        $status = 500;
        [$service, $server] = $this->refreshableServer(function () use (&$status) {
            return new MockResponse('', ['http_code' => $status]);
        });
        $this->markInitialized($service, $server);
        $server->setLastStatus('ok');

        $this->assertTrue($service->callTool($server, 't', [])['isError']);
        $this->assertSame('ok', $server->getLastStatus());

        $status = 502;
        $service->callTool($server, 't', []);
        $this->assertSame('not_running', $server->getLastStatus());
    }
}
