<?php

namespace OCA\AIquila\Tests\Unit;

use Anthropic\Client;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Messages\RefusalStopDetails;
use Anthropic\Models\ModelInfo;
use OCA\AIquila\Service\ClaudeModels;
use OCA\AIquila\Service\ClaudeSDKService;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\RequestMetadataService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCA\AIquila\Service\AppSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests dynamic model capability resolution in ClaudeSDKService.
 */
class CapabilityTestableService extends ClaudeSDKService {
    private ?ModelInfo $retrieveResult = null;
    private ?\Exception $retrieveException = null;
    public ?array $lastCreateParams = null;
    public ?array $lastRequestOptions = null;

    public function setRetrieveModelInfo(ModelInfo $info): void {
        $this->retrieveResult = $info;
    }

    public function throwOnRetrieveModel(\Exception $e): void {
        $this->retrieveException = $e;
    }

    protected function callRetrieveModel(Client $client, string $modelId): ModelInfo {
        if ($this->retrieveException !== null) throw $this->retrieveException;
        return $this->retrieveResult ?? ModelInfo::with(id: $modelId, capabilities: null, createdAt: new \DateTime(), deprecatedAt: null, displayName: 'Test', line: null, maxInputTokens: null, maxTokens: null, retiresAt: null);
    }

    protected function callCreate(\Anthropic\Core\BaseClient $client, array $params): \Anthropic\Messages\Message {
        $this->lastCreateParams = $params;
        // The real callCreate() hands these to the SDK; capture them so tests
        // can assert on beta headers and extra body params.
        $this->lastRequestOptions = $this->requestOptionsForMessages($params);
        $stub = (new \ReflectionClass(\Anthropic\Messages\Message::class))->newInstanceWithoutConstructor();
        $ref  = new \ReflectionClass($stub);

        $textObj = new \stdClass();
        $textObj->type = 'text';
        $textObj->text = 'ok';

        foreach (['content' => [$textObj], 'stopReason' => 'end_turn'] as $prop => $val) {
            $p = $ref->getProperty($prop);
            $p->setValue($stub, $val);
        }
        $usage = \Anthropic\Messages\Usage::with(null, null, null, null, 10, 20, null, null, null, null);
        $p = $ref->getProperty('usage');
        $p->setValue($stub, $usage);
        return $stub;
    }

    protected function getClient(?string $userId = null): Client {
        $apiKey = $this->getApiKey($userId);
        if (!$apiKey) throw new \RuntimeException('No API key configured');
        return (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
    }
}

class ClaudeSDKServiceCapabilityTest extends TestCase {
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
        $this->cacheFactory = $this->createStub(ICacheFactory::class);
        $this->requestMetadata = $this->createStub(RequestMetadataService::class);
        $this->cacheFactory->method('createDistributed')->willReturnCallback(fn () => $this->cache);

        $this->config->method('getUserValue')->willReturn('');
        $this->config->method('getAppValue')
            ->willReturnCallback(fn($app, $key, $default) => match ($key) {
                'model' => ClaudeModels::OPUS_4_6,
                'max_tokens' => '4096',
                default => $default,
            });
    }

    public function testDynamicCapabilitiesFromModelInfo(): void {
        $this->cache = $this->createMock(ICache::class);

        // Cache miss → dynamic resolution
        $this->cache->method('get')->willReturn(null);
        $this->cache->expects($this->atLeastOnce())->method('set');

        $info = ModelInfo::with(
            id: ClaudeModels::OPUS_4_6,
            capabilities: [
                'batch' => ['supported' => true],
                'citations' => ['supported' => false],
                'code_execution' => ['supported' => false],
                'context_management' => ['supported' => false, 'strategies' => []],
                'effort' => [
                    'supported' => true,
                    'high' => ['supported' => true],
                    'low' => ['supported' => true],
                    'max' => ['supported' => true],
                    'medium' => ['supported' => true],
                ],
                'image_input' => ['supported' => true],
                'pdf_input' => ['supported' => true],
                'structured_outputs' => ['supported' => false],
                'thinking' => ['supported' => true, 'types' => ['adaptive' => ['supported' => true], 'enabled' => ['supported' => true]]],
            ],
            createdAt: new \DateTime(),
            deprecatedAt: null,
            displayName: 'Claude Opus 4.6',
            line: null,
            maxInputTokens: 200000,
            maxTokens: 128000,
            retiresAt: null,
        );

        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setRetrieveModelInfo($info);

        // Trigger buildRequestParams via ask()
        $result = $service->ask('test', '', 'testuser');
        $params = $service->lastCreateParams;

        // Thinking is opt-in (default off) — must be omitted without an override
        $this->assertArrayNotHasKey('thinking', $params);
        $this->assertArrayHasKey('outputConfig', $params);
        $this->assertEquals('high', $params['outputConfig']['effort']);
    }

    public function testContextWindowResolvedFromModelInfo(): void {
        $this->cache->method('get')->willReturn(null);
        $capturedCaps = null;
        $this->cache->method('set')->willReturnCallback(function ($key, $value) use (&$capturedCaps) {
            $capturedCaps = $value;
            return true;
        });

        $info = ModelInfo::with(
            id: ClaudeModels::OPUS_4_6,
            capabilities: [
                'batch' => ['supported' => true],
                'citations' => ['supported' => false],
                'code_execution' => ['supported' => false],
                'context_management' => ['supported' => false, 'strategies' => []],
                'effort' => [
                    'supported' => true,
                    'high' => ['supported' => true],
                    'low' => ['supported' => true],
                    'max' => ['supported' => true],
                    'medium' => ['supported' => true],
                ],
                'image_input' => ['supported' => true],
                'pdf_input' => ['supported' => true],
                'structured_outputs' => ['supported' => false],
                'thinking' => ['supported' => true, 'types' => ['adaptive' => ['supported' => true], 'enabled' => ['supported' => true]]],
            ],
            createdAt: new \DateTime(),
            deprecatedAt: null,
            displayName: 'Claude Opus 4.6',
            line: null,
            maxInputTokens: 1000000,
            maxTokens: 128000,
            retiresAt: null,
        );

        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setRetrieveModelInfo($info);
        $service->ask('test', '', 'testuser');

        $this->assertIsArray($capturedCaps);
        $this->assertEquals(1000000, $capturedCaps['context_window']);
    }

    public function testCacheHitSkipsApiCall(): void {
        $this->cache = $this->createMock(ICache::class);

        $cached = [
            'max_tokens' => 64000,
            'supports_thinking' => true,
            'supports_effort' => true,
        ];
        $this->cache->method('get')->willReturn($cached);
        // set() should not be called since we have a cache hit
        $this->cache->expects($this->never())->method('set');

        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->throwOnRetrieveModel(new \RuntimeException('should not be called'));

        $result = $service->ask('test', '', 'testuser');
        $this->assertArrayNotHasKey('error', $result);
    }

    public function testFallbackOnApiFailure(): void {
        $this->cache->method('get')->willReturn(null);

        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->throwOnRetrieveModel(new \RuntimeException('API unreachable'));

        // Should fall back to static values without error
        $result = $service->ask('test', '', 'testuser');
        $params = $service->lastCreateParams;

        // Static fallback: Opus 4.6 supports effort; thinking stays opt-in
        $this->assertArrayNotHasKey('thinking', $params);
        $this->assertArrayHasKey('outputConfig', $params);
    }

    public function testOpus47UsesXhighEffort(): void {
        $this->cache = $this->createMock(ICache::class);

        $this->cache->method('get')->willReturn(null);
        $this->cache->expects($this->atLeastOnce())->method('set');

        $this->config = $this->createStub(AppSettings::class);
        $this->config->method('getUserValue')->willReturn('');
        $this->config->method('getAppValue')
            ->willReturnCallback(fn($app, $key, $default) => match ($key) {
                'model' => ClaudeModels::OPUS_4_7,
                'max_tokens' => '4096',
                default => $default,
            });

        $info = ModelInfo::with(
            id: ClaudeModels::OPUS_4_7,
            capabilities: [
                'batch' => ['supported' => true],
                'citations' => ['supported' => false],
                'code_execution' => ['supported' => false],
                'context_management' => ['supported' => false, 'strategies' => []],
                'effort' => [
                    'supported' => true,
                    'high' => ['supported' => true],
                    'low' => ['supported' => true],
                    'max' => ['supported' => true],
                    'medium' => ['supported' => true],
                ],
                'image_input' => ['supported' => true],
                'pdf_input' => ['supported' => true],
                'structured_outputs' => ['supported' => false],
                'thinking' => ['supported' => true, 'types' => ['adaptive' => ['supported' => true], 'enabled' => ['supported' => true]]],
            ],
            createdAt: new \DateTime(),
            deprecatedAt: null,
            displayName: 'Claude Opus 4.7',
            line: null,
            maxInputTokens: 1000000,
            maxTokens: 128000,
            retiresAt: null,
        );

        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setRetrieveModelInfo($info);

        $service->ask('test', '', 'testuser');
        $params = $service->lastCreateParams;

        $this->assertArrayNotHasKey('thinking', $params);
        $this->assertEquals('xhigh', $params['outputConfig']['effort']);
    }

    public function testNonThinkingModelOmitsThinkingParams(): void {
        $this->cache->method('get')->willReturn(null);

        // Use Haiku which doesn't support thinking/effort
        $this->config = $this->createStub(AppSettings::class);
        $this->config->method('getUserValue')->willReturn('');
        $this->config->method('getAppValue')
            ->willReturnCallback(fn($app, $key, $default) => match ($key) {
                'model' => ClaudeModels::HAIKU_4_5,
                'max_tokens' => '4096',
                default => $default,
            });

        $info = ModelInfo::with(
            id: ClaudeModels::HAIKU_4_5,
            capabilities: [
                'batch' => ['supported' => true],
                'citations' => ['supported' => false],
                'code_execution' => ['supported' => false],
                'context_management' => ['supported' => false, 'strategies' => []],
                'effort' => [
                    'supported' => false,
                    'high' => ['supported' => false],
                    'low' => ['supported' => false],
                    'max' => ['supported' => false],
                    'medium' => ['supported' => false],
                ],
                'image_input' => ['supported' => true],
                'pdf_input' => ['supported' => true],
                'structured_outputs' => ['supported' => false],
                'thinking' => ['supported' => false, 'types' => ['adaptive' => ['supported' => false], 'enabled' => ['supported' => false]]],
            ],
            createdAt: new \DateTime(),
            deprecatedAt: null,
            displayName: 'Claude Haiku 4.5',
            line: null,
            maxInputTokens: 200000,
            maxTokens: 8192,
            retiresAt: null,
        );

        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->setRetrieveModelInfo($info);

        $result = $service->ask('test', '', 'testuser');
        $params = $service->lastCreateParams;

        $this->assertArrayNotHasKey('thinking', $params);
        $this->assertArrayNotHasKey('outputConfig', $params);
    }

    /** Build a service for a given model with cached caps and optional admin config. */
    private function makeServiceForModel(string $model, array $appConfig = [], bool $supportsEnabledThinking = true, array $userConfig = []): CapabilityTestableService {
        $config = $this->createStub(AppSettings::class);
        $config->method('getUserValue')
            ->willReturnCallback(fn($uid, $app, $key, $default = '') => $userConfig[$key] ?? $default);
        $config->method('getAppValue')
            ->willReturnCallback(fn($app, $key, $default) => match (true) {
                $key === 'model' => $model,
                $key === 'max_tokens' => '4096',
                array_key_exists($key, $appConfig) => $appConfig[$key],
                default => $default,
            });

        $this->cache->method('get')->willReturn([
            'max_tokens' => 64000,
            'context_window' => 200000,
            'supports_thinking' => true,
            'supports_thinking_enabled' => $supportsEnabledThinking,
            'supports_effort' => true,
        ]);

        return new CapabilityTestableService($config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
    }

    public function testEffortConversationOverrideWins(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_4_6, ['effort' => 'max']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['effort' => 'low']);
        $this->assertEquals('low', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testAdminEffortDefaultUsedWithoutOverride(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_4_6, ['effort' => 'max']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertEquals('max', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testInvalidAdminEffortFallsBackToModelDefault(): void {
        // xhigh is not allowed on Sonnet 4.6 → falls back to model default 'medium'
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_4_6, ['effort' => 'xhigh']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertEquals('medium', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testInvalidEffortOverrideFallsThroughToAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_4_6, ['effort' => 'high']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['effort' => 'xhigh']);
        $this->assertEquals('high', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testThinkingEnabledByAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking' => 'true']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertEquals(['type' => 'adaptive'], $service->lastCreateParams['thinking']);
    }

    public function testThinkingConversationOverrideBeatsAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking' => 'true']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking' => false]);
        $this->assertArrayNotHasKey('thinking', $service->lastCreateParams);
    }

    public function testThinkingEnabledViaConversationOverride(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking' => true]);
        $this->assertEquals(['type' => 'adaptive'], $service->lastCreateParams['thinking']);
    }

    public function testExplicitBudgetSwitchesThinkingToEnabledMode(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 2048]);
        $this->assertEquals(
            ['type' => 'enabled', 'budget_tokens' => 2048],
            $service->lastCreateParams['thinking']
        );
    }

    /** A budget implies thinking, so it does not need the adaptive toggle on as well. */
    public function testExplicitBudgetDoesNotNeedThinkingEnabled(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking' => 'false']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 2048]);
        $this->assertEquals(
            ['type' => 'enabled', 'budget_tokens' => 2048],
            $service->lastCreateParams['thinking']
        );
    }

    /** "Off" is the more specific instruction and must beat a budget. */
    public function testExplicitThinkingOffBeatsBudget(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking' => 'true']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', [
            'thinking' => false,
            'thinking_budget' => 2048,
        ]);
        $this->assertArrayNotHasKey('thinking', $service->lastCreateParams);
    }

    /** Opus 5 rejects {type: disabled} above effort high, so "off" caps the effort. */
    public function testOpus5ThinkingOffCapsEffortAtHigh(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking' => false, 'effort' => 'max']);
        $this->assertSame(['type' => 'disabled'], $service->lastCreateParams['thinking']);
        $this->assertSame('high', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testOpus5ThinkingOffKeepsLowerEffort(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking' => false, 'effort' => 'low']);
        $this->assertSame(['type' => 'disabled'], $service->lastCreateParams['thinking']);
        $this->assertSame('low', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testSonnet5ThinkingOffSendsDisabled(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['thinking' => 'off']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertSame(['type' => 'disabled'], $service->lastCreateParams['thinking']);
    }

    /** Opus 5.5 cannot stop thinking: never send {type: disabled}, keep the effort. */
    public function testOpus55ThinkingOffOmitsParam(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking' => false]);
        $this->assertArrayNotHasKey('thinking', $service->lastCreateParams);
        $this->assertSame('xhigh', $service->lastCreateParams['outputConfig']['effort']);
    }

    /** The legacy "false" admin value never sent anything; it must keep meaning auto. */
    public function testLegacyFalseAdminValueIsAuto(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['thinking' => 'false']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertArrayNotHasKey('thinking', $service->lastCreateParams);
    }

    public function testUserThinkingPreferenceBeatsAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['thinking' => 'on'], true, ['user_thinking' => 'off']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertSame(['type' => 'disabled'], $service->lastCreateParams['thinking']);
    }

    public function testConversationThinkingBeatsUserPreference(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, [], true, ['user_thinking' => 'off']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking' => true]);
        $this->assertSame(['type' => 'adaptive'], $service->lastCreateParams['thinking']);
    }

    public function testUserEffortPreferenceBeatsAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_4_6, ['effort' => 'max'], true, ['user_effort' => 'low']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertSame('low', $service->lastCreateParams['outputConfig']['effort']);
    }

    public function testTaskDefaultsApplyOnlyToTaskRequests(): void {
        $appConfig = ['effort' => 'high', 'task_effort' => 'low', 'thinking' => 'on', 'task_thinking' => 'off'];

        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, $appConfig);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['context' => 'task']);
        $this->assertSame('low', $service->lastCreateParams['outputConfig']['effort']);
        $this->assertSame(['type' => 'disabled'], $service->lastCreateParams['thinking']);

        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, $appConfig);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertSame('high', $service->lastCreateParams['outputConfig']['effort']);
        $this->assertSame(['type' => 'adaptive'], $service->lastCreateParams['thinking']);
    }

    public function testThinkingDisplayRequestsSummaries(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_display' => true]);
        $this->assertSame(['type' => 'adaptive', 'display' => 'summarized'], $service->lastCreateParams['thinking']);
    }

    public function testDescribeThinkingReportsCap(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5);
        $state = $service->describeThinking('testuser', ['thinking' => false, 'effort' => 'xhigh']);
        $this->assertSame(ClaudeModels::OPUS_5, $state['model']);
        $this->assertSame('off', $state['mode']);
        $this->assertSame('off', $state['state']);
        $this->assertSame('high', $state['effort']);
        $this->assertSame(['effort_capped'], $state['adjustments']);
        $this->assertFalse($state['always_on']);
    }

    public function testAdminBudgetDefaultUsedWithoutOverride(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking_budget' => '3000']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertEquals(
            ['type' => 'enabled', 'budget_tokens' => 3000],
            $service->lastCreateParams['thinking']
        );
    }

    public function testBudgetOverrideBeatsAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking_budget' => '3000']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 2048]);
        $this->assertEquals(
            ['type' => 'enabled', 'budget_tokens' => 2048],
            $service->lastCreateParams['thinking']
        );
    }

    /** One bad admin setting must not break every request on the instance. */
    public function testInvalidAdminBudgetIsIgnored(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, ['thinking_budget' => '12', 'thinking' => 'true']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertEquals(['type' => 'adaptive'], $service->lastCreateParams['thinking']);
    }

    /**
     * chat() reports every failure as an ['error' => …] array rather than
     * throwing, so a rejected budget must surface the reason there — and the
     * request must not be sent.
     */
    public function testBudgetBelowMinimumIsRejected(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5);
        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 500]);
        $this->assertStringContainsString('at least ' . ClaudeSDKService::MIN_THINKING_BUDGET, $result['error']);
        $this->assertNull($service->lastCreateParams);
    }

    /** max_tokens caps thinking and the reply together, so the budget must stay under it. */
    public function testBudgetAtOrAboveMaxTokensIsRejected(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5);
        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 4096]);
        $this->assertStringContainsString('below max_tokens', $result['error']);
        $this->assertNull($service->lastCreateParams);
    }

    public function testNonNumericBudgetIsRejected(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5);
        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 'lots']);
        $this->assertStringContainsString('must be an integer', $result['error']);
        $this->assertNull($service->lastCreateParams);
    }

    public function testBudgetRejectedOnAdaptiveOnlyModel(): void {
        $service = $this->makeServiceForModel(ClaudeModels::FABLE_5, [], false);
        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 2048]);
        $this->assertStringContainsString('does not support an explicit thinking budget', $result['error']);
        $this->assertNull($service->lastCreateParams);
    }

    /** Without a live capability answer we only claim adaptive, so a budget is refused. */
    public function testBudgetRejectedOnStaticFallback(): void {
        $this->cache->method('get')->willReturn(null);
        $service = new CapabilityTestableService($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata);
        $service->throwOnRetrieveModel(new \RuntimeException('offline'));

        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['thinking_budget' => 2048]);
        $this->assertStringContainsString('does not support an explicit thinking budget', $result['error']);
        $this->assertNull($service->lastCreateParams);
    }

    public function testCallCreateStreamForwardsTools(): void {
        // Guard: callCreateStream() must forward the tools parameter to the SDK,
        // otherwise streaming tool-calling silently degrades to tool-less behavior.
        $ref = new \ReflectionMethod(ClaudeSDKService::class, 'callCreateStream');
        $file = $ref->getFileName();
        $src = file_get_contents($file);
        $start = $ref->getStartLine() - 1;
        $end = $ref->getEndLine();
        $body = implode("\n", array_slice(explode("\n", $src), $start, $end - $start));

        $this->assertStringContainsString(
            "tools: \$params['tools'] ?? null",
            $body,
            'callCreateStream must forward tools to the SDK; see plan file stay-on-this-branch-imperative-fiddle.md change #1.'
        );
    }

    public function testErrorTypeIncludedInExceptionLogContext(): void {
        $this->cache->method('get')->willReturn([
            'max_tokens' => 64000,
            'supports_thinking' => false,
            'supports_effort' => false,
        ]);

        // Built the way the SDK builds it, from the response: the class comes
        // from the status, the error type from the body.
        $body = $this->createStub(\Psr\Http\Message\StreamInterface::class);
        $body->method('__toString')->willReturn('{"type":"error","error":{"type":"rate_limit_error","message":"rate limited"}}');
        $response = $this->createStub(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(429);
        $response->method('getBody')->willReturn($body);
        $e = \Anthropic\Core\Exceptions\APIStatusException::from(
            request: $this->createStub(\Psr\Http\Message\RequestInterface::class),
            response: $response,
        );
        $this->assertInstanceOf(RateLimitException::class, $e);

        $capturedCtx = null;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())
            ->method('error')
            ->willReturnCallback(function ($msg, $ctx) use (&$capturedCtx) {
                if (str_contains($msg, 'Rate limit')) {
                    $capturedCtx = $ctx;
                }
            });

        $service = new class($this->config, $logger, $this->credentials, $this->cacheFactory, $this->requestMetadata, $e) extends ClaudeSDKService {
            public function __construct($cfg, $log, $cred, $cf, $meta, private \Throwable $toThrow) {
                parent::__construct($cfg, $log, $cred, $cf, $meta);
            }
            protected function callCreate(\Anthropic\Core\BaseClient $client, array $params): \Anthropic\Messages\Message {
                throw $this->toThrow;
            }
            protected function getClient(?string $userId = null): Client {
                return (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
            }
        };

        $result = $service->ask('test', '', 'testuser');

        $this->assertArrayHasKey('error', $result);
        $this->assertNotNull($capturedCtx, 'Rate limit error should have been logged');
        $this->assertArrayHasKey('error_type', $capturedCtx);
        $this->assertEquals('rate_limit_error', $capturedCtx['error_type']);
    }

    /**
     * A refusal is an HTTP 200 with stop_reason "refusal". It becomes an
     * error result carrying the category, and the partial output is dropped.
     */
    public function testRefusalBecomesAnErrorResult(): void {
        $this->cache->method('get')->willReturn([
            'max_tokens' => 64000,
            'supports_thinking' => false,
            'supports_effort' => false,
        ]);

        $logger = $this->createStub(LoggerInterface::class);
        $refusal = RefusalStopDetails::with('cyber', 'I cannot help with that.');

        $service = new class($this->config, $logger, $this->credentials, $this->cacheFactory, $this->requestMetadata, $refusal) extends ClaudeSDKService {
            public function __construct($cfg, $log, $cred, $cf, $meta, private RefusalStopDetails $refusal) {
                parent::__construct($cfg, $log, $cred, $cf, $meta);
            }
            protected function callCreate(\Anthropic\Core\BaseClient $client, array $params): \Anthropic\Messages\Message {
                $stub = (new \ReflectionClass(\Anthropic\Messages\Message::class))->newInstanceWithoutConstructor();
                $ref = new \ReflectionClass($stub);
                $textObj = new \stdClass();
                $textObj->type = 'text';
                $textObj->text = 'Partial answer that must not be kept';
                foreach (['content' => [$textObj], 'model' => 'claude-opus-5', 'stopReason' => 'refusal', 'stopDetails' => $this->refusal] as $prop => $val) {
                    $p = $ref->getProperty($prop);
                    $p->setValue($stub, $val);
                }
                $usage = \Anthropic\Messages\Usage::with(null, null, null, null, 10, 5, null, null, null, null);
                $p = $ref->getProperty('usage');
                $p->setValue($stub, $usage);
                return $stub;
            }
            protected function getClient(?string $userId = null): Client {
                return (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
            }
        };

        $result = $service->ask('test', '', 'testuser');

        $this->assertArrayNotHasKey('response', $result);
        $this->assertSame('I cannot help with that.', $result['error']);
        $this->assertSame('refused', $result['error_type']);
        $this->assertSame('cyber', $result['refusal_category']);
        // Some refusals are billed, so the usage travels with the error.
        $this->assertSame(10, $result['usage']['input_tokens']);
    }

    /** An answer that never matched the schema is an error, so its cut-off JSON is not parsed. */
    public function testSchemaEnforcementFailureBecomesAnErrorResult(): void {
        $this->cache->method('get')->willReturn([
            'max_tokens' => 64000,
            'supports_thinking' => false,
            'supports_effort' => false,
        ]);
        $logger = $this->createStub(LoggerInterface::class);
        $service = new class($this->config, $logger, $this->credentials, $this->cacheFactory, $this->requestMetadata) extends ClaudeSDKService {
            protected function callCreate(\Anthropic\Core\BaseClient $client, array $params): \Anthropic\Messages\Message {
                $stub = (new \ReflectionClass(\Anthropic\Messages\Message::class))->newInstanceWithoutConstructor();
                $ref = new \ReflectionClass($stub);
                $text = (object)['type' => 'text', 'text' => '{"amount": 1'];
                $usage = \Anthropic\Messages\Usage::with(null, null, null, null, 10, 5, null, null, null, null);
                foreach (['content' => [$text], 'model' => 'claude-sonnet-5-6', 'stopReason' => 'schema_enforcement_failed', 'usage' => $usage] as $prop => $val) {
                    $ref->getProperty($prop)->setValue($stub, $val);
                }
                return $stub;
            }
            protected function getClient(?string $userId = null): Client {
                return (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
            }
        };

        $result = $service->ask('test', '', 'testuser');

        $this->assertArrayNotHasKey('response', $result);
        $this->assertSame('errored', $result['error_type']);
        $this->assertSame(10, $result['usage']['input_tokens']);
    }

    public function testUsageIncludesCacheTokens(): void {
        $this->cache->method('get')->willReturn([
            'max_tokens' => 128000,
            'supports_thinking' => false,
            'supports_effort' => false,
        ]);

        $service = new class($this->config, $this->logger, $this->credentials, $this->cacheFactory, $this->requestMetadata) extends ClaudeSDKService {
            public ?array $lastCreateParams = null;
            protected function callCreate(\Anthropic\Core\BaseClient $client, array $params): \Anthropic\Messages\Message {
                $this->lastCreateParams = $params;
                $stub = (new \ReflectionClass(\Anthropic\Messages\Message::class))->newInstanceWithoutConstructor();
                $ref  = new \ReflectionClass($stub);
                $textObj = new \stdClass();
                $textObj->type = 'text';
                $textObj->text = 'response';
                foreach (['content' => [$textObj], 'stopReason' => 'end_turn'] as $prop => $val) {
                    $p = $ref->getProperty($prop);
                    $p->setValue($stub, $val);
                }
                $usage = \Anthropic\Messages\Usage::with(null, 50, 200, 'us', 100, 30, null, null, 'standard', null);
                $p = $ref->getProperty('usage');
                $p->setValue($stub, $usage);
                return $stub;
            }
            protected function getClient(?string $userId = null): Client {
                $apiKey = $this->getApiKey($userId);
                if (!$apiKey) throw new \RuntimeException('No API key configured');
                return (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
            }
        };

        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');

        $this->assertArrayHasKey('usage', $result);
        $this->assertEquals(50, $result['usage']['cache_creation_tokens']);
        $this->assertEquals(200, $result['usage']['cache_read_tokens']);
        $this->assertEquals(100, $result['usage']['input_tokens']);
        $this->assertEquals(30, $result['usage']['output_tokens']);
    }

    // ── service_tier ──────────────────────────────────────────────────────

    public function testServiceTierOmittedByDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertArrayNotHasKey('service_tier', $service->lastCreateParams);
    }

    public function testAdminServiceTierDefaultIsSent(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['service_tier' => 'standard_only']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertSame('standard_only', $service->lastCreateParams['service_tier']);
    }

    public function testServiceTierOverrideWinsOverAdminDefault(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['service_tier' => 'standard_only']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['service_tier' => 'auto']);
        $this->assertSame('auto', $service->lastCreateParams['service_tier']);
    }

    /**
     * A tier the API would reject is dropped rather than throwing: the caller
     * cannot act on the error, and losing priority capacity beats losing the
     * whole request.
     */
    public function testInvalidServiceTierFallsThrough(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['service_tier' => 'standard_only']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['service_tier' => 'priority']);
        $this->assertSame('standard_only', $service->lastCreateParams['service_tier']);
    }

    public function testInvalidAdminServiceTierIsIgnored(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['service_tier' => 'nonsense']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertArrayNotHasKey('service_tier', $service->lastCreateParams);
    }

    // ── fast mode ─────────────────────────────────────────────────────────

    public function testFastModeSetsParamHeaderAndBody(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5, ['server_fallback' => '0']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['speed' => true]);

        $this->assertSame('fast', $service->lastCreateParams['speed']);
        // The GA create() has no speed argument, so it has to travel as an
        // extra body param alongside its beta flag.
        $this->assertSame(['speed' => 'fast'], $service->lastRequestOptions['extraBodyParams']);
        $this->assertSame('fast-mode-2026-02-01', $service->lastRequestOptions['extraHeaders']['anthropic-beta']);
    }

    public function testFastModeOffIsNotSerialisedAsStandard(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5, ['speed_fast' => 'true', 'server_fallback' => '0']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['speed' => false]);

        $this->assertArrayNotHasKey('speed', $service->lastCreateParams);
        $this->assertNull($service->lastRequestOptions);
    }

    public function testFastModeAdminDefaultApplies(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5_5, ['speed_fast' => 'true']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertSame('fast', $service->lastCreateParams['speed']);
    }

    /** The API answers `speed: fast` on these with an error, so the admin default must not send it. */
    public function testFastModeAdminDefaultIsNotSentToModelsWithoutIt(): void {
        foreach ([ClaudeModels::OPUS_4_8, ClaudeModels::OPUS_5_6] as $model) {
            $service = $this->makeServiceForModel($model, ['speed_fast' => 'true']);
            $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
            $this->assertArrayNotHasKey('speed', $service->lastCreateParams, $model);
        }
    }

    /**
     * An explicit request for something the model cannot do is an error. The
     * public entry points turn it into an error result rather than letting it
     * escape, the same way an unsupported thinking budget does.
     */
    public function testFastModeOverrideOnUnsupportedModelFails(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5);
        $result = $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser', ['speed' => true]);
        $this->assertStringContainsString('does not support fast mode', $result['error']);
        $this->assertNull($service->lastCreateParams);
    }

    /** The same as an admin default is dropped, so one setting cannot break every request. */
    public function testFastModeAdminDefaultOnUnsupportedModelIsIgnored(): void {
        $service = $this->makeServiceForModel(ClaudeModels::SONNET_5, ['speed_fast' => 'true']);
        $service->chat([['role' => 'user', 'content' => 'Hi']], null, 'testuser');
        $this->assertArrayNotHasKey('speed', $service->lastCreateParams);
    }

    /** The Files API is GA, so a file_id beside fast mode adds no second beta flag. */
    public function testFileIdBesideFastModeSendsOnlyTheFastModeBeta(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5, ['server_fallback' => '0']);
        $service->chat([[
            'role' => 'user',
            'content' => [['type' => 'document', 'source' => ['type' => 'file', 'file_id' => 'file_123']]],
        ]], null, 'testuser', ['speed' => true]);

        $this->assertSame('fast-mode-2026-02-01', $service->lastRequestOptions['extraHeaders']['anthropic-beta']);
    }

    public function testFileIdAloneCarriesNoRequestOptions(): void {
        $service = $this->makeServiceForModel(ClaudeModels::OPUS_5, ['server_fallback' => '0']);
        $service->chat([[
            'role' => 'user',
            'content' => [['type' => 'document', 'source' => ['type' => 'file', 'file_id' => 'file_123']]],
        ]], null, 'testuser');

        $this->assertNull($service->lastRequestOptions);
    }
}
