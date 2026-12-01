<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\HetznerModels;
use OCA\AIquila\Service\Provider\HetznerProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCA\AIquila\Service\AppSettings;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

class HetznerProviderTest extends TestCase {
    private $clientService;
    private $client;
    private $config;
    private $credentials;
    private $logger;
    private HetznerProvider $provider;

    protected function setUp(): void {
        $this->clientService = $this->createStub(IClientService::class);
        $this->client        = $this->createStub(IClient::class);
        $this->config        = $this->createStub(AppSettings::class);
        $this->credentials   = $this->createStub(CredentialService::class);
        $this->logger        = $this->createStub(LoggerInterface::class);

        $this->clientService->method('newClient')->willReturn($this->client);
        $this->credentials->method('getApiKey')->willReturn('test-token');
        $this->config->method('getAppValue')->willReturnArgument(2);
        $this->config->method('getUserValue')->willReturn('');

        $this->provider = new HetznerProvider(
            $this->clientService,
            $this->config,
            $this->credentials,
            $this->logger
        );
    }

    /** Provider with specific app config values (everything else = default). */
    private function provider(array $appValues): HetznerProvider {
        $config = $this->createStub(AppSettings::class);
        $config->method('getUserValue')->willReturn('');
        $config->method('getAppValue')->willReturnCallback(
            fn($app, $key, $default = '') => $appValues[$key] ?? $default
        );
        return new HetznerProvider($this->clientService, $config, $this->credentials, $this->logger);
    }

    private function jsonResponse(array $payload): IResponse {
        $response = $this->createStub(IResponse::class);
        $response->method('getBody')->willReturn(json_encode($payload));
        return $response;
    }

    private function sseResponse(string $sse): IResponse {
        $response = $this->createStub(IResponse::class);
        $response->method('getBody')->willReturn($sse);
        return $response;
    }

    public function testIdAndCapabilities(): void {
        $this->assertSame('hetzner', $this->provider->getId());
        $this->assertSame('Hetzner Inference (EU)', $this->provider->getLabel());
        $this->assertFalse($this->provider->supportsNativeMcp());
    }

    public function testDefaultsToHetznerEndpointAndSendsBearerToken(): void {
        $capturedUrl = null;
        $capturedOpts = null;
        $this->client->method('post')->willReturnCallback(
            function (string $url, array $opts) use (&$capturedUrl, &$capturedOpts) {
                $capturedUrl = $url;
                $capturedOpts = $opts;
                return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
            }
        );

        $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame('https://inference.hetzner.com/v1/chat/completions', $capturedUrl);
        $this->assertSame('Bearer test-token', $capturedOpts['headers']['Authorization']);
    }

    public function testBaseUrlOverrideIsUsedWithoutAppendingV1(): void {
        $provider = $this->provider(['hetzner_base_url' => 'https://inference.example.com/api/v2/']);
        $capturedUrl = null;
        $this->client->method('post')->willReturnCallback(function (string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame('https://inference.example.com/api/v2/chat/completions', $capturedUrl);
    }

    public function testNormalizeBaseUrlRejectsNonHttpInput(): void {
        $this->assertSame('', HetznerProvider::normalizeBaseUrl(''));
        $this->assertSame('', HetznerProvider::normalizeBaseUrl('  '));
        $this->assertSame('', HetznerProvider::normalizeBaseUrl('file:///etc/passwd'));
        $this->assertSame('', HetznerProvider::normalizeBaseUrl('not a url'));
        $this->assertSame(
            'https://inference.hetzner.com/v1',
            HetznerProvider::normalizeBaseUrl(' https://inference.hetzner.com/v1/ ')
        );
    }

    public function testInvalidOverrideFallsBackToDefaultEndpoint(): void {
        $provider = $this->provider(['hetzner_base_url' => 'ftp://nope']);
        $capturedUrl = null;
        $this->client->method('post')->willReturnCallback(function (string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame(HetznerProvider::DEFAULT_API_BASE . '/chat/completions', $capturedUrl);
    }

    public function testIsConfiguredRequiresToken(): void {
        $credentials = $this->createStub(CredentialService::class);
        $credentials->method('getApiKey')->willReturn('');
        $provider = new HetznerProvider($this->clientService, $this->config, $credentials, $this->logger);

        $this->assertFalse($provider->isConfigured('u'));
        $this->assertTrue($this->provider->isConfigured('u'));
    }

    public function testModelDefaultsAndOverrides(): void {
        $this->assertSame(HetznerModels::DEFAULT_MODEL, $this->provider->getModel());

        $provider = $this->provider(['model_hetzner' => 'some/other-model']);
        $this->assertSame('some/other-model', $provider->getModel());
    }

    public function testMaxTokensIsClampedToModelCeiling(): void {
        $provider = $this->provider(['max_tokens_hetzner' => '999999']);
        $this->assertSame(
            HetznerModels::getMaxTokenCeiling(HetznerModels::DEFAULT_MODEL),
            $provider->getMaxTokens()
        );
    }

    public function testImageInputIsSentAsDataUri(): void {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'a cat']]]]);
        });

        // Only GLM 5.3 Flash takes images; the default Kolibri 1 is text-only.
        $this->provider(['model_hetzner' => HetznerModels::GLM_5_3_FLASH])->askWithImage('describe', 'AAAA', 'image/png', 'u');

        $parts = $captured['messages'][0]['content'];
        $this->assertSame('image_url', $parts[0]['type']);
        $this->assertSame('data:image/png;base64,AAAA', $parts[0]['image_url']['url']);
        $this->assertSame('describe', $parts[1]['text']);
    }

    public function testChatReturnsResponseAndMapsUsage(): void {
        $this->client->method('post')->willReturn($this->jsonResponse([
            'choices' => [['message' => ['content' => 'Hello!'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 5],
        ]));

        $result = $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame('Hello!', $result['response']);
        $this->assertSame(12, $result['usage']['input_tokens']);
        $this->assertSame(5, $result['usage']['output_tokens']);
    }

    public function testChatWithToolsRoundTrip(): void {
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
        $result = $this->provider->chatWithTools([['role' => 'user', 'content' => 'list']], $tools, $executor, null, 'u');

        $this->assertSame(['list_files', ['path' => '/']], $executorArgs);
        $this->assertSame('Found 2 files.', $result['response']);
        $this->assertSame(7, $result['usage']['input_tokens']);
        $this->assertSame(8, $result['usage']['output_tokens']);
    }

    public function testToolChoiceIsSent(): void {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'done'], 'finish_reason' => 'stop']]]);
        });

        $tools = [['name' => 'search', 'description' => 'Search', 'input_schema' => ['type' => 'object', 'properties' => []]]];
        $this->provider->chatWithTools([['role' => 'user', 'content' => 'q']], $tools, fn() => [], null, 'u');

        $this->assertSame('function', $captured['tools'][0]['type']);
        $this->assertSame('auto', $captured['tool_choice']);
    }

    public function testStreamingYieldsTextDeltasAndDone(): void {
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"Hel\"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"lo\"},\"finish_reason\":\"stop\"}],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":1}}\n"
            . "data: [DONE]\n";
        $this->client->method('post')->willReturn($this->sseResponse($sse));

        $events = iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => [], null, 'u'));

        $deltas = array_values(array_filter($events, fn($e) => $e['type'] === 'text_delta'));
        $this->assertSame('Hel', $deltas[0]['text']);
        $this->assertSame('lo', $deltas[1]['text']);
        $this->assertSame('done', end($events)['type']);
    }

    public function testNativeMcpYieldsError(): void {
        $events = iterator_to_array($this->provider->chatWithNativeMcp(
            [['role' => 'user', 'content' => 'hi']],
            [['type' => 'connector', 'connector_id' => 'c1']],
            null,
            'u',
        ));
        $this->assertSame('error', $events[0]['type']);
    }

    public function testListModelsUsesLiveEndpoint(): void {
        $capturedUrl = null;
        $this->client->method('get')->willReturnCallback(function (string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return $this->jsonResponse(['data' => array_map(fn($id) => ['id' => $id], self::LIVE_IDS)]);
        });

        $models = $this->provider->listModels('u');

        $this->assertSame('https://inference.hetzner.com/v1/models', $capturedUrl);
        $this->assertContains(HetznerModels::KOLIBRI_1, $models);
        $this->assertContains(HetznerModels::GLM_5_3_FLASH, $models);
    }

    /** The official line-up, with the second ids GET /v1/models also lists. */
    private const LIVE_IDS = [
        'Aleph-Alpha/Kolibri-1',
        'BAAI/bge-m3',
        'baai/bge-m3',
        'z-ai/glm-5.3',
        'z-ai/glm-5.3-flash',
        'zai-org/GLM-5.3',
        'zai-org/GLM-5.3-Flash',
    ];

    public function testCatalogShowsEachModelOnceWithItsDeveloper(): void {
        $catalog = HetznerProvider::hetznerCatalog(self::LIVE_IDS, 'Hetzner Inference (EU)');

        $this->assertSame(
            ['Aleph-Alpha/Kolibri-1', 'BAAI/bge-m3', 'zai-org/GLM-5.3', 'zai-org/GLM-5.3-Flash'],
            $catalog->ids(),
        );
        $kolibri = $catalog->find(HetznerModels::KOLIBRI_1);
        $this->assertSame('ok', $kolibri?->status);
        $this->assertSame('Kolibri 1 · Aleph Alpha, Germany', $kolibri?->label);
        $this->assertFalse($kolibri?->vision);
        $this->assertTrue($catalog->find(HetznerModels::GLM_5_3_FLASH)?->vision);
        $this->assertFalse($catalog->find(HetznerModels::GLM_5_3)?->vision);
        // A saved alias still resolves to its model's verdict.
        $this->assertSame('ok', $catalog->find('z-ai/glm-5.3')?->status);
    }

    public function testEmbeddingModelIsNotSelectable(): void {
        $catalog = HetznerProvider::hetznerCatalog(self::LIVE_IDS, 'Hetzner Inference (EU)');

        $bge = $catalog->find(HetznerModels::BGE_M3);
        $this->assertSame('incompatible', $bge?->status);
        $this->assertFalse($bge?->isSelectable());
        $this->assertStringContainsString('only creates embeddings', (string)$bge?->message);
    }

    public function testUnknownModelIsUnverifiedButSelectable(): void {
        $catalog = HetznerProvider::hetznerCatalog([...self::LIVE_IDS, 'vendor/new-model'], 'Hetzner Inference (EU)');

        $new = $catalog->find('vendor/new-model');
        $this->assertSame('unverified', $new?->status);
        $this->assertTrue($new?->isSelectable());
    }

    public function testExperimentModelsAreRetired(): void {
        $catalog = HetznerProvider::hetznerCatalog(self::LIVE_IDS, 'Hetzner Inference (EU)');

        $qwen = $catalog->assess('Qwen/Qwen3.6-35B-A3B-FP8');
        $this->assertSame('retired', $qwen?->status);
        $this->assertStringContainsString('Kolibri 1', (string)$qwen?->message);
        $this->assertNotContains('Qwen/Qwen3.6-35B-A3B-FP8', $catalog->ids());
    }

    public function testASavedModelThatDroppedOutOfTheLineUpSaysSo(): void {
        $catalog = HetznerProvider::hetznerCatalog(self::LIVE_IDS, 'Hetzner Inference (EU)');
        $this->assertSame(
            'Kimi-K2.7-Code isn\'t in the model list from Hetzner Inference (EU). Hetzner announces model shutdowns about two months ahead and then rejects the model, so it is probably no longer offered. Pick another model.',
            $catalog->assess('Kimi-K2.7-Code')?->message,
        );
    }

    public function testStaticRegistryCoversTheChatLineUp(): void {
        // The fallback is what the settings UI shows when the live listing
        // fails, so a registry that has gone stale silently narrows the picker.
        $this->assertSame([
            HetznerModels::KOLIBRI_1,
            HetznerModels::GLM_5_3,
            HetznerModels::GLM_5_3_FLASH,
        ], HetznerModels::getAllModels());
        $this->assertSame(HetznerModels::KOLIBRI_1, HetznerModels::DEFAULT_MODEL);
    }

    public function testEveryKnownModelHasItsOwnCeiling(): void {
        foreach (HetznerModels::getAllModels() as $model) {
            $this->assertGreaterThan(
                HetznerModels::DEFAULT_MAX_TOKENS,
                HetznerModels::getMaxTokenCeiling($model),
                $model . ' is clamped to the generic default'
            );
        }
        $this->assertSame(
            HetznerModels::getMaxTokenCeiling(HetznerModels::GLM_5_3),
            HetznerModels::getMaxTokenCeiling('z-ai/glm-5.3'),
        );
        // An id the registry has not caught up with still gets a safe value.
        $this->assertSame(HetznerModels::DEFAULT_MAX_TOKENS, HetznerModels::getMaxTokenCeiling('brand/new'));
    }

    public function testMaxTokensUsesTheSelectedModelsCeiling(): void {
        $provider = $this->provider([
            'model_hetzner' => HetznerModels::KOLIBRI_1,
            'max_tokens_hetzner' => '999999',
        ]);
        $this->assertSame(
            HetznerModels::getMaxTokenCeiling(HetznerModels::KOLIBRI_1),
            $provider->getMaxTokens()
        );
    }

    public function testVisionSupportFollowsTheSelectedModel(): void {
        $this->assertTrue(HetznerModels::supportsVision(HetznerModels::GLM_5_3_FLASH));
        $this->assertTrue(HetznerModels::supportsVision('z-ai/glm-5.3-flash'));
        $this->assertFalse(HetznerModels::supportsVision(HetznerModels::GLM_5_3));
        $this->assertFalse(HetznerModels::supportsVision(HetznerModels::KOLIBRI_1));
        $this->assertFalse(HetznerModels::supportsVision(HetznerModels::BGE_M3));
        // An id the registry has not caught up with is assumed capable.
        $this->assertTrue(HetznerModels::supportsVision('brand/new'));

        $this->assertFalse($this->provider->getCapabilities()['vision']);
        $this->assertTrue($this->provider(['model_hetzner' => HetznerModels::GLM_5_3_FLASH])->getCapabilities()['vision']);
    }

    // ── Retired models ──────────────────────────────────────────────────────

    public function testStoredExperimentModelFallsBackToTheDefault(): void {
        $provider = $this->provider(['model_hetzner' => 'Qwen/Qwen3.6-35B-A3B-FP8']);
        $this->assertSame(HetznerModels::DEFAULT_MODEL, $provider->getModel());
    }

    public function testPinnedExperimentModelIsReplacedInTheRequest(): void {
        $body = $this->captureChatBody(['model' => 'Qwen3.8-27B']);
        $this->assertSame(HetznerModels::DEFAULT_MODEL, $body['model']);
    }

    // ── Reasoning effort ────────────────────────────────────────────────────

    /** @param array<string, mixed> $options */
    private function captureChatBody(array $options = [], ?HetznerProvider $provider = null): array {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });
        ($provider ?? $this->provider)->chat([['role' => 'user', 'content' => 'hi']], null, 'u', $options);
        return $captured;
    }

    public function testDefaultEffortIsLowSoReasoningLeavesRoomForTheAnswer(): void {
        $this->assertSame('low', $this->captureChatBody()['reasoning_effort']);
        $this->assertSame('low', $this->captureChatBody(['model' => HetznerModels::GLM_5_3])['reasoning_effort']);
    }

    public function testEffortFollowsConversationThenAdmin(): void {
        $provider = $this->provider(['effort_hetzner' => 'high']);
        $this->assertSame('high', $this->captureChatBody([], $provider)['reasoning_effort']);
        $this->assertSame('none', $this->captureChatBody(['effort' => 'none'], $provider)['reasoning_effort']);
    }

    public function testEffortTheModelDoesNotAcceptFallsThrough(): void {
        // GLM accepts only low/high/max and would silently turn "medium" into max.
        $provider = $this->provider(['effort_hetzner' => 'high']);
        $body = $this->captureChatBody(['model' => HetznerModels::GLM_5_3, 'effort' => 'medium'], $provider);
        $this->assertSame('high', $body['reasoning_effort']);
    }

    public function testUnknownModelGetsNoEffort(): void {
        $this->assertArrayNotHasKey('reasoning_effort', $this->captureChatBody(['model' => 'vendor/new-model']));
    }

    public function testEffortIsAdvertised(): void {
        $this->assertTrue($this->provider->getCapabilities()['effort']);
        $this->assertSame(['low', 'high', 'max'], $this->provider->getAllowedEfforts(HetznerModels::GLM_5_3_FLASH));
        $fields = array_column($this->provider->getSettingsSchema(), null, 'id');
        $this->assertSame('user_effort_hetzner', $fields['effort']['user_key']);
    }

    public function testReplyCutOffByReasoningIsAnErrorNotAnEmptyAnswer(): void {
        $this->client->method('post')->willReturn($this->jsonResponse([
            'choices' => [['message' => ['content' => '', 'reasoning' => 'thinking…'], 'finish_reason' => 'length']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 16384],
        ]));

        $result = $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertStringContainsString('reasoning effort', $result['error']);
        $this->assertSame(16384, $result['usage']['output_tokens']);
    }

    public function testStreamedReasoningIsNotShownAndACutOffReplyIsAnError(): void {
        $sse = "data: {\"choices\":[{\"delta\":{\"reasoning\":\"hmm\"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"length\"}]}\n"
            . "data: [DONE]\n";
        $this->client->method('post')->willReturn($this->sseResponse($sse));

        $events = iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => [], null, 'u'), false);

        $this->assertSame([], array_filter($events, fn($e) => $e['type'] === 'text_delta'));
        $this->assertSame('error', end($events)['type']);
        $this->assertStringContainsString('reasoning effort', end($events)['error']);
    }

    // ── Errors ──────────────────────────────────────────────────────────────

    /** A provider that records its pauses instead of sleeping. */
    private function retryingProvider(array &$pauses): HetznerProvider {
        return new class($this->clientService, $this->config, $this->credentials, $this->logger, $pauses) extends HetznerProvider {
            /** @param list<float> $pauses */
            public function __construct($cs, $config, $cred, $logger, private array &$pauses) {
                parent::__construct($cs, $config, $cred, $logger);
            }

            protected function pause(float $seconds): void {
                $this->pauses[] = $seconds;
            }
        };
    }

    private function chatError(\Throwable $e, ?HetznerProvider $provider = null): string {
        $this->client->method('post')->willThrowException($e);
        $pauses = [];
        return ($provider ?? $this->retryingProvider($pauses))->chat([['role' => 'user', 'content' => 'hi']], null, 'u')['error'];
    }

    public function testRateLimitIsRetriedAfterRetryAfterThenReported(): void {
        $attempts = 0;
        $this->client->method('post')->willReturnCallback(function () use (&$attempts) {
            $attempts++;
            throw new \RuntimeException('Client error: `POST x` resulted in a `429 Too Many Requests` response: ResourceExhausted - rate limit exceeded', 429);
        });
        $pauses = [];

        $result = $this->retryingProvider($pauses)->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame(3, $attempts);
        $this->assertCount(2, $pauses);
        $this->assertStringContainsString('rate limit', strtolower($result['error']));
    }

    public function testRetrySucceedsAfterATransientServerError(): void {
        $attempts = 0;
        $this->client->method('post')->willReturnCallback(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new \RuntimeException('Server error: resulted in a `503 Service Unavailable` response', 503);
            }
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });
        $pauses = [];

        $result = $this->retryingProvider($pauses)->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame('ok', $result['response']);
        $this->assertSame(2, $attempts);
    }

    public function testConsumptionCapIsNotRetried(): void {
        $attempts = 0;
        $this->client->method('post')->willReturnCallback(function () use (&$attempts) {
            $attempts++;
            throw new \RuntimeException('resulted in a `429 Too Many Requests` response: ResourceExhausted - token limit exceeded', 429);
        });
        $pauses = [];

        $result = $this->retryingProvider($pauses)->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame(1, $attempts);
        $this->assertStringContainsString('consumption cap', $result['error']);
        $this->assertStringContainsString('Hetzner Console', $result['error']);
    }

    public function testRejectedTokenIsReportedWhenTheListingFailsToo(): void {
        $this->client->method('get')->willThrowException(new \RuntimeException('resulted in a `401 Unauthorized` response: unauthorized', 401));

        $error = $this->chatError(new \RuntimeException('resulted in a `401 Unauthorized` response: unauthorized', 401));

        $this->assertStringContainsString('rejected the token', $error);
        $this->assertStringContainsString(HetznerProvider::TOKEN_HINT, $error);
    }

    public function testUnknownModelIsToldApartFromARejectedToken(): void {
        $this->client->method('get')->willReturn($this->jsonResponse(['data' => array_map(fn($id) => ['id' => $id], self::LIVE_IDS)]));
        $provider = $this->provider(['model_hetzner' => 'zai-org/GLM-5.2']);

        $error = $this->chatError(new \RuntimeException('resulted in a `401 Unauthorized` response: inference error: Unauthorized - unauthorized', 401), $provider);

        $this->assertStringContainsString('zai-org/GLM-5.2 is not served by Hetzner Inference', $error);
    }

    public function testListedModelWith401MeansTheTokenIsRejected(): void {
        $this->client->method('get')->willReturn($this->jsonResponse(['data' => array_map(fn($id) => ['id' => $id], self::LIVE_IDS)]));

        $error = $this->chatError(new \RuntimeException('resulted in a `401 Unauthorized` response', 401));

        $this->assertStringContainsString('rejected the token', $error);
    }

    public function testRouteNotFoundPointsAtTheEndpointAndEmbeddingModels(): void {
        $error = $this->chatError(new \RuntimeException('resulted in a `404 Not Found` response: route not found', 404));
        $this->assertStringContainsString('endpoint not found', $error);
        $this->assertStringContainsString('BGE M3', $error);
    }

    public function testTooLargeAndTimeoutAreMapped(): void {
        $this->assertStringContainsString('32 MiB', $this->chatError(new \RuntimeException('resulted in a `413 Payload Too Large` response', 413)));
    }

    public function testTimeoutIsMappedAndNotRetried(): void {
        $attempts = 0;
        $this->client->method('post')->willReturnCallback(function () use (&$attempts) {
            $attempts++;
            throw new \RuntimeException('resulted in a `504 Gateway Timeout` response', 504);
        });
        $pauses = [];

        $result = $this->retryingProvider($pauses)->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertSame(1, $attempts);
        $this->assertStringContainsString('300 seconds', $result['error']);
    }

    public function testStatusIsReadFromTheMessageWhenTheCodeIsMissing(): void {
        $this->assertStringContainsString('rate limit', strtolower($this->chatError(new \RuntimeException('HTTP 429 Too Many Requests'))));
    }

    public function testMissingTokenMessageSaysWhereToCreateOne(): void {
        $credentials = $this->createStub(CredentialService::class);
        $credentials->method('getApiKey')->willReturn('');
        $provider = new HetznerProvider($this->clientService, $this->config, $credentials, $this->logger);

        $result = $provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');

        $this->assertStringContainsString(HetznerProvider::TOKEN_HINT, $result['error']);
    }

    public function testApiKeyFieldExplainsTheOfficialToken(): void {
        $fields = array_column($this->provider->getSettingsSchema(), null, 'id');

        $this->assertStringContainsString('Hetzner Console', $fields['api_key']['description']);
        $this->assertStringContainsString('consumption cap', $fields['api_key']['description']);
        $this->assertStringNotContainsString('experiment', strtolower($fields['api_key']['description']));
    }
}
