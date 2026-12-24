<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\MistralModels;
use OCA\AIquila\Service\Provider\MistralProvider;
use OCA\AIquila\TaskProcessing\TaskFailure;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCA\AIquila\Service\AppSettings;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

class MistralProviderTest extends TestCase {
    private $clientService;
    private $client;
    private $config;
    private $credentials;
    private $logger;
    private MistralProvider $provider;

    /** @var array<string, string> app config */
    private array $appConfig = [];

    protected function setUp(): void {
        $this->clientService = $this->createStub(IClientService::class);
        $this->client        = $this->createStub(IClient::class);
        $this->config        = $this->createStub(AppSettings::class);
        $this->credentials   = $this->createStub(CredentialService::class);
        $this->logger        = $this->createStub(LoggerInterface::class);

        $this->clientService->method('newClient')->willReturnCallback(fn () => $this->client);
        $this->credentials->method('getApiKey')->willReturn('test-key');
        // Config defaults: getAppValue($app, $key, $default) -> $default; getUserValue -> ''.
        $this->config->method('getAppValue')->willReturnCallback(
            fn (string $app, string $key, string $default = ''): string => $this->appConfig[$key] ?? $default
        );
        $this->config->method('getUserValue')->willReturn('');

        $this->provider = new MistralProvider(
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
        $this->assertSame('mistral', $this->provider->getId());
        $this->assertSame('Mistral', $this->provider->getLabel());
        $this->assertTrue($this->provider->supportsNativeMcp());
    }

    public function testIsConfiguredReflectsApiKey(): void {
        $this->assertTrue($this->provider->isConfigured('u'));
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

    public function testChatTranslatesSystemAndImageBlocks(): void {
        $captured = null;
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
        $userParts = $captured['messages'][1]['content'];
        $this->assertSame('image_url', $userParts[0]['type']);
        $this->assertSame('data:image/png;base64,AAAA', $userParts[0]['image_url']);
        $this->assertSame('text', $userParts[1]['type']);
    }

    public function testChatWithToolsRoundTrip(): void {
        $responses = [
            // First call: model requests a tool.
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
            // Second call: model produces the final answer.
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
            return ['content' => [['type' => 'text', 'text' => 'a.txt\nb.txt']]];
        };

        $tools = [['name' => 'list_files', 'description' => 'List files', 'input_schema' => ['type' => 'object']]];
        $result = $this->provider->chatWithTools([['role' => 'user', 'content' => 'list']], $tools, $executor, null, 'u');

        $this->assertSame(['list_files', ['path' => '/']], $executorArgs);
        $this->assertSame('Found 2 files.', $result['response']);
        $this->assertSame(7, $result['usage']['input_tokens']);
        $this->assertSame(8, $result['usage']['output_tokens']);
        $this->assertContains('tool_use', array_column($result['tool_trace'][0]['content'], 'type'));
        $this->assertSame('tool_result', $result['tool_trace'][1]['content'][0]['type']);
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
        $this->assertSame(['type' => 'object', 'properties' => []], $captured['tools'][0]['function']['parameters']);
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
        $done = end($events);
        $this->assertSame('done', $done['type']);
        $this->assertSame(2, $done['usage']['input_tokens']);
    }

    public function testStreamingToolCallRoundTrip(): void {
        $first = "data: {\"choices\":[{\"delta\":{\"tool_calls\":[{\"index\":0,\"id\":\"call_9\",\"function\":{\"name\":\"list_files\",\"arguments\":\"{\\\"path\\\":\"}}]}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"tool_calls\":[{\"index\":0,\"function\":{\"arguments\":\"\\\"/\\\"}\"}}]},\"finish_reason\":\"tool_calls\"}]}\n"
            . "data: [DONE]\n";
        $second = "data: {\"choices\":[{\"delta\":{\"content\":\"Done.\"},\"finish_reason\":\"stop\"}]}\n"
            . "data: [DONE]\n";
        $bodies = [$first, $second];
        $this->client->method('post')->willReturnCallback(function () use (&$bodies) {
            return $this->sseResponse(array_shift($bodies));
        });

        $executorArgs = null;
        $executor = function (string $name, array $input) use (&$executorArgs): array {
            $executorArgs = [$name, $input];
            return ['content' => [['type' => 'text', 'text' => 'result']]];
        };

        $events = iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'go']], [], $executor, null, 'u'));

        $this->assertSame(['list_files', ['path' => '/']], $executorArgs);
        $types = array_column($events, 'type');
        $this->assertContains('tool_use', $types);
        $this->assertContains('tool_result', $types);
        $this->assertContains('text_delta', $types);
        $this->assertSame('done', end($events)['type']);
    }

    public function testListModels(): void {
        $this->client->method('get')->willReturn($this->jsonResponse([
            'data' => [['id' => MistralModels::SMALL], ['id' => MistralModels::LARGE]],
        ]));

        $models = $this->provider->listModels('u');
        $this->assertContains(MistralModels::LARGE, $models);
        $this->assertContains(MistralModels::SMALL, $models);
    }

    // ── Model catalog ──────────────────────────────────────────────────────

    private function mistralCatalog(): \OCA\AIquila\Service\Provider\ModelCatalog {
        return MistralProvider::mistralCatalog(
            json_decode((string)file_get_contents(__DIR__ . '/../fixtures/mistral-models/models.json'), true)['data'],
            'Mistral',
            new \DateTimeImmutable('2026-11-15T00:00:00Z'),
        );
    }

    public function testCatalogFoldsAliasesIntoOneEntryButStillResolvesThem(): void {
        $catalog = $this->mistralCatalog();
        $this->assertContains('mistral-small-2603', $catalog->ids());
        $this->assertNotContains('mistral-small-latest', $catalog->ids());
        $alias = $catalog->assess('mistral-small-latest');
        $this->assertSame('ok', $alias?->status);
        $this->assertTrue($alias?->vision);
        $this->assertSame('Mistral Small 4', $alias?->label);
    }

    public function testCatalogMarksChatModelsWithoutFunctionCalling(): void {
        $nemo = $this->mistralCatalog()->find('open-mistral-nemo');
        $this->assertSame('no_tools', $nemo?->status);
        $this->assertSame('Mistral Nemo (open-mistral-nemo) doesn\'t support tool calling. Plain chat works, but Nextcloud tools and Cowork need a model with tool support.', $nemo?->message);
    }

    public function testCatalogNamesWhatAModelThatCannotChatDoesInstead(): void {
        $catalog = $this->mistralCatalog();
        $this->assertSame('Mistral OCR (mistral-ocr-2512) can\'t chat: it is an OCR model. Pick a chat model, for example mistral-small-2603.', $catalog->find('mistral-ocr-2512')?->message);
        $this->assertSame('Codestral (codestral-2508) can\'t chat: it is a code-completion (FIM) model. Pick a chat model, for example mistral-small-2603.', $catalog->find('codestral-2508')?->message);
        $this->assertSame('Voxtral Mini (voxtral-mini-2602) can\'t chat: it is a transcription model. Pick a chat model, for example mistral-small-2603.', $catalog->find('voxtral-mini-2602')?->message);
        // No flag says "embeddings", so the sentence does not claim it.
        $this->assertSame('Mistral Embed (mistral-embed) can\'t chat. Pick a chat model, for example mistral-small-2603.', $catalog->find('mistral-embed')?->message);
        $this->assertFalse($catalog->find('mistral-embed')?->isSelectable());
    }

    public function testCatalogUsesTheDocumentedReplacementForDeprecatedAndRetiredModels(): void {
        $catalog = $this->mistralCatalog();
        $this->assertSame(
            'Mistral Large 3 (mistral-large-2512) is deprecated and will be retired on 2027-04-30. Switch to mistral-medium-latest before then.',
            $catalog->find('mistral-large-2512')?->message,
        );
        $this->assertNotContains('mistral-large-2411', $catalog->ids());
        $this->assertSame(
            'Mistral Large 2.1 (mistral-large-2411) was retired on 2026-05-31. Requests to it fail. Pick mistral-medium-latest.',
            $catalog->assess('mistral-large-2411')?->message,
        );
    }

    public function testCatalogRefusesAnArchivedFineTune(): void {
        $ft = $this->mistralCatalog()->find('ft:open-mistral-7b:abc:20260101:x1');
        $this->assertFalse($ft?->isSelectable());
        $this->assertSame('my-ft (ft:open-mistral-7b:abc:20260101:x1) is archived, so Mistral will not serve it. Unarchive it in the Mistral console, or pick another model.', $ft?->message);
    }

    public function testCardsWithoutCapabilitiesAreNotVerifiedRatherThanGuessed(): void {
        $this->client->method('get')->willReturn($this->jsonResponse(['data' => [['id' => 'mystery-model']]]));
        $verdict = $this->provider->fetchModelCatalog('u')->find('mystery-model');
        $this->assertSame('unverified', $verdict?->status);
    }

    public function testA404OnChatNamesTheModel(): void {
        $this->client->method('post')->willThrowException(new \RuntimeException('Client error: `POST https://api.mistral.ai/v1/chat/completions` resulted in a `404 Not Found` response'));
        $result = $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, null, ['model' => 'mistral-large-2411']);
        $this->assertSame(
            'mistral-large-2411 isn\'t in the model list from Mistral. Mistral answers 404 for a model ID that is retired or does not exist; pick a current one from the list on the provider card.',
            $result['error'],
        );
    }

    public function testVisionFallbackTargetsACurrentModel(): void {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'a cat']]]]);
        });

        // Default model is Small 4, which is multimodal: no swap.
        $this->provider->askWithImage('what is this?', 'AAAA', 'image/png', 'u');
        $this->assertSame(MistralModels::DEFAULT_MODEL, $captured['model']);

        // supportsVision() must not resurrect the retired pixtral heuristic.
        $this->assertFalse(MistralModels::supportsVision('pixtral-large-latest'));
        $this->assertTrue(MistralModels::supportsVision(MistralModels::DEFAULT_MODEL));
        $this->assertSame(MistralModels::VISION_MODEL, MistralModels::SMALL);
    }

    public function testReasoningEffortIsSentOnlyForModelsThatAcceptIt(): void {
        $captured = null;
        $this->client->method('post')->willReturnCallback(function (string $url, array $opts) use (&$captured) {
            $captured = json_decode($opts['body'], true);
            return $this->jsonResponse(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        // No effort requested → parameter omitted entirely.
        $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u');
        $this->assertArrayNotHasKey('reasoning_effort', $captured);

        // Small 4 reasons.
        $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u', ['effort' => 'high']);
        $this->assertSame('high', $captured['reasoning_effort']);

        // Ministral does not: the value is dropped rather than 400ing the API.
        $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u', [
            'effort' => 'high',
            'model' => MistralModels::MINISTRAL_8B,
        ]);
        $this->assertArrayNotHasKey('reasoning_effort', $captured);

        // Anthropic's vocabulary is not Mistral's.
        $this->provider->chat([['role' => 'user', 'content' => 'hi']], null, 'u', ['effort' => 'xhigh']);
        $this->assertArrayNotHasKey('reasoning_effort', $captured);
    }

    public function testAllowedEffortsAreProviderScoped(): void {
        $this->assertTrue($this->provider->getCapabilities()['effort']);
        $this->assertSame(['none', 'high'], $this->provider->getAllowedEfforts(MistralModels::MEDIUM));
        $this->assertSame([], $this->provider->getAllowedEfforts(MistralModels::MINISTRAL_3B));
    }

    public function testReasoningChunkListContentIsFlattenedToTheAnswer(): void {
        $this->client->method('post')->willReturn($this->jsonResponse([
            'choices' => [[
                'message' => ['content' => [
                    ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'let me think']]],
                    ['type' => 'text', 'text' => '42'],
                ]],
                'finish_reason' => 'stop',
            ]],
        ]));

        $result = $this->provider->chat([['role' => 'user', 'content' => 'q']], null, 'u');
        $this->assertSame('42', $result['response']);
    }

    public function testStreamedThinkingChunksAreNotEmittedAsAnswerText(): void {
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":[{\"type\":\"thinking\",\"thinking\":[{\"type\":\"text\",\"text\":\"hmm\"}]}]}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"Answer\"},\"finish_reason\":\"stop\"}]}\n"
            . "data: [DONE]\n";
        $this->client->method('post')->willReturn($this->sseResponse($sse));

        $events = iterator_to_array($this->provider->chatWithToolsStream([['role' => 'user', 'content' => 'hi']], [], fn() => [], null, 'u'));

        $deltas = array_values(array_filter($events, fn($e) => $e['type'] === 'text_delta'));
        $this->assertCount(1, $deltas);
        $this->assertSame('Answer', $deltas[0]['text']);
    }

    public function testNativeMcpWithoutConnectorsYieldsError(): void {
        $events = iterator_to_array($this->provider->chatWithNativeMcp(
            [['role' => 'user', 'content' => 'hi']],
            [],
            null,
            'u',
        ));
        $this->assertSame('error', $events[0]['type']);
    }

    public function testNativeMcpBuildsConversationRequest(): void {
        $captured = null;
        $url = null;
        $this->client->method('post')->willReturnCallback(function (string $u, array $opts) use (&$captured, &$url) {
            $url = $u;
            $captured = json_decode($opts['body'], true);
            return $this->sseResponse(
                "data: {\"type\":\"message.output.delta\",\"content\":\"ok\"}\n"
                . "data: {\"type\":\"conversation.response.done\",\"usage\":{\"prompt_tokens\":3,\"completion_tokens\":2}}\n"
                . "data: [DONE]\n"
            );
        });

        $events = iterator_to_array($this->provider->chatWithNativeMcp(
            [['role' => 'user', 'content' => 'hello']],
            [['type' => 'connector', 'connector_id' => 'my_conn']],
            'You are helpful.',
            'u',
        ));

        $this->assertStringContainsString('/conversations', $url);
        $this->assertSame('You are helpful.', $captured['instructions']);
        $this->assertSame([['role' => 'user', 'content' => 'hello']], $captured['inputs']);
        $this->assertSame([['type' => 'connector', 'connector_id' => 'my_conn']], $captured['tools']);
        $this->assertArrayHasKey('model', $captured);
        $this->assertTrue($captured['stream']);

        $this->assertSame('text_delta', $events[0]['type']);
        $done = end($events);
        $this->assertSame('done', $done['type']);
        $this->assertSame(3, $done['usage']['input_tokens']);
    }

    public function testNativeMcpStreamMapsEvents(): void {
        $sse = "data: {\"type\":\"message.output.delta\",\"content\":\"Hi \"}\n"
            . "data: {\"type\":\"tool.execution.started\",\"output_index\":0,\"id\":\"tool_1\",\"name\":\"list_files\",\"arguments\":\"{\\\"path\\\":\\\"/\\\"}\"}\n"
            . "data: {\"type\":\"tool.execution.done\",\"output_index\":0,\"id\":\"tool_1\",\"name\":\"list_files\",\"info\":{\"result\":\"ok\"}}\n"
            . "data: {\"type\":\"message.output.delta\",\"content\":\"there\"}\n"
            . "data: {\"type\":\"conversation.response.done\",\"usage\":{\"prompt_tokens\":10,\"completion_tokens\":4}}\n"
            . "data: [DONE]\n";
        $this->client->method('post')->willReturn($this->sseResponse($sse));

        $events = iterator_to_array($this->provider->chatWithNativeMcp(
            [['role' => 'user', 'content' => 'go']],
            [['type' => 'connector', 'connector_id' => 'c1']],
            null,
            'u',
        ));

        $byType = [];
        foreach ($events as $e) {
            $byType[$e['type']][] = $e;
        }

        $this->assertSame('Hi ', $byType['text_delta'][0]['text']);
        $this->assertSame('there', $byType['text_delta'][1]['text']);
        $this->assertSame('list_files', $byType['tool_use'][0]['name']);
        $this->assertSame(['path' => '/'], $byType['tool_use'][0]['input']);
        $this->assertSame('tool_1', $byType['tool_result'][0]['tool_use_id']);

        $done = end($events);
        $this->assertSame('done', $done['type']);
        $this->assertSame(10, $done['usage']['input_tokens']);
        $this->assertSame(4, $done['usage']['output_tokens']);
    }

    public function testNativeMcpCollectReturnsResponse(): void {
        $this->client->method('post')->willReturn($this->sseResponse(
            "data: {\"type\":\"message.output.delta\",\"content\":\"All done\"}\n"
            . "data: {\"type\":\"conversation.response.done\",\"usage\":{\"prompt_tokens\":7,\"completion_tokens\":3}}\n"
            . "data: [DONE]\n"
        ));

        $result = $this->provider->chatWithNativeMcpCollect(
            [['role' => 'user', 'content' => 'hi']],
            [['type' => 'connector', 'connector_id' => 'c1']],
            null,
            'u',
        );

        $this->assertSame('All done', $result['response']);
        $this->assertSame(7, $result['usage']['input_tokens']);
    }

    // ── Non-text modalities ─────────────────────────────────────────────────

    public function testCapabilitiesDeclareTheThreeModalities(): void {
        $capabilities = $this->provider->getCapabilities();
        $this->assertTrue($capabilities['audio_in']);
        $this->assertTrue($capabilities['audio_out']);
        $this->assertTrue($capabilities['image_out']);
    }

    /**
     * What cURL does with the `sink` option: write the response body into it
     * as it arrives, piece by piece.
     *
     * @param list<string> $pieces
     */
    private function writeToSink(array $options, array $pieces): IResponse {
        $this->assertIsResource($options['sink']);
        foreach ($pieces as $piece) {
            fwrite($options['sink'], $piece);
        }
        return $this->createStub(IResponse::class);
    }

    private static function event(array $payload): string {
        return 'event: ' . $payload['type'] . "\n" . 'data: ' . json_encode($payload) . "\n\n";
    }

    /** @return resource */
    private static function recording(string $bytes = 'raw-bytes') {
        $handle = fopen('php://memory', 'w+b');
        fwrite($handle, $bytes);
        rewind($handle);
        return $handle;
    }

    public function testTranscribeAudioStreamsTheRecordingAndAsksForAnEventStream(): void {
        $url = null;
        $options = null;
        $recording = self::recording();
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$url, &$options): IResponse {
                $url = $u;
                $options = $o;
                return $this->writeToSink($o, [self::event([
                    'type' => 'transcription.done',
                    'text' => 'Guten Morgen.',
                    'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 8, 'prompt_audio_seconds' => 3],
                ])]);
            }
        );

        $result = $this->provider->transcribeAudio($recording, 'audio/mpeg', 'memo.mp3', 'u', ['language' => 'de']);

        $this->assertSame('Guten Morgen.', $result['response']);
        $this->assertSame(40, $result['usage']['input_tokens']);
        $this->assertSame('https://api.mistral.ai/v1/audio/transcriptions', $url);
        // Guzzle writes Content-Type itself, boundary included.
        $this->assertArrayNotHasKey('Content-Type', $options['headers']);
        $this->assertSame('Bearer test-key', $options['headers']['Authorization']);
        // The stream itself goes into the part; Guzzle reads it while sending.
        $this->assertSame([
            ['name' => 'model', 'contents' => MistralProvider::DEFAULT_TRANSCRIBE_MODEL],
            ['name' => 'file', 'contents' => $recording, 'filename' => 'memo.mp3'],
            ['name' => 'stream', 'contents' => 'true'],
            ['name' => 'language', 'contents' => 'de'],
        ], $options['multipart']);
        // An idle limit, not a cap on the whole transcription.
        $this->assertSame(1, $options['curl'][CURLOPT_LOW_SPEED_LIMIT]);
        $this->assertSame(300, $options['curl'][CURLOPT_LOW_SPEED_TIME]);
        $this->assertGreaterThanOrEqual(3 * 3600, $options['timeout']);
        // Nobody asked for progress, so cURL is not asked to report it.
        $this->assertArrayNotHasKey('progress', $options);
    }

    public function testTranscribeAudioAssemblesTheEventsWhateverTheyAreCutInto(): void {
        $stream = ": keep-alive\n\n"
            . self::event(['type' => 'transcription.language', 'audio_language' => 'de'])
            . self::event(['type' => 'transcription.text.delta', 'text' => 'Hallo'])
            . self::event(['type' => 'transcription.text.delta', 'text' => ' Welt'])
            . self::event(['type' => 'transcription.done', 'text' => 'Hallo Welt', 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2]]);
        // CRLF line endings, delivered in three-byte pieces: events, lines and
        // even a CR and its LF arrive split.
        $pieces = str_split(str_replace("\n", "\r\n", $stream), 3);
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, $pieces));

        $result = $this->provider->transcribeAudio(self::recording(), 'audio/mpeg', 'memo.mp3', 'u');

        $this->assertSame(['response' => 'Hallo Welt', 'usage' => ['input_tokens' => 5, 'output_tokens' => 2]], $result);
    }

    /** Losing the last event would lose `transcription.done`, and the transcript with it. */
    public function testTranscribeAudioReadsAStreamWithCrLineEndings(): void {
        $stream = self::event(['type' => 'transcription.text.delta', 'text' => 'Hallo Welt'])
            . self::event(['type' => 'transcription.done', 'text' => 'Hallo Welt']);
        $this->client->method('post')->willReturnCallback(
            fn (string $u, array $o): IResponse => $this->writeToSink($o, [str_replace("\n", "\r", $stream)])
        );

        $result = $this->provider->transcribeAudio(self::recording(), 'audio/mpeg', 'memo.mp3', 'u');

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame('Hallo Welt', $result['response']);
    }

    public function testTranscribeAudioReportsUploadAndThenTheArrivingTranscript(): void {
        $reported = [];
        $seenDuringTheAnswer = [];
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$reported, &$seenDuringTheAnswer): IResponse {
                // cURL's progress hook: download total/done, upload total/done.
                $o['progress'](0, 0, 1000, 0);
                $o['progress'](0, 0, 1000, 500);
                $o['progress'](0, 0, 1000, 1000);
                $response = $this->writeToSink($o, [
                    self::event(['type' => 'transcription.text.delta', 'text' => str_repeat('a', 1000)]),
                ]);
                $seenDuringTheAnswer = $reported;
                $this->writeToSink($o, [
                    self::event(['type' => 'transcription.text.delta', 'text' => str_repeat('b', 3000)]),
                    self::event(['type' => 'transcription.done', 'text' => 'done', 'usage' => []]),
                ]);
                return $response;
            }
        );

        $this->provider->transcribeAudio(self::recording(), 'audio/mpeg', 'memo.mp3', 'u', [
            'onProgress' => function (float $fraction) use (&$reported): void {
                $reported[] = $fraction;
            },
        ]);

        // The upload's half is exact; nothing is reported before a byte is sent.
        $this->assertSame([0.25, 0.5], array_slice($seenDuringTheAnswer, 0, 2));
        // The transcript moves the bar while it is still arriving.
        $this->assertGreaterThan(0.5, end($seenDuringTheAnswer));
        $this->assertGreaterThan(end($seenDuringTheAnswer), end($reported));
        // Rising, and never claiming completion: only the task reports 1.0.
        $sorted = $reported;
        sort($sorted);
        $this->assertSame($sorted, $reported);
        $this->assertLessThan(1.0, end($reported));
    }

    public function testTranscribeAudioWithTimestampsAsksForSegmentsAndKeepsTheLanguage(): void {
        $options = null;
        $recording = self::recording();
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$options): IResponse {
                $options = $o;
                return $this->writeToSink($o, [self::event([
                    'type' => 'transcription.done',
                    'text' => 'Hallo Welt',
                    'segments' => [
                        ['text' => 'Hallo', 'start' => 0.0, 'end' => 0.8, 'type' => 'transcription_segment'],
                        ['text' => 'untimed', 'start' => null, 'end' => null, 'type' => 'transcription_segment'],
                        ['text' => ' Welt', 'start' => 0.8, 'end' => 1.4, 'type' => 'transcription_segment'],
                    ],
                    'usage' => [],
                ])]);
            }
        );

        $result = $this->provider->transcribeAudio($recording, 'audio/mpeg', 'memo.mp3', 'u', ['language' => 'de', 'timestamps' => true]);

        $this->assertSame([
            ['name' => 'model', 'contents' => MistralProvider::DEFAULT_TRANSCRIBE_MODEL],
            ['name' => 'file', 'contents' => $recording, 'filename' => 'memo.mp3'],
            ['name' => 'stream', 'contents' => 'true'],
            ['name' => 'language', 'contents' => 'de'],
            ['name' => 'timestamp_granularities', 'contents' => 'segment'],
        ], $options['multipart']);
        $this->assertSame([
            ['start' => 0.0, 'end' => 0.8, 'text' => 'Hallo'],
            ['start' => 0.8, 'end' => 1.4, 'text' => ' Welt'],
        ], $result['segments']);
    }

    public function testTranscribeAudioDiarizesWithSegmentsAndSendsEachBiasTermAsItsOwnPart(): void {
        $options = null;
        $recording = self::recording();
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$options): IResponse {
                $options = $o;
                return $this->writeToSink($o, [self::event([
                    'type' => 'transcription.done',
                    'text' => 'Hi. Hello.',
                    'segments' => [
                        ['type' => 'transcription_segment', 'text' => ' Hi.', 'start' => 0.0, 'end' => 0.5, 'speaker_id' => 'speaker_1'],
                        ['type' => 'transcription_segment', 'text' => ' Hello.', 'start' => 0.5, 'end' => 1.0, 'speaker_id' => null],
                    ],
                    'usage' => [],
                ])]);
            }
        );

        $result = $this->provider->transcribeAudio($recording, 'audio/mpeg', 'memo.mp3', 'u', [
            'diarize' => true,
            'contextBias' => ['Northwind', 'Alder Creek Design'],
        ]);

        $this->assertSame([
            ['name' => 'model', 'contents' => MistralProvider::DEFAULT_TRANSCRIBE_MODEL],
            ['name' => 'file', 'contents' => $recording, 'filename' => 'memo.mp3'],
            ['name' => 'stream', 'contents' => 'true'],
            ['name' => 'timestamp_granularities', 'contents' => 'segment'],
            ['name' => 'diarize', 'contents' => 'true'],
            ['name' => 'context_bias', 'contents' => 'Northwind'],
            ['name' => 'context_bias', 'contents' => 'Alder Creek Design'],
        ], $options['multipart']);
        $this->assertSame([
            ['start' => 0.0, 'end' => 0.5, 'text' => ' Hi.', 'speaker' => 'speaker_1'],
            ['start' => 0.5, 'end' => 1.0, 'text' => ' Hello.'],
        ], $result['segments']);
    }

    public function testTranscribeAudioCapsTheContextBias(): void {
        $options = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$options): IResponse {
                $options = $o;
                return $this->writeToSink($o, [self::event(['type' => 'transcription.done', 'text' => 'x', 'usage' => []])]);
            }
        );

        $terms = array_map(static fn (int $i): string => "term$i", range(1, 150));
        $this->provider->transcribeAudio(self::recording(), 'audio/mpeg', 'memo.mp3', 'u', ['contextBias' => $terms]);

        $bias = array_filter($options['multipart'], static fn (array $p): bool => $p['name'] === 'context_bias');
        $this->assertCount(MistralProvider::CONTEXT_BIAS_MAX, $bias);
    }

    /**
     * Should the final event leave its segments empty, the segment events
     * streamed before it are what there is.
     */
    public function testTranscribeAudioFallsBackToTheStreamedSegments(): void {
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, [
            self::event(['type' => 'transcription.segment', 'text' => 'Hallo', 'start' => 0.0, 'end' => 0.8]),
            self::event(['type' => 'transcription.segment.delta', 'text' => ' Welt', 'start' => 0.8, 'end' => 1.4]),
            self::event(['type' => 'transcription.done', 'text' => 'Hallo Welt', 'segments' => [], 'usage' => []]),
        ]));

        $result = $this->provider->transcribeAudio(self::recording(), 'audio/mpeg', 'memo.mp3', 'u', ['timestamps' => true]);

        $this->assertSame([
            ['start' => 0.0, 'end' => 0.8, 'text' => 'Hallo'],
            ['start' => 0.8, 'end' => 1.4, 'text' => ' Welt'],
        ], $result['segments']);
    }

    public function testTranscribeAudioStillReadsAnAnswerThatIsNotAnEventStream(): void {
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, [
            json_encode(['text' => 'Guten Morgen.', 'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 8]]),
        ]));

        $result = $this->provider->transcribeAudio('raw-bytes', 'audio/mpeg', 'memo.mp3', 'u');

        $this->assertSame(['response' => 'Guten Morgen.', 'usage' => ['input_tokens' => 40, 'output_tokens' => 8]], $result);
    }

    public function testTranscribeAudioReportsAMissingTranscript(): void {
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, [
            json_encode(['model' => 'voxtral-mini-transcribe-3']),
        ]));

        $this->assertSame(['error' => 'Mistral returned no transcript.'], $this->provider->transcribeAudio('raw', 'audio/mpeg', 'a.mp3', 'u'));
    }

    /**
     * Short of capacity, Mistral ends the stream with 200 after the pieces of
     * the recording it did transcribe, and sends no `transcription.done`. The
     * text that arrived is only part of the recording and is not returned.
     */
    public function testTranscribeAudioRefusesAStreamThatEndedBeforeTheRecordingDid(): void {
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, [
            self::event(['type' => 'transcription.text.delta', 'text' => 'Dies ist eine LibriVox-Aufnahme.']),
            self::event(['type' => 'transcription.text.delta', 'text' => ' und unerfahren im lande ist']),
        ]));

        $result = $this->provider->transcribeAudio('raw', 'audio/mpeg', 'a.mp3', 'u');

        $this->assertSame(['error' => MistralProvider::TRANSCRIPTION_CUT_OFF], $result);
        // The user is told to shorten or split the recording.
        $this->assertStringContainsString('split it', (string)TaskFailure::classify($result['error']));
    }

    public function testTranscribeAudioRefusesACutOffStreamOfSegmentsToo(): void {
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, [
            self::event(['type' => 'transcription.segment', 'text' => 'Hallo', 'start' => 0.0, 'end' => 0.8, 'speaker_id' => null]),
        ]));

        $this->assertSame(
            ['error' => MistralProvider::TRANSCRIPTION_CUT_OFF],
            $this->provider->transcribeAudio('raw', 'audio/mpeg', 'a.mp3', 'u', ['timestamps' => true]),
        );
    }

    /**
     * With timestamps, Mistral puts the text into the segment events and
     * sends one empty delta, so the segments are what move the bar.
     */
    public function testTranscribeAudioReportsProgressFromTheSegmentsWhenTheDeltasAreEmpty(): void {
        $reported = [];
        $this->client->method('post')->willReturnCallback(fn (string $u, array $o): IResponse => $this->writeToSink($o, [
            self::event(['type' => 'transcription.segment', 'text' => str_repeat('a', 1000), 'start' => 0.0, 'end' => 60.0, 'speaker_id' => null]),
            self::event(['type' => 'transcription.segment', 'text' => str_repeat('b', 1000), 'start' => 60.0, 'end' => 120.0, 'speaker_id' => null]),
            self::event(['type' => 'transcription.text.delta', 'text' => '']),
            self::event(['type' => 'transcription.done', 'text' => 'ab', 'segments' => [], 'usage' => []]),
        ]));

        $this->provider->transcribeAudio(self::recording(), 'audio/mpeg', 'memo.mp3', 'u', [
            'timestamps' => true,
            'onProgress' => function (float $fraction) use (&$reported): void {
                $reported[] = $fraction;
            },
        ]);

        $this->assertCount(2, $reported);
        $this->assertGreaterThan(0.5, $reported[0]);
        $this->assertGreaterThan($reported[0], $reported[1]);
        $this->assertLessThan(1.0, $reported[1]);
    }

    public function testTranscribeAudioRejectsAnEmptyRecordingWithoutCallingTheApi(): void {
        $this->client = $this->createMock(IClient::class);
        $this->client->expects($this->never())->method('post');

        $this->assertSame(['error' => 'No audio to transcribe.'], $this->provider->transcribeAudio('', 'audio/mpeg', 'a.mp3', 'u'));
    }

    /** Mistral documents base64 inside a JSON envelope. */
    public function testSynthesizeSpeechDecodesABase64Envelope(): void {
        $body = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$body): IResponse {
                $body = json_decode($o['body'], true);
                return $this->jsonResponse(['audio_data' => base64_encode('mp3-bytes')]);
            }
        );

        $result = $this->provider->synthesizeSpeech('Read this out.', 'u', ['voice' => 'alloy']);

        $this->assertSame('mp3-bytes', $result['audio']);
        $this->assertSame('audio/mpeg', $result['mimeType']);
        $this->assertSame(MistralProvider::DEFAULT_TTS_MODEL, $body['model']);
        $this->assertSame('Read this out.', $body['input']);
        $this->assertSame('alloy', $body['voice_id']);
        $this->assertSame('mp3', $body['response_format']);
    }

    /** The OpenAI-shaped route this mirrors answers with the bytes directly. */
    public function testSynthesizeSpeechAcceptsARawAudioBody(): void {
        $response = $this->createStub(IResponse::class);
        $response->method('getBody')->willReturn("ID3\x03 raw mp3");
        $this->client->method('post')->willReturn($response);

        $this->assertSame("ID3\x03 raw mp3", $this->provider->synthesizeSpeech('Hello', 'u')['audio']);
    }

    /** Mistral refuses a request with no voice, so one always goes out. */
    public function testSynthesizeSpeechAlwaysNamesAModelAndAVoice(): void {
        $bodies = [];
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$bodies): IResponse {
                $bodies[] = json_decode($o['body'], true);
                return $this->jsonResponse(['audio_data' => base64_encode('mp3')]);
            }
        );

        // Nothing set, saved blank, a blank task option, then a configured voice and model.
        $this->provider->synthesizeSpeech('Hello', 'u');
        $this->appConfig['mistral_tts_model'] = '';
        $this->appConfig['mistral_tts_voice'] = '';
        $this->provider->synthesizeSpeech('Hello', 'u', ['voice' => '']);
        $this->appConfig['mistral_tts_model'] = 'voxtral-mini-tts-latest';
        $this->appConfig['mistral_tts_voice'] = 'voice_481';
        $this->provider->synthesizeSpeech('Hallo', 'u');

        $this->assertSame([
            [MistralProvider::DEFAULT_TTS_MODEL, MistralProvider::DEFAULT_TTS_VOICE],
            [MistralProvider::DEFAULT_TTS_MODEL, MistralProvider::DEFAULT_TTS_VOICE],
            ['voxtral-mini-tts-latest', 'voice_481'],
        ], array_map(static fn (array $b): array => [$b['model'], $b['voice_id']], $bodies));
    }

    public function testSynthesizeSpeechRejectsBlankTextWithoutCallingTheApi(): void {
        $this->client = $this->createMock(IClient::class);
        $this->client->expects($this->never())->method('post');

        $this->assertSame(['error' => 'No text to speak.'], $this->provider->synthesizeSpeech('   ', 'u'));
    }

    public function testGenerateImagesUsesAnInlineToolAndDownloadsEachFile(): void {
        $body = null;
        $this->client->method('post')->willReturnCallback(
            function (string $u, array $o) use (&$body): IResponse {
                $this->assertSame('https://api.mistral.ai/v1/conversations', $u);
                $body = json_decode($o['body'], true);
                return $this->jsonResponse([
                    'outputs' => [
                        ['type' => 'tool.execution', 'name' => 'image_generation'],
                        ['type' => 'message.output', 'content' => [
                            ['type' => 'text', 'text' => 'Here you go.'],
                            ['type' => 'tool_file', 'tool' => 'image_generation', 'file_id' => 'file-1', 'file_type' => 'png'],
                            ['type' => 'tool_file', 'tool' => 'image_generation', 'file_id' => 'file-2', 'file_type' => 'png'],
                        ]],
                    ],
                    'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 4],
                ]);
            }
        );
        $downloaded = [];
        $this->client->method('get')->willReturnCallback(
            function (string $u) use (&$downloaded): IResponse {
                $downloaded[] = $u;
                $response = $this->createStub(IResponse::class);
                $response->method('getBody')->willReturn('png-' . count($downloaded));
                return $response;
            }
        );

        $result = $this->provider->generateImages('an orange cat', 2, 'u');

        $this->assertSame(['png-1', 'png-2'], $result['images']);
        $this->assertSame('image/png', $result['mimeType']);
        $this->assertSame(30, $result['usage']['input_tokens']);
        $this->assertSame([
            'https://api.mistral.ai/v1/files/file-1/content',
            'https://api.mistral.ai/v1/files/file-2/content',
        ], $downloaded);

        // No agent is created: the tool rides along on the conversation itself.
        $this->assertSame([['type' => 'image_generation']], $body['tools']);
        $this->assertSame(MistralProvider::DEFAULT_IMAGE_MODEL, $body['model']);
        $this->assertFalse($body['stream']);
        $this->assertStringContainsString('Generate 2 distinct images', $body['inputs'][0]['content']);
    }

    public function testGenerateImagesStopsAtTheRequestedCount(): void {
        $this->client = $this->createMock(IClient::class);
        $this->client->method('post')->willReturn($this->jsonResponse([
            'outputs' => [['type' => 'message.output', 'content' => [
                ['type' => 'tool_file', 'file_id' => 'file-1', 'file_type' => 'jpg'],
                ['type' => 'tool_file', 'file_id' => 'file-2', 'file_type' => 'jpg'],
            ]]],
        ]));
        $this->client->expects($this->once())->method('get')->willReturnCallback(
            function (): IResponse {
                $response = $this->createStub(IResponse::class);
                $response->method('getBody')->willReturn('jpeg-bytes');
                return $response;
            }
        );

        $result = $this->provider->generateImages('a blue door', 1, 'u');

        $this->assertSame(['jpeg-bytes'], $result['images']);
        $this->assertSame('image/jpeg', $result['mimeType']);
    }

    public function testGenerateImagesReportsAResponseWithNoFiles(): void {
        $this->client->method('post')->willReturn($this->jsonResponse([
            'outputs' => [['type' => 'message.output', 'content' => [['type' => 'text', 'text' => 'I cannot do that.']]]],
        ]));

        $this->assertSame(
            ['error' => 'Mistral generated no images for this prompt.'],
            $this->provider->generateImages('a blue door', 1, 'u'),
        );
    }
}
