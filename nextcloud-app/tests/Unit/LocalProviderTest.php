<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\Provider\LocalProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCA\AIquila\Service\AppSettings;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

class LocalProviderTest extends TestCase {
    private $clientService;
    private $client;
    private $config;
    private $credentials;
    private $logger;

    protected function setUp(): void {
        $this->clientService = $this->createStub(IClientService::class);
        $this->client        = $this->createStub(IClient::class);
        $this->config        = $this->createStub(AppSettings::class);
        $this->credentials   = $this->createStub(CredentialService::class);
        $this->logger        = $this->createStub(LoggerInterface::class);

        $this->clientService->method('newClient')->willReturnCallback(fn () => $this->client);
        $this->config->method('getUserValue')->willReturn('');
    }

    /**
     * @param array<string, string> $appValues
     * @param array<string, string> $secrets named CredentialService secrets
     */
    private function provider(array $appValues = [], string $apiKey = '', array $secrets = []): LocalProvider {
        $appValues += ['local_base_url' => 'http://localhost:11434'];
        $this->config->method('getAppValue')->willReturnCallback(
            fn($app, $key, $default = '') => $appValues[$key] ?? $default
        );
        $this->credentials->method('getApiKey')->willReturn($apiKey);
        $this->credentials->method('getSecret')->willReturnCallback(
            fn(string $name) => $secrets[$name] ?? ''
        );

        return new LocalProvider($this->clientService, $this->config, $this->credentials, $this->logger);
    }

    /** The IClientService options a plain chat() call ends up sending. */
    private function postOptions(LocalProvider $provider): array {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = $opts;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        return $captured;
    }

    private function jsonResponse(array $payload): IResponse {
        $response = $this->createStub(IResponse::class);
        $response->method('getBody')->willReturn(json_encode($payload));
        return $response;
    }

    // ── Base URL normalization ──────────────────────────────────────────

    public function testNormalizeBaseUrlAppendsVersionSegment(): void {
        $this->assertSame('http://localhost:11434/v1', LocalProvider::normalizeBaseUrl('http://localhost:11434'));
        $this->assertSame('http://localhost:11434/v1', LocalProvider::normalizeBaseUrl('http://localhost:11434/'));
        $this->assertSame('http://localhost:11434/v1', LocalProvider::normalizeBaseUrl('  http://localhost:11434/v1/  '));
        $this->assertSame('https://ai.example.com/v1', LocalProvider::normalizeBaseUrl('https://ai.example.com'));
    }

    public function testNormalizeBaseUrlRejectsNonHttp(): void {
        $this->assertSame('', LocalProvider::normalizeBaseUrl(''));
        $this->assertSame('', LocalProvider::normalizeBaseUrl('localhost:11434'));
        $this->assertSame('', LocalProvider::normalizeBaseUrl('file:///etc/passwd'));
        $this->assertSame('', LocalProvider::normalizeBaseUrl('ftp://example.com'));
    }

    public function testIdAndCapabilities(): void {
        $provider = $this->provider();
        $this->assertSame('local', $provider->getId());
        $this->assertSame('Local model', $provider->getLabel());
        $this->assertFalse($provider->supportsNativeMcp());
    }

    // ── Configuration ───────────────────────────────────────────────────

    public function testEndpointHintSaysTheServerMayBeOnAnotherMachine(): void {
        $fields = array_column($this->provider()->getSettingsSchema(), null, 'id');

        $this->assertStringContainsString('another one Nextcloud can reach', $fields['local_base_url']['description']);
    }

    public function testBlockedAddressErrorNamesTheSettingAsLabelled(): void {
        $provider = $this->provider();
        $this->client->method('post')->willThrowException(new \OCP\Http\Client\LocalServerException('blocked'));
        $fields = array_column($provider->getSettingsSchema(), null, 'id');

        $result = $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertStringContainsString('"' . $fields['local_allow_local_address']['title'] . '"', $result['error']);
    }

    public function testConfiguredDependsOnBaseUrlNotApiKey(): void {
        $this->assertTrue($this->provider([], '')->isConfigured());
    }

    public function testUnconfiguredWithoutBaseUrl(): void {
        $this->assertFalse($this->provider(['local_base_url' => ''], 'token')->isConfigured());
    }

    public function testTimeoutDefaultsWellAboveTheHostedProviders(): void {
        // The shared api_timeout of 30s would abort most local inference.
        $provider = $this->provider();
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = $opts;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame(LocalProvider::DEFAULT_TIMEOUT, $captured['timeout']);
    }

    // ── HTTP shape ──────────────────────────────────────────────────────

    public function testNoAuthorizationHeaderWithoutApiKey(): void {
        $provider = $this->provider([], '');
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = $opts;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertArrayNotHasKey('Authorization', $captured['headers']);
    }

    public function testBearerHeaderSentWhenApiKeyStored(): void {
        $provider = $this->provider([], 'lm-studio-token');
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = $opts;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame('Bearer lm-studio-token', $captured['headers']['Authorization']);
    }

    public function testRequestsTargetTheConfiguredEndpoint(): void {
        $provider = $this->provider(['local_base_url' => 'http://ollama:11434']);
        $capturedUrl = null;
        $this->client->method('post')->willReturnCallback(function (string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame('http://ollama:11434/v1/chat/completions', $capturedUrl);
    }

    public function testLocalAddressAllowanceIsOptedInByDefault(): void {
        // Nextcloud blocks loopback/private targets otherwise, which is every
        // realistic local-model deployment.
        $provider = $this->provider();
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = $opts;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertTrue($captured['nextcloud']['allow_local_address']);
    }

    public function testLocalAddressAllowanceCanBeDisabled(): void {
        $provider = $this->provider(['local_allow_local_address' => 'no']);
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = $opts;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertArrayNotHasKey('nextcloud', $captured);
    }

    // ── Wire format ─────────────────────────────────────────────────────

    public function testToolChoiceIsNotSent(): void {
        // Ollama rejects the field; the others tolerate its absence.
        $provider = $this->provider();
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });

        $tools = [['name' => 'search', 'description' => 'Search', 'input_schema' => ['type' => 'object']]];
        $provider->chatWithTools([['role' => 'user', 'content' => 'q']], $tools, fn() => []);

        $this->assertSame('search', $captured['tools'][0]['function']['name']);
        $this->assertArrayNotHasKey('tool_choice', $captured);
    }

    public function testImagesRejectedUnlessVisionEnabled(): void {
        $result = $this->provider()->askWithImage('describe', 'AAAA', 'image/png');
        $this->assertArrayHasKey('error', $result);
    }

    public function testImagesSentAsDataUriPartsWhenVisionEnabled(): void {
        $provider = $this->provider(['local_vision' => 'yes']);
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'a cat']]]]);
        });

        $provider->askWithImage('describe', 'AAAA', 'image/png');

        $parts = $captured['messages'][0]['content'];
        $this->assertSame('image_url', $parts[0]['type']);
        $this->assertSame('data:image/png;base64,AAAA', $parts[0]['image_url']['url']);
        $this->assertSame('describe', $parts[1]['text']);
    }

    public function testChatWithToolsRoundTrip(): void {
        $provider = $this->provider();
        $responses = [
            $this->jsonResponse([
                'choices' => [[
                    'message' => ['content' => '', 'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'list_files', 'arguments' => '{"path":"/"}'],
                    ]]],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2],
            ]),
            $this->jsonResponse([
                'choices' => [['message' => ['content' => 'Found 2 files.'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 6],
            ]),
        ];
        $this->client->method('post')->willReturnCallback(function () use (&$responses) {
            return array_shift($responses);
        });

        $executorArgs = null;
        $executor = function (string $name, array $input) use (&$executorArgs): array {
            $executorArgs = [$name, $input];
            return ['content' => [['type' => 'text', 'text' => 'a.txt']]];
        };

        $tools = [['name' => 'list_files', 'description' => 'List files', 'input_schema' => ['type' => 'object']]];
        $result = $provider->chatWithTools([['role' => 'user', 'content' => 'list']], $tools, $executor);

        $this->assertSame(['list_files', ['path' => '/']], $executorArgs);
        $this->assertSame('Found 2 files.', $result['response']);
        $this->assertSame(7, $result['usage']['input_tokens']);
        // Canonical block shape, whichever provider ran the loop.
        $this->assertContains('tool_use', array_column($result['tool_trace'][0]['content'], 'type'));
        $this->assertSame('tool_result', $result['tool_trace'][1]['content'][0]['type']);
    }

    public function testStreamingYieldsTextDeltasAndDone(): void {
        $provider = $this->provider();
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"Hel\"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"lo\"},\"finish_reason\":\"stop\"}],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":1}}\n"
            . "data: [DONE]\n";
        $response = $this->createStub(IResponse::class);
        $response->method('getBody')->willReturn($sse);
        $this->client->method('post')->willReturn($response);

        $events = iterator_to_array($provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => []));

        $deltas = array_values(array_filter($events, fn($e) => $e['type'] === 'text_delta'));
        $this->assertSame('Hel', $deltas[0]['text']);
        $this->assertSame('lo', $deltas[1]['text']);
        $this->assertSame('done', end($events)['type']);
    }

    /**
     * A connection that drops mid-generation ends the read loop exactly like a
     * finished one does. Without `[DONE]` or a finish_reason to tell them
     * apart, a truncated answer would be handed to the user as a complete one.
     */
    public function testTruncatedStreamIsReportedAsAnErrorNotDone(): void {
        $provider = $this->provider();
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"Half an ans\"}}]}\n";
        $response = $this->createStub(IResponse::class);
        $response->method('getBody')->willReturn($sse);
        $this->client->method('post')->willReturn($response);

        $events = iterator_to_array($provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => []));

        $deltas = array_values(array_filter($events, fn($e) => $e['type'] === 'text_delta'));
        $this->assertSame('Half an ans', $deltas[0]['text']);

        $last = end($events);
        $this->assertSame('error', $last['type']);
        $this->assertStringContainsString('dropped before the reply was complete', $last['error']);
    }

    public function testStreamingWithoutEndpointYieldsError(): void {
        $provider = $this->provider(['local_base_url' => '']);

        $events = iterator_to_array($provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => []));

        $this->assertSame('error', $events[0]['type']);
        $this->assertStringContainsString('endpoint', $events[0]['error']);
    }

    public function testChatWithoutEndpointReturnsActionableError(): void {
        $this->client = $this->createMock(IClient::class);

        $provider = $this->provider(['local_base_url' => '']);
        $this->client->expects($this->never())->method('post');

        $result = $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertStringContainsString('endpoint', $result['error']);
    }

    public function testListModelsWithoutAnApiKey(): void {
        $provider = $this->provider([], '');
        $this->client->method('get')->willReturn($this->jsonResponse([
            'data' => [['id' => 'qwen2.5:7b'], ['id' => 'llama3.2']],
        ]));

        $models = $provider->listModels();

        $this->assertSame(['llama3.2', 'qwen2.5:7b'], $models);
    }

    public function testNativeMcpYieldsError(): void {
        $provider = $this->provider();
        $events = iterator_to_array($provider->chatWithNativeMcp([['role' => 'user', 'content' => 'hi']], []));
        $this->assertSame('error', $events[0]['type']);

        $this->assertArrayHasKey('error', $provider->chatWithNativeMcpCollect([['role' => 'user', 'content' => 'hi']], []));
    }

    // ── Auth modes (#446) ───────────────────────────────────────────────

    public function testBearerRemainsTheDefaultMode(): void {
        // Installs predating the auth-mode setting must keep behaving exactly
        // as they did.
        $options = $this->postOptions($this->provider([], 'token'));

        $this->assertSame('Bearer token', $options['headers']['Authorization']);
    }

    public function testAuthModeNoneSendsNoCredential(): void {
        $options = $this->postOptions($this->provider(['local_auth_mode' => 'none'], 'token'));

        $this->assertArrayNotHasKey('Authorization', $options['headers']);
    }

    public function testAuthModeBasicSendsTheKeyAsThePassword(): void {
        $options = $this->postOptions($this->provider([
            'local_auth_mode' => 'basic',
            'local_auth_user' => 'nextcloud',
        ], 's3cret'));

        $this->assertSame('Basic ' . base64_encode('nextcloud:s3cret'), $options['headers']['Authorization']);
    }

    public function testAuthModeHeaderSendsTheNamedHeaderAndNoAuthorization(): void {
        $options = $this->postOptions($this->provider([
            'local_auth_mode' => 'header',
            'local_auth_header' => 'X-API-Key',
        ], 'gateway-key'));

        $this->assertSame('gateway-key', $options['headers']['X-API-Key']);
        $this->assertArrayNotHasKey('Authorization', $options['headers']);
    }

    public function testAuthModeHeaderWithoutAHeaderNameSendsNothing(): void {
        // Better an obvious 401 than the key landing in a header nobody named.
        $options = $this->postOptions($this->provider(['local_auth_mode' => 'header'], 'gateway-key'));

        $this->assertArrayNotHasKey('Authorization', $options['headers']);
        $this->assertSame(['Content-Type' => 'application/json'], $options['headers']);
    }

    public function testUnknownAuthModeFallsBackToBearer(): void {
        $options = $this->postOptions($this->provider(['local_auth_mode' => 'kerberos'], 'token'));

        $this->assertSame('Bearer token', $options['headers']['Authorization']);
    }

    public function testEmptyKeySendsNoCredentialInAnyMode(): void {
        $options = $this->postOptions($this->provider([
            'local_auth_mode' => 'basic',
            'local_auth_user' => 'nextcloud',
        ], ''));

        $this->assertArrayNotHasKey('Authorization', $options['headers']);
    }

    // ── Extra headers ───────────────────────────────────────────────────

    public function testExtraHeadersAreMerged(): void {
        $options = $this->postOptions($this->provider([], 'token', [
            'local_extra_headers' => "# Cloudflare Access\nCF-Access-Client-Id: abc\nCF-Access-Client-Secret: def\n",
        ]));

        $this->assertSame('abc', $options['headers']['CF-Access-Client-Id']);
        $this->assertSame('def', $options['headers']['CF-Access-Client-Secret']);
        $this->assertSame('Bearer token', $options['headers']['Authorization']);
    }

    public function testExtraHeadersCannotOverrideTheProvidersOwn(): void {
        // HeaderSpec refuses these at save time; a value that got stored anyway
        // must still not win over the configured auth scheme.
        $options = $this->postOptions($this->provider([], 'token', [
            'local_extra_headers' => "Authorization: Bearer stolen\nContent-Type: text/plain",
        ]));

        $this->assertSame('Bearer token', $options['headers']['Authorization']);
        $this->assertSame('application/json', $options['headers']['Content-Type']);
    }

    public function testUnparsableStoredExtraHeadersAreDroppedNotSpliced(): void {
        $options = $this->postOptions($this->provider([], 'token', [
            'local_extra_headers' => 'this is not a header',
        ]));

        $this->assertSame(
            ['Authorization' => 'Bearer token', 'Content-Type' => 'application/json'],
            $options['headers'],
        );
    }

    // ── TLS ─────────────────────────────────────────────────────────────

    public function testNoTlsOptionsByDefault(): void {
        $options = $this->postOptions($this->provider());

        $this->assertArrayNotHasKey('verify', $options);
        $this->assertArrayNotHasKey('cert', $options);
        $this->assertArrayNotHasKey('ssl_key', $options);
    }

    public function testVerificationCanBeTurnedOff(): void {
        $options = $this->postOptions($this->provider(['local_tls_verify' => 'no']));

        $this->assertFalse($options['verify']);
    }

    public function testCaBundleAndClientCertificateArePassedThrough(): void {
        $ca = $this->tempFile('ca');
        $cert = $this->tempFile('cert');
        $key = $this->tempFile('key');

        $options = $this->postOptions($this->provider([
            'local_ca_bundle' => $ca,
            'local_client_cert' => $cert,
            'local_client_key' => $key,
        ]));

        $this->assertSame($ca, $options['verify']);
        $this->assertSame($cert, $options['cert']);
        $this->assertSame($key, $options['ssl_key']);
    }

    public function testClientKeyPassphraseIsPairedWithThePaths(): void {
        $cert = $this->tempFile('cert');
        $key = $this->tempFile('key');

        $options = $this->postOptions($this->provider([
            'local_client_cert' => $cert,
            'local_client_key' => $key,
        ], '', ['local_client_key_password' => 'pw']));

        $this->assertSame([$cert, 'pw'], $options['cert']);
        $this->assertSame([$key, 'pw'], $options['ssl_key']);
    }

    public function testCaBundleIsIgnoredWhenVerificationIsOff(): void {
        $options = $this->postOptions($this->provider([
            'local_tls_verify' => 'no',
            'local_ca_bundle' => $this->tempFile('ca'),
        ]));

        $this->assertFalse($options['verify']);
    }

    public function testAMissingCertificateFileFailsWithAReadableMessage(): void {
        // chat() renders every failure through errorMessage(), so the check is
        // that the admin is told which file and which setting — not a cURL 58.
        $provider = $this->provider(['local_client_cert' => '/nope/missing.pem']);

        $result = $provider->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertStringContainsString('/nope/missing.pem', $result['error']);
        $this->assertStringContainsString('client certificate', $result['error']);
    }

    /** @var list<string> */
    private array $tempFiles = [];

    private function tempFile(string $prefix): string {
        $path = tempnam(sys_get_temp_dir(), 'aiquila-' . $prefix);
        $this->tempFiles[] = $path;
        return $path;
    }

    protected function tearDown(): void {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
    }

    // ── Audio (opt-in, like vision) ─────────────────────────────────────

    public function testAudioCapabilitiesAreOffUntilTheAdminEnablesThem(): void {
        $capabilities = $this->provider()->getCapabilities();
        $this->assertFalse($capabilities['audio_in']);
        $this->assertFalse($capabilities['audio_out']);
        $this->assertFalse($capabilities['image_out']);
    }

    public function testAudioCapabilitiesFollowTheAdminFlags(): void {
        $capabilities = $this->provider(['local_audio_in' => 'yes', 'local_audio_out' => 'yes'])->getCapabilities();
        $this->assertTrue($capabilities['audio_in']);
        $this->assertTrue($capabilities['audio_out']);
        $this->assertFalse($capabilities['image_out']);
    }

    public function testTranscriptionRefusedUnlessEnabled(): void {
        $this->client = $this->createMock(IClient::class);

        $this->client->expects($this->never())->method('post');

        $this->assertSame(
            ['error' => 'Local model is not configured to transcribe audio. Enable it in the AIquila admin settings.'],
            $this->provider()->transcribeAudio('raw', 'audio/mpeg', 'memo.mp3'),
        );
    }

    public function testTranscriptionPostsMultipartToTheConfiguredEndpoint(): void {
        $provider = $this->provider(['local_audio_in' => 'yes', 'local_stt_model' => 'Systran/faster-whisper-small']);
        $url = null;
        $options = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$url, &$options): IResponse {
                $url = $u;
                $options = $o;
                return $this->jsonResponse(['text' => 'Hello there.']);
            }
        );

        $result = $provider->transcribeAudio('raw-bytes', 'audio/mpeg', 'memo.mp3', null, ['language' => 'en']);

        $this->assertSame(['response' => 'Hello there.'], $result);
        $this->assertSame('http://localhost:11434/v1/audio/transcriptions', $url);
        $this->assertArrayNotHasKey('Content-Type', $options['headers']);
        // The local-address allowance still applies: these are the same requestOptions().
        $this->assertTrue($options['nextcloud']['allow_local_address']);
        $this->assertSame([
            ['name' => 'model', 'contents' => 'Systran/faster-whisper-small'],
            ['name' => 'file', 'contents' => 'raw-bytes', 'filename' => 'memo.mp3'],
            ['name' => 'language', 'contents' => 'en'],
        ], $options['multipart']);
    }

    public function testTranscriptionStreamsTheRecordingAndReportsTheUpload(): void {
        $provider = $this->provider(['local_audio_in' => 'yes']);
        $options = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$options): IResponse {
                $options = $o;
                $o['progress'](0, 0, 200, 100);
                return $this->jsonResponse(['text' => 'Hello there.']);
            }
        );
        $recording = fopen('php://memory', 'w+b');
        $reported = [];

        $provider->transcribeAudio($recording, 'audio/mpeg', 'memo.mp3', null, [
            'onProgress' => function (float $p) use (&$reported): void {
                $reported[] = $p;
            },
        ]);

        $this->assertSame($recording, $options['multipart'][1]['contents']);
        // The upload is half the job; the backend's answer arrives in one piece.
        $this->assertSame([0.25], $reported);
        fclose($recording);
    }

    public function testTranscriptionWithTimestampsRequestsVerboseJsonSegments(): void {
        $provider = $this->provider(['local_audio_in' => 'yes']);
        $options = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$options): IResponse {
                $options = $o;
                return $this->jsonResponse([
                    'text' => 'Hello there.',
                    'segments' => [['id' => 0, 'start' => 0, 'end' => 1.2, 'text' => ' Hello there.']],
                ]);
            }
        );

        $result = $provider->transcribeAudio('raw-bytes', 'audio/mpeg', 'memo.mp3', null, ['timestamps' => true]);

        $this->assertSame([
            ['name' => 'response_format', 'contents' => 'verbose_json'],
            ['name' => 'timestamp_granularities[]', 'contents' => 'segment'],
        ], array_slice($options['multipart'], 2));
        $this->assertSame([
            'response' => 'Hello there.',
            'segments' => [['start' => 0.0, 'end' => 1.2, 'text' => ' Hello there.']],
        ], $result);
    }

    public function testTranscriptionWithSpeakersAsksForDiarizationAndPromptsWithTheVocabulary(): void {
        $provider = $this->provider(['local_audio_in' => 'yes']);
        $options = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$options): IResponse {
                $options = $o;
                // LocalAI's verbose_json, speakers numbered from "0".
                return $this->jsonResponse([
                    'text' => 'Hi. Hello.',
                    'segments' => [
                        ['id' => 0, 'start' => 0, 'end' => 0.5, 'text' => 'Hi.', 'speaker' => '0'],
                        ['id' => 1, 'start' => 0.5, 'end' => 1, 'text' => 'Hello.', 'speaker' => ''],
                    ],
                ]);
            }
        );

        $result = $provider->transcribeAudio('raw-bytes', 'audio/mpeg', 'memo.mp3', null, [
            'diarize' => true,
            'contextBias' => ['Northwind', 'Quillara'],
        ]);

        $this->assertSame([
            ['name' => 'response_format', 'contents' => 'verbose_json'],
            ['name' => 'timestamp_granularities[]', 'contents' => 'segment'],
            ['name' => 'diarize', 'contents' => 'true'],
            ['name' => 'prompt', 'contents' => 'Northwind, Quillara'],
        ], array_slice($options['multipart'], 2));
        $this->assertSame([
            ['start' => 0.0, 'end' => 0.5, 'text' => 'Hi.', 'speaker' => '0'],
            ['start' => 0.5, 'end' => 1.0, 'text' => 'Hello.'],
        ], $result['segments']);
    }

    public function testSpeechRefusedUnlessEnabled(): void {
        $this->client = $this->createMock(IClient::class);

        $this->client->expects($this->never())->method('post');

        $this->assertSame(
            ['error' => 'Local model is not configured to generate speech. Enable it in the AIquila admin settings.'],
            $this->provider()->synthesizeSpeech('Hello'),
        );
    }

    public function testSpeechPostsTheOpenAiBodyAndReturnsRawBytes(): void {
        $provider = $this->provider([
            'local_audio_out' => 'yes',
            'local_tts_model' => 'kokoro',
            'local_tts_voice' => 'af_sky',
        ]);
        $url = null;
        $body = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$url, &$body): IResponse {
                $url = $u;
                $body = json_decode($o['body'], true);
                $response = $this->createStub(IResponse::class);
                $response->method('getBody')->willReturn('mp3-bytes');
                return $response;
            }
        );

        $result = $provider->synthesizeSpeech('Read this out.');

        $this->assertSame(['audio' => 'mp3-bytes', 'mimeType' => 'audio/mpeg'], $result);
        $this->assertSame('http://localhost:11434/v1/audio/speech', $url);
        $this->assertSame('kokoro', $body['model']);
        $this->assertSame('af_sky', $body['voice']);
        $this->assertSame('Read this out.', $body['input']);
        $this->assertSame('mp3', $body['response_format']);
    }

    // ── Image generation (opt-in, OpenAI images route) ──────────────────

    private const PNG = "\x89PNG\r\n\x1a\nfake-png";

    public function testImageCapabilityFollowsTheAdminFlag(): void {
        $this->assertTrue($this->provider(['local_image_out' => 'yes'])->getCapabilities()['image_out']);
    }

    public function testImagesRefusedUnlessEnabled(): void {
        $this->client = $this->createMock(IClient::class);

        $this->client->expects($this->never())->method('post');

        $this->assertSame(
            ['error' => 'Local model is not configured to generate images. Enable it in the AIquila admin settings.'],
            $this->provider()->generateImages('A lighthouse'),
        );
    }

    public function testImagesPostTheOpenAiBodyAndDecodeB64Json(): void {
        $provider = $this->provider([
            'local_image_out' => 'yes',
            'local_image_model' => 'sd-1.5',
            'local_image_size' => '768x512',
        ]);
        $url = null;
        $body = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$url, &$body): IResponse {
                $url = $u;
                $body = json_decode($o['body'], true);
                return $this->jsonResponse(['data' => [
                    ['b64_json' => base64_encode(self::PNG)],
                    ['b64_json' => base64_encode(self::PNG)],
                ]]);
            }
        );

        $result = $provider->generateImages('A lighthouse at dusk', 2);

        $this->assertSame(['images' => [self::PNG, self::PNG], 'mimeType' => 'image/png'], $result);
        $this->assertSame('http://localhost:11434/v1/images/generations', $url);
        $this->assertSame([
            'prompt' => 'A lighthouse at dusk',
            'n' => 2,
            'response_format' => 'b64_json',
            'model' => 'sd-1.5',
            'size' => '768x512',
        ], $body);
    }

    public function testImagesOmitBlankModelAndMalformedSize(): void {
        $provider = $this->provider(['local_image_out' => 'yes', 'local_image_size' => 'big']);
        $body = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$body): IResponse {
                $body = json_decode($o['body'], true);
                return $this->jsonResponse(['data' => [['b64_json' => base64_encode("\xFF\xD8\xFFjpeg")]]]);
            }
        );

        $result = $provider->generateImages('A lighthouse');

        $this->assertSame('image/jpeg', $result['mimeType']);
        $this->assertArrayNotHasKey('model', $body);
        $this->assertArrayNotHasKey('size', $body);
    }

    public function testImagesAreCappedAtTheRequestedCount(): void {
        $provider = $this->provider(['local_image_out' => 'yes']);
        $this->client->method('post')->willReturn($this->jsonResponse(['data' => [
            ['b64_json' => base64_encode(self::PNG)],
            ['b64_json' => base64_encode(self::PNG)],
        ]]));

        $this->assertCount(1, $provider->generateImages('A lighthouse', 1)['images']);
    }

    public function testImageUrlOnTheEndpointOriginIsFetchedWithTheSameOptions(): void {
        $provider = $this->provider(['local_image_out' => 'yes'], 'secret');
        $this->client->method('post')->willReturn($this->jsonResponse(['data' => [
            ['url' => 'http://LOCALHOST:11434/generated-images/b64123.png'],
        ]]));
        $fetched = null;
        $fetchOptions = null;
        $this->client->method('get')->willReturnCallback(
            function (string $u, array $o) use (&$fetched, &$fetchOptions): IResponse {
                $fetched = $u;
                $fetchOptions = $o;
                $response = $this->createStub(IResponse::class);
                $response->method('getBody')->willReturn(self::PNG);
                return $response;
            }
        );

        $result = $provider->generateImages('A lighthouse');

        $this->assertSame(['images' => [self::PNG], 'mimeType' => 'image/png'], $result);
        $this->assertSame('http://LOCALHOST:11434/generated-images/b64123.png', $fetched);
        $this->assertSame('Bearer secret', $fetchOptions['headers']['Authorization']);
        $this->assertTrue($fetchOptions['nextcloud']['allow_local_address']);
    }

    public function testImageUrlOffTheEndpointOriginIsNotFetched(): void {
        $this->client = $this->createMock(IClient::class);
        $provider = $this->provider(['local_image_out' => 'yes'], 'secret');
        $this->client->method('post')->willReturn($this->jsonResponse(['data' => [
            ['url' => 'http://169.254.169.254/latest/meta-data'],
            ['url' => 'https://localhost:11434/generated-images/x.png'],
        ]]));

        $this->client->expects($this->never())->method('get');

        $this->assertSame(['error' => 'Local model returned no images.'], $provider->generateImages('A lighthouse', 2));
    }

    public function testImageResponseWithoutDataIsAnError(): void {
        $provider = $this->provider(['local_image_out' => 'yes']);
        $this->client->method('post')->willReturn($this->jsonResponse(['error' => ['message' => 'no backend']]));

        $this->assertSame(['error' => 'Local model returned no images.'], $provider->generateImages('A lighthouse'));
    }

    public function testImageRouteMissingIsReportedAsAnEndpointError(): void {
        $provider = $this->provider(['local_image_out' => 'yes']);
        $this->client->method('post')->willThrowException(new \RuntimeException('Client error: 404 Not Found'));

        $result = $provider->generateImages('A lighthouse');

        $this->assertStringContainsString('404', $result['error']);
    }
}
