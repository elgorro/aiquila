<?php

namespace OCA\AIquila\Tests\Unit;

use Anthropic\Beta\AnthropicBeta;
use Anthropic\Client;
use Anthropic\Core\Contracts\BaseStream;
use OCA\AIquila\Service\ClaudeModels;
use OCA\AIquila\Service\ClaudeSDKService;
use OCA\AIquila\Service\McpToolsetChanges;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\RequestMetadataService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCA\AIquila\Service\AppSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the native MCP connector path on ClaudeSDKService.
 *
 * The Anthropic SDK's BaseStream is an IteratorAggregate; we mock it with
 * an inline subclass that yields a hand-crafted sequence of streaming events
 * mirroring what the API emits when `mcp_servers` is in use:
 *
 *   message_start → content_block_start(text) → content_block_delta(text)
 *     → content_block_stop → content_block_start(mcp_tool_use)
 *     → content_block_delta(input_json) → content_block_stop
 *     → content_block_start(mcp_tool_result, full content inline)
 *     → content_block_stop → message_delta → message_stop
 */
class NativeMcpTestableService extends ClaudeSDKService {
    /** @var BaseStream|null */
    private ?BaseStream $stubStream = null;
    public ?array $lastParams = null;
    public ?array $lastMcpServers = null;
    public bool $shouldThrowOnOpen = false;

    /** @return list<AnthropicBeta> */
    public function betasFor(array $params): array {
        return $this->nativeMcpBetas($params);
    }

    public function setStubStream(BaseStream $stream): void {
        $this->stubStream = $stream;
    }

    protected function getClient(?string $userId = null): Client {
        return (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
    }

    protected function callBetaCreateStreamWithMcp(Client $client, array $params, array $mcpServers): BaseStream {
        $this->lastParams = $params;
        $this->lastMcpServers = $mcpServers;
        if ($this->shouldThrowOnOpen) {
            throw new \RuntimeException('open failed');
        }
        if ($this->stubStream === null) {
            throw new \RuntimeException('test forgot to set stub stream');
        }
        return $this->stubStream;
    }
}

class ClaudeSDKServiceNativeMcpTest extends TestCase {
    private AppSettings $config;
    private LoggerInterface $logger;
    private CredentialService $credentials;
    private ICache $cache;
    private ICacheFactory $cacheFactory;
    private RequestMetadataService $requestMetadata;

    protected function setUp(): void {
        $this->config = $this->createStub(AppSettings::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->credentials = $this->createStub(CredentialService::class);
        $this->credentials->method('getApiKey')->willReturn('test-key');

        $this->cache = $this->createStub(ICache::class);
        // Cached caps to avoid hitting models->retrieve from buildRequestParams.
        $this->cache->method('get')->willReturn([
            'max_tokens' => 8192,
            'supports_thinking' => false,
            'supports_thinking_enabled' => false,
            'supports_effort' => false,
        ]);
        $this->cacheFactory = $this->createStub(ICacheFactory::class);
        $this->requestMetadata = $this->createStub(RequestMetadataService::class);
        $this->cacheFactory->method('createDistributed')->willReturn($this->cache);

        $this->config->method('getUserValue')->willReturn('');
        $this->config->method('getAppValue')->willReturnCallback(
            fn($app, $key, $default) => match ($key) {
                'model' => ClaudeModels::OPUS_4_6,
                'max_tokens' => '4096',
                default => $default,
            }
        );
    }

    private function streamFromEvents(array $events): BaseStream {
        $stream = $this->createStub(BaseStream::class);
        $stream->method('getIterator')->willReturn(new \ArrayIterator($events));
        return $stream;
    }

    private function obj(array $props): \stdClass {
        $o = new \stdClass();
        foreach ($props as $k => $v) {
            if (is_array($v) && array_keys($v) !== range(0, count($v) - 1)) {
                $o->$k = $this->obj($v);
            } else {
                $o->$k = $v;
            }
        }
        return $o;
    }

    /**
     * The beta endpoint takes its own metadata type, so the native-MCP path
     * needs its own conversion — a plain array would not reach the wire.
     */
    public function testNativeMcpPathCarriesHashedUserMetadata(): void {
        $hash = str_repeat('ef', 32);
        $this->requestMetadata->method('hashUserId')->willReturn($hash);

        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setStubStream($this->streamFromEvents([]));
        iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [['type' => 'url', 'url' => 'https://mcp.example/mcp', 'name' => 'x']],
            userId: 'alice',
        ), false);

        $this->assertSame(['user_id' => $hash], $service->lastParams['metadata']);

        $ref = new \ReflectionMethod(ClaudeSDKService::class, 'callBetaCreateStreamWithMcp');
        $source = implode('', array_slice(
            file($ref->getFileName()),
            $ref->getStartLine() - 1,
            $ref->getEndLine() - $ref->getStartLine() + 1,
        ));
        $this->assertStringContainsString('metadata:', $source);
    }

    public function testEmptyMcpServersYieldsError(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $events = iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [],
            userId: 'alice',
        ), false);

        $this->assertCount(1, $events);
        $this->assertSame('error', $events[0]['type']);
        $this->assertStringContainsString('no reachable HTTPS', $events[0]['error']);
    }

    public function testStreamMapsTextAndMcpBlocksToEvents(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);

        $stream = [
            $this->obj([
                'type' => 'message_start',
                'message' => ['usage' => ['inputTokens' => 100, 'cacheCreationInputTokens' => 0, 'cacheReadInputTokens' => 0]],
            ]),
            // Text block
            $this->obj(['type' => 'content_block_start', 'index' => 0, 'contentBlock' => ['type' => 'text']]),
            $this->obj(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hello']]),
            $this->obj(['type' => 'content_block_stop', 'index' => 0]),
            // mcp_tool_use block — input arrives via input_json_delta
            $this->obj([
                'type' => 'content_block_start', 'index' => 1,
                'contentBlock' => ['type' => 'mcp_tool_use', 'id' => 'tu_1', 'name' => 'list_files', 'serverName' => 'aiquila'],
            ]),
            $this->obj(['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partialJSON' => '{"path":"/"}']]),
            $this->obj(['type' => 'content_block_stop', 'index' => 1]),
            // mcp_tool_result inline
            $this->obj([
                'type' => 'content_block_start', 'index' => 2,
                'contentBlock' => ['type' => 'mcp_tool_result', 'toolUseID' => 'tu_1', 'isError' => false, 'content' => 'file1\nfile2'],
            ]),
            $this->obj(['type' => 'content_block_stop', 'index' => 2]),
            $this->obj(['type' => 'message_delta', 'delta' => ['stopReason' => 'end_turn'], 'usage' => ['outputTokens' => 25]]),
            $this->obj(['type' => 'message_stop']),
        ];
        $service->setStubStream($this->streamFromEvents($stream));

        $servers = [['type' => 'url', 'name' => 'aiquila', 'url' => 'https://mcp.example.com/mcp']];
        $events = iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'list root']],
            mcpServers: $servers,
            system: 'be helpful',
            userId: 'alice',
        ), false);

        // The request was sent with the right mcpServers list.
        $this->assertSame($servers, $service->lastMcpServers);

        $types = array_column($events, 'type');
        $this->assertContains('text_delta', $types);
        $this->assertContains('tool_use', $types);
        $this->assertContains('tool_result', $types);
        $this->assertSame('done', end($events)['type']);

        // Find specific events.
        $textDelta = $events[array_search('text_delta', $types)];
        $this->assertSame('Hello', $textDelta['text']);

        $toolUse = $events[array_search('tool_use', $types)];
        $this->assertSame('tu_1', $toolUse['id']);
        $this->assertSame('list_files', $toolUse['name']);
        $this->assertSame(['path' => '/'], $toolUse['input']);
        $this->assertSame('aiquila', $toolUse['server']);

        $toolResult = $events[array_search('tool_result', $types)];
        $this->assertSame('tu_1', $toolResult['tool_use_id']);
        $this->assertSame('file1\nfile2', $toolResult['output']);
        $this->assertFalse($toolResult['is_error']);

        $done = end($events);
        $this->assertSame(100, $done['usage']['input_tokens']);
        $this->assertSame(25, $done['usage']['output_tokens']);
    }

    public function testOpenFailureYieldsErrorEvent(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->shouldThrowOnOpen = true;

        $events = iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [['type' => 'url', 'name' => 'x', 'url' => 'https://x.test/mcp']],
            userId: 'alice',
        ), false);

        $this->assertCount(1, $events);
        $this->assertSame('error', $events[0]['type']);
        $this->assertSame('open failed', $events[0]['error']);
    }

    public function testCollectFlattensToLegacyShape(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $stream = [
            $this->obj(['type' => 'message_start', 'message' => ['usage' => ['inputTokens' => 5, 'cacheCreationInputTokens' => 0, 'cacheReadInputTokens' => 0]]]),
            $this->obj(['type' => 'content_block_start', 'index' => 0, 'contentBlock' => ['type' => 'text']]),
            $this->obj(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'OK']]),
            $this->obj(['type' => 'content_block_stop', 'index' => 0]),
            $this->obj(['type' => 'message_delta', 'delta' => ['stopReason' => 'end_turn'], 'usage' => ['outputTokens' => 1]]),
            $this->obj(['type' => 'message_stop']),
        ];
        $service->setStubStream($this->streamFromEvents($stream));

        $result = $service->chatWithNativeMcpCollect(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [['type' => 'url', 'name' => 'x', 'url' => 'https://x.test/mcp']],
            userId: 'alice',
        );

        $this->assertSame('OK', $result['response']);
        $this->assertSame(5, $result['usage']['input_tokens']);
        $this->assertSame(1, $result['usage']['output_tokens']);
        $this->assertArrayNotHasKey('error', $result);
    }

    /** Fallback is configured on every request path, the native-MCP one too. */
    public function testNativeMcpPathAsksForServerSideFallback(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setStubStream($this->streamFromEvents([]));
        iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [['type' => 'url', 'url' => 'https://mcp.example/mcp', 'name' => 'x']],
            userId: 'alice',
        ), false);

        $this->assertSame('default', $service->lastParams['fallbacks']);

        $ref = new \ReflectionMethod(ClaudeSDKService::class, 'callBetaCreateStreamWithMcp');
        $source = implode('', array_slice(file($ref->getFileName()), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
        $this->assertStringContainsString('fallbacks: $fallbacks', $source);
        $this->assertContains(AnthropicBeta::SERVER_SIDE_FALLBACK_2026_07_01, $service->betasFor($service->lastParams));
    }

    /** A refusal ends the stream as a refused error, and its partial text is not an answer. */
    public function testRefusalIsReportedAndThePartialTextDropped(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setStubStream($this->streamFromEvents([
            $this->obj(['type' => 'message_start', 'message' => ['usage' => ['inputTokens' => 12]]]),
            $this->obj(['type' => 'content_block_start', 'index' => 0, 'contentBlock' => ['type' => 'text', 'text' => '']]),
            $this->obj(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Step one is']]),
            $this->obj(['type' => 'content_block_stop', 'index' => 0]),
            $this->obj(['type' => 'message_delta', 'delta' => ['stopReason' => 'refusal', 'stopDetails' => ['category' => 'cyber', 'explanation' => 'Declined (cyber).']], 'usage' => ['outputTokens' => 4]]),
        ]));

        $result = $service->chatWithNativeMcpCollect(
            [['role' => 'user', 'content' => 'hi']],
            [['type' => 'url', 'url' => 'https://mcp.example/mcp', 'name' => 'x']],
            null,
            'alice',
        );

        $this->assertArrayNotHasKey('response', $result);
        $this->assertSame('refused', $result['error_type']);
        $this->assertSame('cyber', $result['refusal_category']);
        $this->assertSame('Declined (cyber).', $result['error']);
    }

    /** Anthropic runs the MCP loop server-side; it is still one agentic loop. */
    public function testNativeMcpPathCarriesTheTaskBudget(): void {
        $config = $this->createStub(AppSettings::class);
        $config->method('getUserValue')->willReturn('');
        $config->method('getAppValue')->willReturnCallback(
            fn($app, $key, $default) => match ($key) {
                'model' => ClaudeModels::OPUS_5,
                'max_tokens' => '4096',
                'task_budget' => '50000',
                default => $default,
            }
        );
        $service = new NativeMcpTestableService($config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setStubStream($this->streamFromEvents([]));
        iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [['type' => 'url', 'url' => 'https://mcp.example/mcp', 'name' => 'x']],
            userId: 'alice',
        ), false);

        $this->assertSame(50000, $service->lastParams['task_budget']);

        $ref = new \ReflectionMethod(ClaudeSDKService::class, 'callBetaCreateStreamWithMcp');
        $source = implode('', array_slice(file($ref->getFileName()), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
        $this->assertContains(AnthropicBeta::TASK_BUDGETS_2026_03_13, $service->betasFor($service->lastParams));
        $this->assertStringContainsString("'taskBudget'", $source);
    }

    /**
     * Every server in mcp_servers is referenced by exactly one mcp_toolset,
     * or the API refuses the request. The system prompt's breakpoint covers
     * them, so they carry no cache_control of their own.
     */
    public function testEachServerIsReferencedByOneToolset(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setStubStream($this->streamFromEvents([]));
        iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [
                ['type' => 'url', 'url' => 'https://a.example/mcp', 'name' => 'files'],
                ['type' => 'url', 'url' => 'https://b.example/mcp', 'name' => 'calendar'],
            ],
            system: 'be helpful',
            userId: 'alice',
        ), false);

        $this->assertSame(McpToolsetChanges::toolsets(['files', 'calendar']), $service->lastParams['tools']);
    }

    /** A conversation's declared toolsets go out as given, not rebuilt from the servers. */
    public function testAConversationsToolsetsAreSentAsGiven(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setStubStream($this->streamFromEvents([]));
        iterator_to_array($service->chatWithNativeMcp(
            messages: [['role' => 'user', 'content' => 'hi']],
            mcpServers: [
                ['type' => 'url', 'url' => 'https://a.example/mcp', 'name' => 'files'],
                ['type' => 'url', 'url' => 'https://b.example/mcp', 'name' => 'calendar'],
            ],
            userId: 'alice',
            options: ['mcp_toolsets' => McpToolsetChanges::toolsets(['files'])],
        ), false);

        $this->assertSame(McpToolsetChanges::toolsets(['files']), $service->lastParams['tools']);
        $this->assertArrayNotHasKey('mcp_toolsets', $service->lastParams);
    }

    /** The successor header includes the old one and goes in its place, never beside it. */
    public function testTheSuccessorHeaderReplacesTheOldOne(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);

        $betas = $service->betasFor([]);

        $this->assertSame([AnthropicBeta::MCP_CLIENT_2026_09_15], $betas);
    }

    /** A toolset added by value needs inline-tools on the request that adds it and every one that replays it. */
    public function testAnAddedToolsetNeedsInlineTools(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $addition = McpToolsetChanges::plan(McpToolsetChanges::plan(null, ['files'])['state'], ['files', 'calendar'])['blocks'];

        $betas = $service->betasFor(['messages' => [
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'system', 'content' => $addition],
        ]]);

        $this->assertSame([AnthropicBeta::MCP_CLIENT_2026_09_15, AnthropicBeta::INLINE_TOOLS_2026_09_15], $betas);
    }

    /** Fast mode, refusal fallback and task budgets each add their flag. */
    public function testTheOtherFlagsAccumulate(): void {
        $service = new NativeMcpTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);

        $betas = $service->betasFor(['speed' => 'fast', 'fallbacks' => 'default', 'task_budget' => 50000]);

        $this->assertSame([
            AnthropicBeta::MCP_CLIENT_2026_09_15,
            AnthropicBeta::FAST_MODE_2026_02_01,
            AnthropicBeta::SERVER_SIDE_FALLBACK_2026_07_01,
            AnthropicBeta::TASK_BUDGETS_2026_03_13,
        ], $betas);
    }
}
