<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\DeepSeekModels;
use OCA\AIquila\Service\Provider\DeepSeekProvider;
use OCA\AIquila\Service\Provider\ProviderProbe;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCA\AIquila\Service\AppSettings;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

class DeepSeekProviderTest extends TestCase {
    private $clientService;
    private $client;
    private $config;
    private $credentials;
    private $logger;
    private DeepSeekProvider $provider;

    protected function setUp(): void {
        $this->clientService = $this->createStub(IClientService::class);
        $this->client        = $this->createStub(IClient::class);
        $this->config        = $this->createStub(AppSettings::class);
        $this->credentials   = $this->createStub(CredentialService::class);
        $this->logger        = $this->createStub(LoggerInterface::class);

        $this->clientService->method('newClient')->willReturnCallback(fn () => $this->client);
        $this->credentials->method('getApiKey')->willReturn('test-key');
        $this->config->method('getAppValue')->willReturnArgument(2);
        $this->config->method('getUserValue')->willReturn('');

        $this->provider = new DeepSeekProvider(
            $this->clientService,
            $this->config,
            $this->credentials,
            $this->logger
        );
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
        $this->assertSame('deepseek', $this->provider->getId());
        $this->assertSame('DeepSeek', $this->provider->getLabel());
        $this->assertFalse($this->provider->supportsNativeMcp());
    }

    /**
     * DeepSeek publishes no audio or image endpoint, so it says so rather than
     * pretending — the same {error: string} shape every other call uses.
     */
    public function testNonTextModalitiesAreDeclaredUnsupportedAndNeverCallTheApi(): void {
        $this->client = $this->createMock(IClient::class);
        $capabilities = $this->provider->getCapabilities();
        $this->assertFalse($capabilities['audio_in']);
        $this->assertFalse($capabilities['audio_out']);
        $this->assertFalse($capabilities['image_out']);

        $this->client->expects($this->never())->method('post');
        $this->assertSame(['error' => 'DeepSeek cannot transcribe audio.'], $this->provider->transcribeAudio('raw', 'audio/mpeg', 'a.mp3', 'u'));
        $this->assertSame(['error' => 'DeepSeek cannot generate speech.'], $this->provider->synthesizeSpeech('hi', 'u'));
        $this->assertSame(['error' => 'DeepSeek cannot generate images.'], $this->provider->generateImages('a cat', 1, 'u'));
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

    public function testImageInputIsRejected(): void {
        $result = $this->provider->askWithImage('describe', 'AAAA', 'image/png', 'u');
        $this->assertArrayHasKey('error', $result);
    }

    public function testChatTranslatesSystemAndDropsImageBlocksForATextOnlyModel(): void {
        $captured = null;
        $this->config = $this->createStub(AppSettings::class);
        $this->config->method('getUserValue')->willReturn('');
        $this->config->method('getAppValue')->willReturnCallback(fn($app, $key, $default) => $key === 'model_deepseek' ? 'deepseek-v4-pro' : $default);
        $this->provider = new DeepSeekProvider($this->clientService, $this->config, $this->credentials, $this->logger);
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AAAA']],
                ['type' => 'text', 'text' => 'describe'],
            ],
        ]];
        $this->provider->chat($messages, 'You are helpful', 'u');

        $this->assertSame('system', $captured['messages'][0]['role']);
        $this->assertSame('You are helpful', $captured['messages'][0]['content']);
        // Image dropped; only the text survives flattened to a string.
        $this->assertSame('describe', $captured['messages'][1]['content']);
    }

    public function testReasonerModelOmitsSamplingParams(): void {
        $captured = null;
        $this->config = $this->createStub(AppSettings::class);
        $this->config->method('getUserValue')->willReturn('');
        $this->config->method('getAppValue')->willReturnCallback(
            fn($app, $key, $default) => $key === 'model_deepseek' ? 'deepseek-v4-pro' : $default
        );
        $provider = new DeepSeekProvider($this->clientService, $this->config, $this->credentials, $this->logger);
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u', ['temperature' => 0.5, 'top_p' => 0.9]);

        $this->assertSame('deepseek-v4-pro', $captured['model']);
        $this->assertArrayNotHasKey('temperature', $captured);
        $this->assertArrayNotHasKey('top_p', $captured);
    }

    public function testThinkingOffForwardsSamplingParams(): void {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });

        $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u', ['temperature' => 0.5, 'thinking' => false]);

        $this->assertSame(0.5, $captured['temperature']);
    }

    // ── Thinking and effort ─────────────────────────────────────────────────

    /**
     * A provider whose settings are $app (admin) and $user (personal), and
     * whose /models answers with $listing.
     *
     * @param array<string, string> $app
     * @param array<string, string> $user
     */
    private function configured(array $app = [], array $user = [], ?array $listing = null): DeepSeekProvider {
        $this->config = $this->createStub(AppSettings::class);
        $this->config->method('getAppValue')->willReturnCallback(fn($a, $key, $default) => $app[$key] ?? $default);
        $this->config->method('getUserValue')->willReturnCallback(fn($u, $a, $key, $default) => $user[$key] ?? $default);
        $this->client->method('get')->willReturn($this->jsonResponse($listing ?? self::listing()));
        return new DeepSeekProvider($this->clientService, $this->config, $this->credentials, $this->logger);
    }

    /** The body of the one chat request $provider sends for $options. */
    private function sentBody(DeepSeekProvider $provider, array $options = []): array {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });
        $provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u', $options);
        return $captured;
    }

    /** Nothing set: neither field goes out, so DeepSeek's own default applies. */
    public function testDefaultsSendNeitherThinkingNorEffort(): void {
        $body = $this->sentBody($this->configured());

        $this->assertArrayNotHasKey('thinking', $body);
        $this->assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function testAdminEffortIsSentWithoutForcingThinking(): void {
        $body = $this->sentBody($this->configured(['effort_deepseek' => 'max']));

        $this->assertSame('max', $body['reasoning_effort']);
        $this->assertArrayNotHasKey('thinking', $body);
    }

    public function testUserSettingsOverrideTheAdminOnes(): void {
        $body = $this->sentBody($this->configured(
            ['effort_deepseek' => 'max', 'thinking_deepseek' => 'off'],
            ['user_effort_deepseek' => 'low', 'user_thinking_deepseek' => 'on'],
        ));

        $this->assertSame(['type' => 'enabled'], $body['thinking']);
        $this->assertSame('low', $body['reasoning_effort']);
    }

    /** The conversation's /thinking and /effort win over every setting (#611). */
    public function testConversationOverridesWin(): void {
        $provider = $this->configured(['effort_deepseek' => 'max'], ['user_thinking_deepseek' => 'off']);

        $body = $this->sentBody($provider, ['thinking' => true, 'effort' => 'low']);

        $this->assertSame(['type' => 'enabled'], $body['thinking']);
        $this->assertSame('low', $body['reasoning_effort']);
    }

    /** `thinking.type` takes precedence, so no effort is sent alongside "disabled". */
    public function testThinkingOffSendsDisabledAndNoEffort(): void {
        $body = $this->sentBody($this->configured(['thinking_deepseek' => 'off', 'effort_deepseek' => 'max']));

        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertArrayNotHasKey('reasoning_effort', $body);
    }

    /** The levels come from the listing, not a static table. */
    public function testEffortTheListingDoesNotOfferIsNotSent(): void {
        $listing = self::listing();
        $listing['data'][0]['effort'] = ['supported_levels' => ['high'], 'default_level' => 'high'];

        $body = $this->sentBody($this->configured(['effort_deepseek' => 'low'], [], $listing));

        $this->assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function testEffortLevelsAreReadFromTheListing(): void {
        $listing = self::listing();
        $listing['data'][1]['effort'] = ['supported_levels' => ['none', 'low', 'ultra']];

        $map = DeepSeekProvider::effortLevels($listing['data']);

        $this->assertSame(['levels' => ['low', 'high', 'max'], 'default' => 'high'], $map['deepseek-flash']);
        $this->assertSame(['levels' => ['low', 'ultra'], 'default' => null], $map['deepseek-v4-pro']);
    }

    public function testProfileAndSettingsFollowTheListing(): void {
        $listing = self::listing();
        $listing['data'][1]['effort'] = ['supported_levels' => ['low', 'ultra'], 'default_level' => 'ultra'];
        $provider = $this->configured([], [], $listing);

        $profile = $provider->getThinkingProfile('deepseek-v4-pro');
        $this->assertSame('adaptive_by_default', $profile['thinking']);
        $this->assertTrue($profile['can_disable']);
        $this->assertSame(['low', 'ultra'], $profile['efforts']);
        $this->assertSame('ultra', $profile['default_effort']);
        $this->assertSame(['low', 'ultra'], $provider->getAllowedEfforts('deepseek-v4-pro'));
        $this->assertTrue($provider->getCapabilities()['effort']);

        $fields = array_column($provider->getSettingsSchema(), null, 'id');
        $this->assertSame(['', 'low', 'high', 'max', 'ultra'], $fields['effort']['options']);
        $this->assertSame('user_effort_deepseek', $fields['effort']['user_key']);
        $this->assertSame(['', 'on', 'off'], $fields['thinking']['options']);
        $this->assertSame('user_thinking_deepseek', $fields['thinking']['user_key']);
    }

    public function testDocumentedModelsFallBackToTheRegistryWithoutAListing(): void {
        $this->client->method('get')->willThrowException(new \RuntimeException('down'));

        $profile = $this->provider->getThinkingProfile('deepseek-flash');

        $this->assertSame(['low', 'high', 'max'], $profile['efforts']);
        $this->assertSame('high', $profile['default_effort']);
        $this->assertSame([], $this->provider->getAllowedEfforts('some-other-model'));
    }

    public function testDescribeThinkingReportsWhatTheRequestRunsAt(): void {
        $provider = $this->configured();

        $auto = $provider->describeThinking('u');
        $this->assertSame('auto', $auto['mode']);
        $this->assertSame('on', $auto['state']);
        $this->assertSame('high', $auto['effort'], 'the server default when nothing is chosen');

        $off = $provider->describeThinking('u', ['thinking' => false, 'effort' => 'max']);
        $this->assertSame('off', $off['mode']);
        $this->assertSame('off', $off['state']);
        $this->assertNull($off['effort']);

        $this->assertSame('max', $provider->describeThinking('u', ['effort' => 'max'])['effort']);
    }

    /**
     * With tools, DeepSeek answers 400 unless each assistant turn of the loop
     * carries its reasoning_content back
     * (https://api-docs.deepseek.com/guides/thinking_mode).
     */
    public function testToolLoopPassesReasoningBack(): void {
        $bodies = [];
        $responses = [
            $this->jsonResponse(['choices' => [[
                'message' => ['content' => '', 'reasoning_content' => 'I should list.', 'tool_calls' => [[
                    'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'list_files', 'arguments' => '{}'],
                ]]],
                'finish_reason' => 'tool_calls',
            ]]]),
            $this->jsonResponse(['choices' => [['message' => ['content' => 'Done.'], 'finish_reason' => 'stop']]]),
        ];
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$responses, &$bodies) {
            $bodies[] = json_decode($opts['body'], true);
            return array_shift($responses);
        });
        $tools = [['name' => 'list_files', 'description' => 'List', 'input_schema' => ['type' => 'object']]];

        $result = $this->provider->chatWithTools([['role' => 'user', 'content' => 'list']], $tools, fn() => ['content' => 'a.txt'], null, 'u');

        $assistant = $bodies[1]['messages'][1];
        $this->assertSame('assistant', $assistant['role']);
        $this->assertSame('I should list.', $assistant['reasoning_content']);
        $this->assertSame('Done.', $result['response']);
        $this->assertSame('I should list.', \OCA\AIquila\Service\ToolTrace::decode(\OCA\AIquila\Service\ToolTrace::encode($result['tool_trace']), true)[0]['reasoning_content'], 'stored with the trace');
    }

    /** The answer's own reasoning comes back for storage, so later turns can send it. */
    public function testToolLoopReturnsTheAnswersReasoning(): void {
        $this->client->method('post')->willReturn($this->jsonResponse(['choices' => [[
            'message' => ['content' => 'Hi.', 'reasoning_content' => 'Greet back.'],
            'finish_reason' => 'stop',
        ]]]));
        $tools = [['name' => 'list_files', 'description' => 'List', 'input_schema' => ['type' => 'object']]];

        $result = $this->provider->chatWithTools([['role' => 'user', 'content' => 'hi']], $tools, fn() => [], null, 'u');

        $this->assertSame('Greet back.', $result['reasoning_content']);
    }

    public function testStreamingDoneCarriesTheAnswersReasoning(): void {
        $this->client->method('post')->willReturn($this->sseResponse(
            "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"Greet \"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"back.\"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"Hi.\"},\"finish_reason\":\"stop\"}]}\ndata: [DONE]\n"
        ));
        $tools = [['name' => 'list_files', 'description' => 'List', 'input_schema' => ['type' => 'object']]];

        $events = iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], $tools, fn() => [], null, 'u'), false);
        $done = array_values(array_filter($events, fn($e) => $e['type'] === 'done'))[0];

        $this->assertSame('Greet back.', $done['reasoning_content']);
    }

    /** The body of the one tool request $provider sends for $messages. */
    private function sentToolBody(DeepSeekProvider $provider, array $messages, array $options = []): array {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });
        $tools = [['name' => 'list_files', 'description' => 'List', 'input_schema' => ['type' => 'object']]];
        $provider->chatWithTools($messages, $tools, fn() => [], null, 'u', $options);
        return $captured;
    }

    /**
     * "the reasoning_content must be fully passed back to the API in all
     * subsequent requests — even for turns where the model did not perform a
     * tool call" (https://api-docs.deepseek.com/guides/thinking_mode).
     */
    public function testEarlierTurnsReasoningIsSentBackWithTools(): void {
        $body = $this->sentToolBody($this->configured(['effort_deepseek' => 'max']), [
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'assistant', 'content' => 'Hi.', 'reasoning_content' => 'Greet back.'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'list']]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Listed.']], 'reasoning_content' => 'Done listing.'],
            ['role' => 'user', 'content' => 'again'],
        ]);

        $this->assertSame('Greet back.', $body['messages'][1]['reasoning_content']);
        $this->assertSame('Done listing.', $body['messages'][3]['reasoning_content']);
        $this->assertArrayNotHasKey('reasoning_content', $body['messages'][0], 'only assistant turns');
        $this->assertArrayNotHasKey('thinking', $body, 'thinking stays at the default');
        $this->assertSame('max', $body['reasoning_effort']);
    }

    /** An earlier assistant turn with no reasoning to send back: thinking off, not a 400. */
    public function testTurnWithoutReasoningTurnsThinkingOffWithTools(): void {
        $body = $this->sentToolBody($this->configured(['effort_deepseek' => 'max', 'thinking_deepseek' => 'on']), [
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'assistant', 'content' => 'Hi from another provider.'],
            ['role' => 'user', 'content' => 'list'],
        ], ['temperature' => 0.3]);

        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertArrayNotHasKey('reasoning_effort', $body);
        $this->assertSame(0.3, $body['temperature'], 'sampling params go out with thinking off');
    }

    /** Without tools DeepSeek ignores earlier reasoning, so nothing changes. */
    public function testTurnWithoutReasoningKeepsThinkingWithoutTools(): void {
        $captured = null;
        $provider = $this->configured(['thinking_deepseek' => 'on']);
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]);
        });

        $provider->chat([['role' => 'user', 'content' => 'hi'], ['role' => 'assistant', 'content' => 'Hi.'], ['role' => 'user', 'content' => 'more']], null, 'u');

        $this->assertSame(['type' => 'enabled'], $captured['thinking']);
    }

    public function testHasTurnWithoutReasoning(): void {
        $this->assertFalse(DeepSeekProvider::hasTurnWithoutReasoning([['role' => 'user', 'content' => 'hi']]));
        $this->assertFalse(DeepSeekProvider::hasTurnWithoutReasoning([['role' => 'assistant', 'content' => 'a', 'reasoning_content' => 'r']]));
        $this->assertTrue(DeepSeekProvider::hasTurnWithoutReasoning([['role' => 'assistant', 'content' => 'a', 'reasoning_content' => '']]));
        $this->assertTrue(DeepSeekProvider::hasTurnWithoutReasoning([['role' => 'assistant', 'content' => 'a']]));
    }

    public function testStreamingToolLoopPassesReasoningBack(): void {
        $bodies = [];
        $responses = [
            $this->sseResponse(
                "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"Need \"}}]}\n"
                . "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"files.\"}}]}\n"
                . "data: {\"choices\":[{\"delta\":{\"tool_calls\":[{\"index\":0,\"id\":\"call_1\",\"function\":{\"name\":\"list_files\",\"arguments\":\"{}\"}}]},\"finish_reason\":\"tool_calls\"}]}\n"
                . "data: [DONE]\n"
            ),
            $this->sseResponse("data: {\"choices\":[{\"delta\":{\"content\":\"Done.\"},\"finish_reason\":\"stop\"}]}\ndata: [DONE]\n"),
        ];
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$responses, &$bodies) {
            $bodies[] = json_decode($opts['body'], true);
            return array_shift($responses);
        });
        $tools = [['name' => 'list_files', 'description' => 'List', 'input_schema' => ['type' => 'object']]];

        iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'list']], $tools, fn() => ['content' => 'a.txt'], null, 'u'), false);

        $this->assertSame('Need files.', $bodies[1]['messages'][1]['reasoning_content']);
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

    public function testToolsAreTranslatedToFunctionShape(): void {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'done'], 'finish_reason' => 'stop']]]);
        });

        $tools = [['name' => 'search', 'description' => 'Search', 'input_schema' => ['type' => 'object', 'properties' => []]]];
        $this->provider->chatWithTools([['role' => 'user', 'content' => 'q']], $tools, fn() => [], null, 'u');

        $this->assertSame('function', $captured['tools'][0]['type']);
        $this->assertSame('search', $captured['tools'][0]['function']['name']);
        $this->assertSame('auto', $captured['tool_choice']);
    }

    /**
     * The model calls a tool without arguments (`"{}"`, or nothing at all).
     * Decoded, that is `[]`; the replay on the next request must send the
     * JSON text of an object, `"{}"`, not `"[]"`.
     */
    public function testArgumentlessToolCallReplaysAsAnEmptyObject(): void {
        $bodies = [];
        $responses = [
            $this->jsonResponse([
                'choices' => [[
                    'message' => ['content' => '', 'tool_calls' => [
                        ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_local_time', 'arguments' => '{}']],
                        ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'system_status', 'arguments' => '']],
                    ]],
                    'finish_reason' => 'tool_calls',
                ]],
            ]),
            $this->jsonResponse(['choices' => [['message' => ['content' => 'Noon.'], 'finish_reason' => 'stop']]]),
        ];
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$responses, &$bodies) {
            $bodies[] = $opts['body'];
            return array_shift($responses);
        });

        $inputs = [];
        $executor = function (string $name, array $input) use (&$inputs): array {
            $inputs[] = $input;
            return ['content' => [['type' => 'text', 'text' => 'ok']]];
        };
        $tools = [
            ['name' => 'get_local_time', 'description' => '', 'input_schema' => ['type' => 'object']],
            ['name' => 'system_status', 'description' => '', 'input_schema' => ['type' => 'object']],
        ];
        $this->provider->chatWithTools([['role' => 'user', 'content' => 'time?']], $tools, $executor, null, 'u');

        $this->assertSame([[], []], $inputs);
        $this->assertCount(2, $bodies);
        $this->assertSame(2, substr_count($bodies[1], '"arguments":"{}"'));
        $this->assertStringNotContainsString('"arguments":"[]"', $bodies[1]);
    }

    /**
     * Tool schemas arrive decoded into PHP arrays; the request must carry
     * their empty objects as `{}`, or a validating gateway rejects it.
     */
    public function testEmptySchemaObjectsReachTheApiAsObjects(): void {
        $body = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$body) {
            $body = $opts['body'];
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'done'], 'finish_reason' => 'stop']]]);
        });

        $schema = json_decode('{"type":"object","properties":{"headers":{"type":"object","additionalProperties":{}}}}', true);
        $tools = [
            ['name' => 'close', 'description' => '', 'input_schema' => ['type' => 'object', 'properties' => []]],
            ['name' => 'scrape', 'description' => '', 'input_schema' => $schema],
            ['name' => 'bare', 'description' => '', 'input_schema' => []],
        ];
        $this->provider->chatWithTools([['role' => 'user', 'content' => 'q']], $tools, fn() => [], null, 'u');

        $this->assertStringContainsString('"name":"close","description":"","parameters":{"type":"object","properties":{}}', $body);
        $this->assertStringContainsString('"parameters":{"type":"object","properties":{"headers":{"type":"object","additionalProperties":{}}}}', $body);
        $this->assertStringContainsString('"name":"bare","description":"","parameters":{"type":"object","properties":{}}', $body);
        $this->assertStringNotContainsString('[]', $body);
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

    public function testStreamingDropsReasoningContent(): void {
        $sse = "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"thinking...\"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"Answer\"},\"finish_reason\":\"stop\"}]}\n"
            . "data: [DONE]\n";
        $this->client->method('post')->willReturn($this->sseResponse($sse));

        $events = iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => [], null, 'u'));

        $textDeltas = array_values(array_filter($events, fn($e) => $e['type'] === 'text_delta'));
        $this->assertCount(1, $textDeltas);
        $this->assertSame('Answer', $textDeltas[0]['text']);
    }

    public function testNativeMcpYieldsError(): void {
        $events = iterator_to_array($this->provider->chatWithNativeMcp(
            [['role' => 'user', 'content' => 'hi']],
            [['type' => 'connector', 'connector_id' => 'c1']],
            null,
            'u',
        ));
        $this->assertSame('error', $events[0]['type']);

        $collected = $this->provider->chatWithNativeMcpCollect([['role' => 'user', 'content' => 'hi']], [], null, 'u');
        $this->assertArrayHasKey('error', $collected);
    }

    public function testListModels(): void {
        $this->client->method('get')->willReturn($this->jsonResponse(self::listing()));

        $this->assertSame(['deepseek-flash', 'deepseek-v4-pro'], $this->provider->listModels('u'));
    }

    /** The documented example response (fixtures/deepseek-models/). */
    private static function listing(): array {
        return json_decode((string)file_get_contents(__DIR__ . '/../fixtures/deepseek-models/models.json'), true);
    }

    public function testCatalogLabelsModelsAndReadsVisionFromInputModalities(): void {
        $catalog = DeepSeekProvider::deepSeekCatalog(self::listing()['data'], 'DeepSeek');
        $flash = $catalog->find('deepseek-flash');
        $this->assertSame('ok', $flash?->status);
        $this->assertSame('DeepSeek-V4.1-Flash', $flash?->label);
        $this->assertTrue($flash?->vision);
        $this->assertFalse($catalog->find('deepseek-v4-pro')?->vision);
    }

    public function testCatalogExplainsTheDiscontinuedNames(): void {
        $catalog = DeepSeekProvider::deepSeekCatalog(self::listing()['data'], 'DeepSeek');
        $this->assertNotContains('deepseek-chat', $catalog->ids());
        $this->assertSame(
            'deepseek-chat was retired on 2026-07-24. Requests to it fail. Pick deepseek-flash.',
            $catalog->assess('deepseek-chat')?->message,
        );
    }

    public function testCatalogDoesNotGuessAtAnEntryWithoutMetadata(): void {
        $catalog = DeepSeekProvider::deepSeekCatalog([['id' => 'deepseek-next']], 'DeepSeek');
        $this->assertSame(
            'deepseek-next is not verified: DeepSeek listed it without its modalities, and AIquila does not know it.',
            $catalog->find('deepseek-next')?->message,
        );
    }

    public function testCatalogRefusesAModelWithoutTextOutput(): void {
        $catalog = DeepSeekProvider::deepSeekCatalog([['id' => 'deepseek-ocr', 'output_modalities' => ['json']]], 'DeepSeek');
        $this->assertFalse($catalog->find('deepseek-ocr')?->isSelectable());
        $this->assertSame('deepseek-ocr can\'t chat. Pick a chat model, for example deepseek-flash.', $catalog->find('deepseek-ocr')?->message);
    }

    public function testDiscontinuedStoredModelResolvesToFlash(): void {
        $config = $this->createStub(AppSettings::class);
        $config->method('getUserValue')->willReturn('');
        $config->method('getAppValue')->willReturnCallback(fn($app, $key, $default) => $key === 'model_deepseek' ? 'deepseek-chat' : $default);
        $provider = new DeepSeekProvider($this->clientService, $config, $this->credentials, $this->logger);
        $this->assertSame('deepseek-flash', $provider->getModel());
        $this->assertTrue($provider->getCapabilities()['vision']);
    }

    /**
     * The probe covers every OpenAI-compatible provider through the shared
     * implementation in AbstractOpenAiCompatibleProvider.
     */
    public function testProbeIsGreenWhenTheConfiguredModelIsOffered(): void {
        $this->client->method('get')->willReturn($this->jsonResponse([
            'data' => [['id' => DeepSeekModels::DEFAULT_MODEL]],
        ]));

        $result = $this->provider->probe('u');

        $this->assertSame(ProviderProbe::STATE_OK, $result['state']);
        $this->assertSame(ProviderProbe::REASON_OK, $result['reason']);
    }

    public function testProbeIsOrangeWhenTheConfiguredModelIsGone(): void {
        $this->client->method('get')->willReturn($this->jsonResponse([
            'data' => [['id' => 'some-other-model']],
        ]));

        $result = $this->provider->probe('u');

        $this->assertSame(ProviderProbe::STATE_DEGRADED, $result['state']);
        $this->assertSame(ProviderProbe::REASON_MODEL_MISSING, $result['reason']);
        $this->assertStringContainsString(DeepSeekModels::DEFAULT_MODEL, $result['message']);
    }

    public function testProbeIsRedWhenTheKeyIsRejected(): void {
        $this->client->method('get')->willThrowException(new \RuntimeException('HTTP 401 Unauthorized'));

        $result = $this->provider->probe('u');

        $this->assertSame(ProviderProbe::STATE_ERROR, $result['state']);
        $this->assertSame(ProviderProbe::REASON_UNAUTHORIZED, $result['reason']);
    }

    /** Rate limiting is orange: the key is fine, the request just has to wait. */
    public function testProbeIsOrangeWhenRateLimited(): void {
        $this->client->method('get')->willThrowException(new \RuntimeException('HTTP 429 Too Many Requests'));

        $result = $this->provider->probe('u');

        $this->assertSame(ProviderProbe::STATE_DEGRADED, $result['state']);
        $this->assertSame(ProviderProbe::REASON_RATE_LIMITED, $result['reason']);
    }

    public function testProbeIsRedWhenTheEndpointIsUnreachable(): void {
        $this->client->method('get')->willThrowException(new \RuntimeException('cURL error 7: connection refused'));

        $result = $this->provider->probe('u');

        $this->assertSame(ProviderProbe::STATE_ERROR, $result['state']);
        $this->assertSame(ProviderProbe::REASON_UNREACHABLE, $result['reason']);
    }

    public function testProbeIsGreyWithoutAKey(): void {
        $credentials = $this->createStub(CredentialService::class);
        $credentials->method('getApiKey')->willReturn('');
        $provider = new DeepSeekProvider($this->clientService, $this->config, $credentials, $this->logger);

        $result = $provider->probe('u');

        $this->assertSame(ProviderProbe::STATE_UNCONFIGURED, $result['state']);
        $this->assertSame(ProviderProbe::REASON_NOT_CONFIGURED, $result['reason']);
    }
}
