<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit;

use Anthropic\Client;
use Anthropic\Core\BaseClient;
use Anthropic\Core\Exceptions\APITimeoutException;
use OCA\AIquila\Service\AppSettings;
use OCA\AIquila\Service\ClaudeSDKService;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\RequestMetadataService;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/** The Claude API provider, pointed at the test server with the options it gives its real client. */
class SlowServerService extends ClaudeSDKService {
    public string $baseUrl = '';

    protected function getClient(?string $userId = null): BaseClient {
        return new Client(apiKey: 'test-key', baseUrl: $this->baseUrl, requestOptions: $this->clientRequestOptions());
    }
}

/**
 * The request timeout against a server that really answers late (#1244): what
 * the setting is worth depends on the SDK's HTTP client and its retries, which
 * a stubbed transport would hide.
 */
class ClaudeRequestTimeoutTest extends TestCase {
    /** @var resource|null */
    private static $process = null;
    private static int $port;
    private static string $log;
    private static string $output;

    /** @var array<string, string> */
    private array $app = [];
    /** Whether the model's limits are already cached, so no lookup precedes the request. */
    private bool $capabilitiesKnown = true;

    public static function setUpBeforeClass(): void {
        self::$log = (string)tempnam(sys_get_temp_dir(), 'claude-log');
        self::$output = (string)tempnam(sys_get_temp_dir(), 'claude-out');
        // Several workers, so a request still being held does not block the next test.
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', dirname(__DIR__) . '/fixtures/slow-claude/router.php'],
            [['file', '/dev/null', 'r'], ['file', self::$output, 'w'], ['file', self::$output, 'a']],
            $pipes,
            null,
            ['CLAUDE_TEST_LOG' => self::$log, 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv(),
        );
        self::assertIsResource($process);
        self::$process = $process;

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
        $this->app = [];
    }

    /**
     * @template T of ClaudeSDKService
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class = SlowServerService::class): ClaudeSDKService {
        $config = $this->createStub(AppSettings::class);
        $config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = '') => $this->app[$key] ?? $default);
        $config->method('getUserValue')->willReturn('');
        $credentials = $this->createStub(CredentialService::class);
        $credentials->method('getApiKey')->willReturn('test-key');
        $cache = $this->createStub(ICache::class);
        $cached = [];
        $cache->method('get')->willReturnCallback(function (string $key) use (&$cached): mixed {
            return $cached[$key] ?? ($this->capabilitiesKnown ? [
                'max_tokens' => 128000,
                'context_window' => 1000000,
                'supports_thinking' => false,
                'supports_thinking_enabled' => false,
                'supports_effort' => false,
            ] : null);
        });
        $cache->method('set')->willReturnCallback(function (string $key, mixed $value) use (&$cached): bool {
            $cached[$key] = $value;
            return true;
        });
        $cacheFactory = $this->createStub(ICacheFactory::class);
        $cacheFactory->method('createDistributed')->willReturn($cache);

        return new $class($config, $this->createStub(LoggerInterface::class), $credentials, $cacheFactory, $this->createStub(RequestMetadataService::class));
    }

    private function slowServer(string $mode): SlowServerService {
        $service = $this->service();
        $service->baseUrl = 'http://127.0.0.1:' . self::$port . '/' . $mode;
        return $service;
    }

    private static function requests(string $mode): int {
        return count(array_keys(file(self::$log, FILE_IGNORE_NEW_LINES) ?: [], $mode, true));
    }

    /** @return iterable<string, array{0: string}> */
    public static function maxTokensProvider(): iterable {
        yield 'plain request' => ['1024'];
        yield 'streamed internally' => ['64000'];
    }

    #[DataProvider('maxTokensProvider')]
    public function testARequestIsCancelledAtTheTimeoutAndNotSentAgain(string $maxTokens): void {
        $this->app = ['claude_timeout' => '1', 'max_tokens' => $maxTokens];

        $start = microtime(true);
        $result = $this->slowServer('hang')->ask('hi');
        $elapsed = microtime(true) - $start;

        $this->assertStringContainsString('did not answer in time', $result['error'] ?? '');
        $this->assertStringContainsString('now 1 seconds', $result['error']);
        $this->assertGreaterThanOrEqual(0.9, $elapsed);
        $this->assertLessThan(3.0, $elapsed);
        $this->assertSame(1, self::requests('hang'));
    }

    public function testAHangingModelLookupIsNotRepeated(): void {
        $this->capabilitiesKnown = false;
        $this->app = ['claude_timeout' => '1', 'max_tokens' => '1024'];

        $result = $this->slowServer('hang')->ask('hi');

        $this->assertStringContainsString('did not answer in time', $result['error'] ?? '');
        $this->assertSame(2, self::requests('hang'), 'one lookup and the request itself');
    }

    public function testOtherFailuresAreStillRetried(): void {
        $this->app = ['max_tokens' => '1024'];
        $result = $this->slowServer('overloaded')->ask('hi');

        $this->assertStringContainsString('overloaded', $result['error'] ?? '');
        $this->assertSame(3, self::requests('overloaded'));
    }

    public function testAnOpenStreamMayOutlastTheTimeout(): void {
        $this->app = ['claude_timeout' => '1'];
        $service = $this->slowServer('slow-stream');
        $client = (new \ReflectionMethod($service, 'getClient'))->invoke($service);

        $start = microtime(true);
        $stream = $client->messages->createStream(maxTokens: 16, messages: [['role' => 'user', 'content' => 'hi']], model: 'm');
        foreach ($stream as $_) {
        }
        $this->assertGreaterThan(2.0, microtime(true) - $start);
    }

    /** @return iterable<string, array{0: ?string, 1: int}> */
    public static function storedProvider(): iterable {
        yield 'unset' => [null, 600];
        yield 'set' => ['45', 45];
        yield 'empty' => ['', 600];
        yield 'zero' => ['0', 600];
        yield 'negative' => ['-5', 600];
    }

    #[DataProvider('storedProvider')]
    public function testTheStoredValueReachesTheClient(?string $stored, int $expected): void {
        // The other providers' setting, which must not apply here.
        $this->app = ['api_timeout' => '30'] + ($stored === null ? [] : ['claude_timeout' => $stored]);
        $service = $this->service(ClaudeSDKService::class);

        $client = (new \ReflectionMethod($service, 'getClient'))->invoke($service);
        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame((float)$expected, $client->mergedOptions(null)->timeout);
        $this->assertSame($expected, $service->getConfiguration()['timeout']);
    }

    public function testAnAnswerThatStallsDoesNotBlameTheSetting(): void {
        $service = $this->service(ClaudeSDKService::class);
        $e = new APITimeoutException($this->createStub(RequestInterface::class));
        $described = (new \ReflectionMethod(ClaudeSDKService::class, 'describeSdkException'))->invoke($service, $e);
        $this->assertSame('Response timeout', $described[0]);
        $this->assertStringNotContainsString('Request timeout', $described[1]);
    }
}
