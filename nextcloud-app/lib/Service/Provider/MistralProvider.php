<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Provider;

use OCA\AIquila\Http\SseDecoder;
use OCA\AIquila\Http\SseStreaming;
use OCA\AIquila\Http\StreamTap;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\JsonShape;
use OCA\AIquila\Service\MistralModels;
use OCP\Http\Client\IClientService;
use OCA\AIquila\Service\AppSettings;
use Psr\Log\LoggerInterface;

/**
 * Mistral AI provider (https://api.mistral.ai/v1, OpenAI-compatible).
 *
 * Implements the same provider-neutral surface as the Anthropic-backed
 * ClaudeSDKService. Messages and tools arrive in the application's canonical
 * Anthropic-block shape; this class translates them to Mistral's OpenAI-style
 * wire format on the way out and normalizes responses/stream events on the way
 * back, so controllers and McpClientService remain provider-agnostic.
 *
 * HTTP uses Nextcloud's IClientService (proxy/cert aware). Streaming relies on
 * the `stream => true` option, under which Response::getBody() yields a raw PHP
 * stream resource we read incrementally for Server-Sent Events.
 */
class MistralProvider implements LLMProviderInterface, ModelCatalogInterface {
    use SseStreaming;

    private const PROVIDER_ID = 'mistral';
    private const API_BASE = 'https://api.mistral.ai/v1';
    private const CONVERSATIONS_URL = self::API_BASE . '/conversations';
    private const APP_NAME = 'aiquila';
    private const STREAM_TIMEOUT = 300;

    /**
     * Audio work routinely outlasts the shared 30s chat timeout. For speech
     * this caps the whole call; for a streamed transcription it is how long
     * the connection may go without a byte.
     */
    private const AUDIO_TIMEOUT = 300;

    /**
     * Backstop on a whole transcription. The idle limit above is what catches
     * a stalled one; this only ends a stream that keeps trickling forever.
     */
    private const AUDIO_TRANSCRIBE_CEILING = 3 * 3600;

    /**
     * Voxtral Mini Transcribe 3 by its major-version alias: it follows 3.x
     * updates but not a Voxtral 4, which may change the request the way 3
     * dropped word timestamps. `voxtral-mini-transcribe-latest` would follow
     * one, and `voxtral-mini-latest` still names the deprecated Transcribe 2.
     */
    public const DEFAULT_TRANSCRIBE_MODEL = 'voxtral-mini-transcribe-3';

    /**
     * Transcription model ids Mistral has deprecated or retired, all of them
     * Voxtral Mini Transcribe before 3. RepairMistralTranscribeModel removes a
     * stored one, which puts the instance on DEFAULT_TRANSCRIBE_MODEL.
     */
    public const DEPRECATED_TRANSCRIBE_MODELS = [
        'voxtral-mini-latest',
        'voxtral-mini-2602',
        'voxtral-mini-transcribe-26-02',
        'voxtral-mini-2507',
    ];
    /**
     * A transcription stream that ended without `transcription.done`. Worded
     * so TaskFailure files it as too large: splitting the recording is what
     * reliably helps.
     */
    public const TRANSCRIPTION_CUT_OFF = 'Mistral ended the transcript before the end of the recording: the recording is too long for the capacity Mistral has right now.';
    /**
     * Cap on `context_bias` entries. Voxtral 2 refused more than 100; Voxtral 3
     * sets no count and refuses only terms that, with the audio, overflow the
     * context window. The cap stays for a model still on Voxtral 2.
     */
    public const CONTEXT_BIAS_MAX = 100;
    public const DEFAULT_TTS_MODEL = 'voxtral-mini-tts-2603';

    /**
     * Voice used when none is set: a request must carry a voice or a
     * reference recording, and the latter is not offered here. One of the
     * Voxtral 2 presets, which Voxtral 3 models accept too; the Voxtral 3
     * presets (`voice_…`) get a 400 on the Voxtral 2 model above.
     */
    public const DEFAULT_TTS_VOICE = 'gb_jane_neutral';
    /** The conversation model that drives the image_generation tool. */
    public const DEFAULT_IMAGE_MODEL = 'mistral-medium-latest';

    /** The chat model of the request in flight, for naming it in an error. */
    private string $lastModel = '';

    public function __construct(
        private readonly IClientService $clientService,
        private readonly AppSettings $config,
        private readonly CredentialService $credentials,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getId(): string {
        return self::PROVIDER_ID;
    }

    public function getLabel(): string {
        return 'Mistral';
    }

    public function supportsNativeMcp(): bool {
        return true;
    }

    public function getApiKey(?string $userId = null): string {
        return $this->credentials->getApiKey($userId, self::PROVIDER_ID);
    }

    public function isConfigured(?string $userId = null): bool {
        return $this->getApiKey($userId) !== '';
    }

    public function getModel(?string $userId = null): string {
        if ($userId) {
            $userModel = $this->config->getUserValue($userId, self::APP_NAME, 'user_model_mistral', '');
            if ($userModel !== '') {
                return $userModel;
            }
        }
        return $this->config->getAppValue(self::APP_NAME, 'model_mistral', MistralModels::DEFAULT_MODEL);
    }

    public function getMaxTokens(?string $userId = null): int {
        $stored = (int)$this->config->getAppValue(self::APP_NAME, 'max_tokens_mistral', (string)MistralModels::DEFAULT_MAX_TOKENS);
        return min($stored, MistralModels::getMaxTokenCeiling($this->getModel($userId)));
    }

    public function getConfiguration(): array {
        return [
            'api_key' => '', // never expose the stored key
            'model' => $this->getModel(),
            'max_tokens' => $this->getMaxTokens(),
            'timeout' => (int)$this->config->getAppValue(self::APP_NAME, 'api_timeout', '30'),
        ];
    }

    public function getSettingsSchema(): array {
        return [
            ProviderSettingsSchema::apiKey(
                'API key',
                'From console.mistral.ai. Stored encrypted in Nextcloud\'s credential manager; a personal key overrides the instance key.',
            ),
            ProviderSettingsSchema::model(
                'model_mistral',
                'user_model_mistral',
                MistralModels::DEFAULT_MODEL,
                'Used for every request unless a conversation pins a different one.',
            ),
            ProviderSettingsSchema::select(
                'effort',
                'effort_mistral',
                'Default reasoning effort',
                'Only Mistral Small 4 and Medium 3.5 reason. "high" makes the model think before answering (more tokens); "none" keeps it direct. Blank leaves the parameter off entirely. Overridable per conversation with /effort.',
                array_merge([''], MistralModels::ALL_EFFORTS),
                group: ProviderSettingsSchema::GROUP_BASIC,
                scope: ProviderSettingsSchema::SCOPE_BOTH,
                userKey: 'user_effort_mistral',
            ),
            ProviderSettingsSchema::maxTokens('max_tokens_mistral', MistralModels::DEFAULT_MAX_TOKENS),
            ProviderSettingsSchema::timeout('api_timeout', 30, 'Shared by all hosted providers except the Claude ones, which have their own.'),
            ProviderSettingsSchema::text(
                'mistral_connector_ids',
                'mistral_connector_ids',
                'Connector IDs',
                'Comma-separated Mistral connector IDs used by the native MCP path. Leave blank unless Mistral has issued you some.',
                placeholder: 'conn_..., conn_...',
            ),

            // ── Non-text modalities ────────────────────────────────────────
            // Separate model ids: none of these run on the chat model above.
            ProviderSettingsSchema::text(
                'mistral_transcribe_model',
                'mistral_transcribe_model',
                'Transcription model',
                'Voxtral model used for the Assistant\'s speech-to-text action.',
                default: self::DEFAULT_TRANSCRIBE_MODEL,
                placeholder: self::DEFAULT_TRANSCRIBE_MODEL,
            ),
            ProviderSettingsSchema::text(
                'mistral_tts_model',
                'mistral_tts_model',
                'Speech model',
                'Voxtral text-to-speech model used for generated audio.',
                default: self::DEFAULT_TTS_MODEL,
                placeholder: self::DEFAULT_TTS_MODEL,
            ),
            ProviderSettingsSchema::text(
                'mistral_tts_voice',
                'mistral_tts_voice',
                'Speech voice',
                'A Mistral preset voice, or the id of a voice saved in your Mistral workspace. Each preset speaks one language. '
                    . 'Presets such as gb_jane_neutral or fr_marie_neutral work on every speech model; those named voice_… '
                    . '(voice_481 is German) need a Voxtral 3 model. Left blank, a British English voice is used.',
                placeholder: self::DEFAULT_TTS_VOICE,
            ),
            ProviderSettingsSchema::text(
                'mistral_image_model',
                'mistral_image_model',
                'Image generation model',
                'The conversation model that drives Mistral\'s image_generation tool. Images themselves come from the tool, not from this model.',
                default: self::DEFAULT_IMAGE_MODEL,
                placeholder: self::DEFAULT_IMAGE_MODEL,
            ),
        ];
    }

    public function getCapabilities(): array {
        return ProviderSettingsSchema::capabilities([
            'vision' => true,
            'tools' => true,
            'streaming' => true,
            'effort' => true,
            'native_mcp' => true,
            'audio_in' => true,
            'audio_out' => true,
            'image_out' => true,
        ]);
    }

    /**
     * @return list<string>
     */
    public function getAllowedEfforts(string $model): array {
        return MistralModels::getAllowedEfforts($model);
    }

    /**
     * Resolve `reasoning_effort` for a request: conversation override → user
     * setting → admin setting. Values the model does not accept fall through
     * to the next level; null means "omit the parameter".
     */
    private function resolveEffort(string $model, ?string $override, ?string $userId): ?string {
        $candidates = [$override];
        if ($userId !== null) {
            $candidates[] = $this->config->getUserValue($userId, self::APP_NAME, 'user_effort_mistral', '');
        }
        $candidates[] = $this->config->getAppValue(self::APP_NAME, 'effort_mistral', '');

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && MistralModels::isAllowedEffort($model, $candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    public function listModels(?string $userId = null): ?array {
        if ($this->getApiKey($userId) === '') {
            return null;
        }
        $catalog = $this->fetchModelCatalog($userId);
        if ($catalog->isFailure()) {
            return null;
        }
        $ids = $catalog->ids();
        return $ids !== [] ? $ids : null;
    }

    public function fetchModelCatalog(?string $userId = null): ModelCatalog {
        if ($this->getApiKey($userId) === '') {
            return ModelCatalog::failed($this->getLabel(), 'No Mistral API key configured.');
        }
        try {
            $items = $this->fetchModelItems($userId);
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila Mistral: Could not list models', ['error' => $e->getMessage()]);
            return ModelCatalog::failed($this->getLabel(), $this->errorMessage($e));
        }
        return self::mistralCatalog($items, $this->getLabel(), new \DateTimeImmutable());
    }

    /** Mistral lists every model it serves, so there is no unlisted case. */
    public function assessUnlistedModel(string $model): ?ModelCompatibility {
        return null;
    }

    /**
     * Verdicts from the model cards of `GET /v1/models`
     * (https://docs.mistral.ai/api/endpoint/models; schema BaseModelCard /
     * FTModelCard in https://docs.mistral.ai/openapi.yaml):
     *
     *   - `capabilities.completion_chat` decides whether it chats at all; a
     *     model without it is named for what it does instead (OCR,
     *     moderation, classification, FIM, audio) from its other flags.
     *   - `function_calling` decides tools, `vision` image input.
     *   - `deprecation` (a date-time) with `deprecation_replacement_model`
     *     feeds the lifecycle messages: deprecated until that date, retired
     *     after it — Mistral answers retired ids with a 404.
     *   - `archived` fine-tuned models cannot be called until unarchived.
     *   - Each alias is listed as its own card. The aliases of one model are
     *     folded into a single picker entry; the others stay findable, so a
     *     saved alias still resolves.
     *
     * @param list<array<array-key, mixed>> $items
     */
    public static function mistralCatalog(array $items, string $providerLabel, \DateTimeImmutable $now): ModelCatalog {
        $chatIds = [];
        foreach ($items as $item) {
            if (is_string($item['id'] ?? null) && (($item['capabilities'] ?? [])['completion_chat'] ?? false) === true) {
                $chatIds[$item['id']] = true;
            }
        }
        $suggestion = isset($chatIds[MistralModels::DEFAULT_MODEL]) ? MistralModels::DEFAULT_MODEL : '';

        $listed = [];
        $hidden = [];
        $seen = [];
        foreach ($items as $item) {
            $id = is_string($item['id'] ?? null) ? $item['id'] : '';
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $verdict = self::assessModelCard($id, $item, $suggestion, $now);
            $seen[$id] = true;
            /** @var mixed $aliases */
            $aliases = $item['aliases'] ?? [];
            foreach (is_array($aliases) ? $aliases : [] as $alias) {
                if (is_string($alias) && $alias !== $id && !isset($seen[$alias])) {
                    $seen[$alias] = true;
                    $hidden[] = self::assessModelCard($alias, $item, $suggestion, $now);
                }
            }
            if ($verdict->status === ModelCompatibility::STATUS_RETIRED) {
                $hidden[] = $verdict;
            } else {
                $listed[] = $verdict;
            }
        }
        return ModelCatalog::listed($listed, 'mistral-models', $providerLabel, '', $hidden);
    }

    /** @param array<array-key, mixed> $card */
    private static function assessModelCard(string $id, array $card, string $suggestion, \DateTimeImmutable $now): ModelCompatibility {
        $label = is_string($card['name'] ?? null) && $card['name'] !== $id ? $card['name'] : '';
        $caps = is_array($card['capabilities'] ?? null) ? $card['capabilities'] : null;
        if ($caps === null) {
            return ModelCompatibility::unverified($id, $label, 'Mistral listed it without its capabilities, so AIquila cannot check that it supports chat and tool calling.');
        }
        if (($card['archived'] ?? false) === true) {
            return ModelCompatibility::unavailable($id, $label, 'is archived, so Mistral will not serve it.', [], 'Unarchive it in the Mistral console, or pick another model.');
        }
        $replacement = is_string($card['deprecation_replacement_model'] ?? null) ? $card['deprecation_replacement_model'] : '';
        $deprecation = null;
        if (is_string($card['deprecation'] ?? null) && $card['deprecation'] !== '') {
            try {
                $deprecation = new \DateTimeImmutable($card['deprecation']);
            } catch (\Exception $e) {
                $deprecation = null;
            }
        }
        if ($deprecation !== null && $deprecation <= $now) {
            return ModelCompatibility::retired($id, $label, $deprecation->format('Y-m-d'), $replacement);
        }
        if (($caps['completion_chat'] ?? false) !== true) {
            return ModelCompatibility::cannotChat($id, $label, self::mistralKind($caps), $suggestion);
        }
        if ($deprecation !== null) {
            return ModelCompatibility::deprecated($id, $label, $deprecation->format('Y-m-d'), $replacement);
        }
        return ModelCompatibility::chat($id, $label, ($caps['function_calling'] ?? false) === true, ($caps['vision'] ?? false) === true);
    }

    /**
     * What a model that cannot chat does instead, from its capability flags,
     * in the order a model is most likely to be known for.
     *
     * @param array<array-key, mixed> $caps
     */
    private static function mistralKind(array $caps): string {
        $kinds = [
            'ocr' => 'an OCR model',
            'moderation' => 'a moderation model',
            'classification' => 'a classification model',
            'completion_fim' => 'a code-completion (FIM) model',
            'audio_transcription' => 'a transcription model',
            'audio_transcription_realtime' => 'a transcription model',
            'audio_speech' => 'a text-to-speech model',
        ];
        foreach ($kinds as $flag => $kind) {
            if (($caps[$flag] ?? false) === true) {
                return $kind;
            }
        }
        return '';
    }

    public function probe(?string $userId = null): array {
        $model = $this->getModel($userId);
        if ($this->getApiKey($userId) === '') {
            return ProviderProbe::unconfigured('No Mistral API key configured', $model);
        }
        try {
            return ProviderProbe::fromModels($this->fetchModelIds($userId), $model);
        } catch (\Throwable $e) {
            return ProviderProbe::fromThrowable($e, $this->errorMessage($e), $model);
        }
    }

    /**
     * The /models listing, letting failures out — see the note on
     * AbstractOpenAiCompatibleProvider::fetchModelIds().
     *
     * @return list<string>
     */
    private function fetchModelIds(?string $userId): array {
        $ids = [];
        foreach ($this->fetchModelItems($userId) as $m) {
            if (isset($m['id']) && is_string($m['id'])) {
                $ids[] = $m['id'];
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * The raw model cards. The API wraps them as `{"object": "list", "data":
     * [...]}`; the OpenAPI schema describes a bare array, so both are read.
     *
     * @return list<array<array-key, mixed>>
     */
    private function fetchModelItems(?string $userId): array {
        $client = $this->clientService->newClient();
        $response = $client->get(self::API_BASE . '/models', [
            'headers' => $this->headers($this->getApiKey($userId)),
            'timeout' => 15,
        ]);
        $data = json_decode((string)$response->getBody(), true);
        $items = is_array($data) ? ($data['data'] ?? (array_is_list($data) ? $data : [])) : [];
        return array_values(array_filter(is_array($items) ? $items : [], 'is_array'));
    }

    // ── Non-streaming entry points ──────────────────────────────────────────

    public function ask(string $prompt, string $context = '', ?string $userId = null, array $options = []): array {
        $content = $context !== '' ? "Context:\n$context\n\nQuestion: $prompt" : $prompt;
        return $this->chat([['role' => 'user', 'content' => $content]], $options['system'] ?? null, $userId, $options);
    }

    public function askWithImage(string $prompt, string $base64Image, string $mimeType, ?string $userId = null, ?string $fileId = null, array $options = []): array {
        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mimeType, 'data' => $base64Image]],
                ['type' => 'text', 'text' => $prompt],
            ],
        ]];
        return $this->chat($messages, $options['system'] ?? null, $userId, $this->visionOptions($userId) + $options);
    }

    public function askWithImages(string $prompt, array $images, ?string $userId = null, ?array $fileIds = null, array $options = []): array {
        if ($images === []) {
            return ['error' => 'No images provided'];
        }
        $content = [];
        foreach (array_values($images) as $img) {
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $img['mimeType'], 'data' => $img['base64']]];
        }
        $content[] = ['type' => 'text', 'text' => $prompt];
        return $this->chat([['role' => 'user', 'content' => $content]], $options['system'] ?? null, $userId, $this->visionOptions($userId) + $options);
    }

    /**
     * Force a vision-capable model when the user's configured model cannot
     * accept image input (e.g. the default mistral-small).
     *
     * @return array{model?: string}
     */
    private function visionOptions(?string $userId): array {
        return MistralModels::supportsVision($this->getModel($userId))
            ? []
            : ['model' => MistralModels::VISION_MODEL];
    }

    public function askWithDocument(string $prompt, string $documentData, string $mediaType, string $title = '', ?string $userId = null, bool $cacheDoc = true, bool $citations = true, ?string $fileId = null): array {
        $source = $mediaType === 'application/pdf'
            ? ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($documentData)]
            : ['type' => 'text', 'media_type' => 'text/plain', 'data' => $documentData];
        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'document', 'source' => $source],
                ['type' => 'text', 'text' => $prompt],
            ],
        ]];
        return $this->chat($messages, null, $userId);
    }

    public function chat(array $messages, ?string $system = null, ?string $userId = null, array $options = []): array {
        try {
            $body = $this->buildBody($messages, $system, $userId, $options);
            $data = $this->requestJson($body, $userId);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'chat', $this->lastModel);
        }

        $choice = $data['choices'][0] ?? null;
        if ($choice === null) {
            return ['error' => 'Mistral returned no choices'];
        }
        return [
            'response' => $this->extractMessageText($choice['message']['content'] ?? ''),
            'usage' => $this->extractUsage($data['usage'] ?? []),
            'citations' => [],
        ];
    }

    public function chatWithTools(array $messages, array $tools, callable $toolExecutor, ?string $system = null, ?string $userId = null, array $options = [], int $maxIterations = 10): array {
        // Where this loop's own turns begin: they are returned as tool_trace.
        $traceStart = count($messages);
        $options['tools'] = $tools;
        $total = $this->newUsage();
        $finalText = '';

        for ($i = 0; $i < $maxIterations; $i++) {
            try {
                $body = $this->buildBody($messages, $system, $userId, $options);
                $data = $this->requestJson($body, $userId);
            } catch (\Throwable $e) {
                return $this->handleException($e, 'chatWithTools', $this->lastModel);
            }

            $this->accumulateUsage($total, $data['usage'] ?? []);
            $choice = $data['choices'][0] ?? [];
            $message = $choice['message'] ?? [];
            $text = $this->extractMessageText($message['content'] ?? '');
            $thinking = $this->extractThinkingText($message['content'] ?? '');
            $toolCalls = $message['tool_calls'] ?? [];
            $finalText = $text;

            if ($toolCalls === [] || ($choice['finish_reason'] ?? '') === 'stop') {
                return ['response' => $text, 'usage' => $this->finalizeUsage($total), 'citations' => [], 'tool_trace' => array_slice($messages, $traceStart)];
            }

            $messages[] = $this->assistantMessageFromToolCalls($text, $toolCalls, $thinking);
            $messages[] = ['role' => 'user', 'content' => $this->executeToolCalls($toolCalls, $toolExecutor)];
        }

        $this->logger->warning('AIquila Mistral: chatWithTools reached max iterations', ['maxIterations' => $maxIterations]);
        return ['response' => $finalText ?: 'I was unable to complete the request within the allowed number of tool-use iterations.', 'usage' => $this->finalizeUsage($total), 'citations' => [], 'tool_trace' => array_slice($messages, $traceStart)];
    }

    public function chatToolsTurn(array $messages, array $tools, ?string $system = null, ?string $userId = null, array $options = []): array {
        $options['tools'] = $tools;

        try {
            $body = $this->buildBody($messages, $system, $userId, $options);
            $data = $this->requestJson($body, $userId);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'chatToolsTurn', $this->lastModel);
        }

        $total = $this->newUsage();
        $this->accumulateUsage($total, $data['usage'] ?? []);

        $message = $data['choices'][0]['message'] ?? [];
        $calls = [];
        foreach ($message['tool_calls'] ?? [] as $tc) {
            $name = $tc['function']['name'] ?? '';
            if ($name === '') {
                continue;
            }
            $calls[] = [
                'id' => (string)($tc['id'] ?? ''),
                'name' => (string)$name,
                'arguments' => $this->decodeArguments((string)($tc['function']['arguments'] ?? '')),
            ];
        }

        return [
            'response' => $this->extractMessageText($message['content'] ?? ''),
            'tool_calls' => $calls,
            'usage' => $this->finalizeUsage($total),
        ];
    }

    public function summarize(string $content, ?string $userId = null): array {
        return $this->ask("Summarize the following content concisely:\n\n$content", '', $userId);
    }

    // ── Streaming agentic loop ──────────────────────────────────────────────

    public function chatWithToolsStream(array $messages, array $tools, callable $toolExecutor, ?string $system = null, ?string $userId = null, array $options = [], int $maxIterations = 10): \Generator {
        // Where this loop's own turns begin: they are returned as tool_trace.
        $traceStart = count($messages);
        if (!$this->isConfigured($userId)) {
            yield ['type' => 'error', 'error' => 'No API key configured', 'usage' => null];
            return;
        }
        $options['tools'] = $tools;
        $total = $this->newUsage();

        for ($i = 0; $i < $maxIterations; $i++) {
            $body = $this->buildBody($messages, $system, $userId, $options, true);

            $text = '';
            $thinking = '';
            /** @var array<int, array{id: string, name: string, arguments: string}> $toolAcc */
            $toolAcc = [];
            $finishReason = null;
            $sawDone = false;

            try {
                $stream = $this->openStream($body, $userId);
                $buffer = '';
                while (!feof($stream)) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === false) {
                        break;
                    }
                    $buffer .= $chunk;
                    while (($nl = strpos($buffer, "\n")) !== false) {
                        $line = rtrim(substr($buffer, 0, $nl), "\r");
                        $buffer = substr($buffer, $nl + 1);
                        if ($line === '' || !str_starts_with($line, 'data:')) {
                            continue;
                        }
                        $payload = trim(substr($line, 5));
                        if ($payload === '[DONE]') {
                            $sawDone = true;
                            break 2;
                        }
                        $event = json_decode($payload, true);
                        if (!is_array($event)) {
                            continue;
                        }
                        if (isset($event['usage'])) {
                            $this->accumulateUsage($total, $event['usage']);
                        }
                        $choice = $event['choices'][0] ?? null;
                        if ($choice === null) {
                            continue;
                        }
                        $delta = $choice['delta'] ?? [];
                        // With reasoning on, `content` is a chunk list while the
                        // model thinks and a plain string afterwards.
                        $thinking .= $this->extractThinkingText($delta['content'] ?? '');
                        $deltaText = $this->extractMessageText($delta['content'] ?? '');
                        if ($deltaText !== '') {
                            $text .= $deltaText;
                            yield ['type' => 'text_delta', 'text' => $deltaText];
                        }
                        foreach ($delta['tool_calls'] ?? [] as $tc) {
                            $idx = $tc['index'] ?? 0;
                            if (!isset($toolAcc[$idx])) {
                                $toolAcc[$idx] = ['id' => '', 'name' => '', 'arguments' => ''];
                            }
                            if (isset($tc['id'])) {
                                $toolAcc[$idx]['id'] = $tc['id'];
                            }
                            if (isset($tc['function']['name'])) {
                                $toolAcc[$idx]['name'] = $tc['function']['name'];
                            }
                            if (isset($tc['function']['arguments'])) {
                                $toolAcc[$idx]['arguments'] .= $tc['function']['arguments'];
                            }
                        }
                        if (!empty($choice['finish_reason'])) {
                            $finishReason = $choice['finish_reason'];
                        }
                    }
                }
                if (is_resource($stream)) {
                    fclose($stream);
                }
            } catch (\Throwable $e) {
                $this->logger->error('AIquila Mistral: chatWithToolsStream failed', ['error' => $e->getMessage()]);
                yield ['type' => 'error', 'error' => $this->errorMessage($e, $this->lastModel), 'usage' => $this->finalizeUsage($total)];
                return;
            }

            // EOF without `[DONE]` or a finish_reason means the connection
            // dropped mid-generation — see AbstractOpenAiCompatibleProvider.
            if (!$sawDone && $finishReason === null) {
                yield [
                    'type' => 'error',
                    'error' => 'The connection to Mistral dropped before the reply was complete.',
                    'usage' => $this->finalizeUsage($total),
                ];
                return;
            }

            $toolCalls = $this->normalizeAccumulatedToolCalls($toolAcc);

            if ($toolCalls === [] || $finishReason === 'stop') {
                yield ['type' => 'done', 'usage' => $this->finalizeUsage($total), 'citations' => [], 'tool_trace' => array_slice($messages, $traceStart)];
                return;
            }

            $messages[] = $this->assistantMessageFromToolCalls($text, $toolCalls, $thinking);
            foreach ($toolCalls as $tc) {
                yield ['type' => 'tool_use', 'id' => $tc['id'], 'name' => $tc['function']['name'], 'input' => $this->decodeArguments($tc['function']['arguments'])];
            }
            $toolResults = $this->executeToolCalls($toolCalls, $toolExecutor);
            foreach ($toolResults as $tr) {
                yield ['type' => 'tool_result', 'tool_use_id' => $tr['tool_use_id'], 'output' => $tr['content'], 'is_error' => !empty($tr['is_error'])];
            }
            $messages[] = ['role' => 'user', 'content' => $toolResults];
        }

        $this->logger->warning('AIquila Mistral: chatWithToolsStream reached max iterations', ['maxIterations' => $maxIterations]);
        yield ['type' => 'error', 'error' => 'Max tool-use iterations reached', 'usage' => $this->finalizeUsage($total)];
    }

    // ── Native MCP (Mistral Connectors + Conversations API) ──────────────────

    /**
     * Native MCP path. Hands the conversation to Mistral's Conversations API
     * (`POST /v1/conversations`) with pre-registered MCP connectors attached as
     * tools; Mistral calls each connector directly and streams the result back,
     * so no PHP-side agentic loop is required.
     *
     * Connectors are scoped to the Mistral workspace key that registered them,
     * so this path always authenticates with the app-level (admin) Mistral key,
     * regardless of any per-user key. `$mcpServers` arrives as connector tool
     * entries (`[{type:'connector', connector_id}, …]`) built by NativeMcpService.
     *
     * Yields the same event shape as chatWithToolsStream() / the Anthropic native
     * path so controllers can persist/render either path interchangeably.
     */
    public function chatWithNativeMcp(array $messages, array $mcpServers, ?string $system = null, ?string $userId = null, array $options = []): \Generator {
        $apiKey = $this->getApiKey(null);
        if ($apiKey === '') {
            yield ['type' => 'error', 'error' => 'No admin Mistral API key configured for native MCP.', 'usage' => null];
            return;
        }
        $tools = $this->normalizeConnectorTools($mcpServers);
        if ($tools === []) {
            yield ['type' => 'error', 'error' => 'Native MCP connector enabled but no Mistral connector IDs are configured.', 'usage' => null];
            return;
        }

        $total = $this->newUsage();
        $body = $this->buildConversationBody($messages, $system, $tools, $userId, $options, true);

        // Per-output-index accumulators for streamed connector tool calls.
        /** @var array<int, array{id: string, name: string, arguments: string}> $toolAcc */
        $toolAcc = [];
        $sawDone = false;

        try {
            $stream = $this->openConversationStream($body, $apiKey);
            $buffer = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    break;
                }
                $buffer .= $chunk;
                while (($nl = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $nl), "\r");
                    $buffer = substr($buffer, $nl + 1);
                    if ($line === '' || !str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $payload = trim(substr($line, 5));
                    if ($payload === '[DONE]') {
                        $sawDone = true;
                        break 2;
                    }
                    $event = json_decode($payload, true);
                    if (!is_array($event)) {
                        continue;
                    }

                    switch ($event['type'] ?? '') {
                        case 'message.output.delta':
                            $text = $this->extractMessageText($event['content'] ?? '');
                            if ($text !== '') {
                                yield ['type' => 'text_delta', 'text' => $text];
                            }
                            break;
                        case 'tool.execution.started':
                            $idx = (int)($event['output_index'] ?? 0);
                            $toolAcc[$idx] = [
                                'id' => (string)($event['id'] ?? ''),
                                'name' => (string)($event['name'] ?? ''),
                                'arguments' => (string)($event['arguments'] ?? ''),
                            ];
                            break;
                        case 'tool.execution.delta':
                            $idx = (int)($event['output_index'] ?? 0);
                            if (isset($toolAcc[$idx])) {
                                $toolAcc[$idx]['arguments'] .= (string)($event['arguments'] ?? '');
                            }
                            break;
                        case 'tool.execution.done':
                            $idx = (int)($event['output_index'] ?? 0);
                            $tc = $toolAcc[$idx] ?? [
                                'id' => (string)($event['id'] ?? ''),
                                'name' => (string)($event['name'] ?? ''),
                                'arguments' => '',
                            ];
                            yield [
                                'type' => 'tool_use',
                                'id' => $tc['id'],
                                'name' => $tc['name'],
                                'input' => $this->decodeArguments($tc['arguments']),
                                'server' => 'mistral',
                            ];
                            yield [
                                'type' => 'tool_result',
                                'tool_use_id' => $tc['id'],
                                'output' => $this->extractToolDoneOutput($event),
                                'is_error' => false,
                            ];
                            unset($toolAcc[$idx]);
                            break;
                        case 'conversation.response.done':
                            $this->accumulateUsage($total, $event['usage'] ?? []);
                            break;
                        case 'conversation.response.error':
                            fclose($stream);
                            yield ['type' => 'error', 'error' => (string)($event['message'] ?? 'Mistral conversation error'), 'usage' => $this->finalizeUsage($total)];
                            return;
                        default:
                            break;
                    }
                }
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (\Throwable $e) {
            $this->logger->error('AIquila Mistral: chatWithNativeMcp stream failed', ['error' => $e->getMessage()]);
            yield ['type' => 'error', 'error' => $this->errorMessage($e, $this->lastModel), 'usage' => $this->finalizeUsage($total)];
            return;
        }

        if (!$sawDone) {
            yield [
                'type' => 'error',
                'error' => 'The connection to Mistral dropped before the reply was complete.',
                'usage' => $this->finalizeUsage($total),
            ];
            return;
        }

        yield ['type' => 'done', 'usage' => $this->finalizeUsage($total), 'citations' => []];
    }

    /**
     * Non-streaming convenience: drive chatWithNativeMcp() to completion and
     * return a flat result array compatible with the chat()/chatWithTools()
     * shape (response/model/usage/citations).
     */
    public function chatWithNativeMcpCollect(array $messages, array $mcpServers, ?string $system = null, ?string $userId = null, array $options = []): array {
        $text = '';
        $usage = ['input_tokens' => 0, 'output_tokens' => 0];
        $error = null;

        foreach ($this->chatWithNativeMcp($messages, $mcpServers, $system, $userId, $options) as $event) {
            switch ($event['type'] ?? null) {
                case 'text_delta':
                    $text .= $event['text'] ?? '';
                    break;
                case 'done':
                    $usage = $event['usage'] ?? $usage;
                    break;
                case 'error':
                    $error = $event['error'] ?? 'Unknown error';
                    if (isset($event['usage']) && is_array($event['usage'])) {
                        $usage = $event['usage'];
                    }
                    break;
            }
        }

        if ($error !== null && $text === '') {
            return ['error' => $error, 'model' => $this->getModel($userId), 'usage' => $usage];
        }

        return [
            'response' => $text,
            'model' => $this->getModel($userId),
            'usage' => $usage,
            'citations' => [],
        ];
    }

    /**
     * Build a Conversations API request body from app-format messages.
     */
    private function buildConversationBody(array $messages, ?string $system, array $tools, ?string $userId, array $options, bool $stream, ?string $modelOverride = null): array {
        $model = $modelOverride ?? $this->getModel($userId);
        $this->lastModel = $model;
        $body = [
            'model' => $model,
            'inputs' => $this->toConversationInputs($messages),
            'tools' => $tools,
            'stream' => $stream,
            'store' => false,
        ];
        if ($system !== null && $system !== '') {
            $body['instructions'] = $system;
        }
        $completionArgs = ['max_tokens' => $this->getMaxTokens($userId)];
        $effort = $this->resolveEffort($model, $options['effort'] ?? null, $userId);
        if ($effort !== null) {
            $completionArgs['reasoning_effort'] = $effort;
        }
        foreach (['temperature', 'top_p'] as $key) {
            if (array_key_exists($key, $options)) {
                $completionArgs[$key] = $options[$key];
            }
        }
        if (array_key_exists('stop_sequences', $options)) {
            $completionArgs['stop'] = $options['stop_sequences'];
        }
        $body['completion_args'] = $completionArgs;
        return $body;
    }

    /**
     * Translate app-format (Anthropic-block) history into Conversations API
     * `inputs` entries. Prior tool_use/tool_result blocks are dropped — under
     * native connectors Mistral re-runs tools server-side, so only the
     * user/assistant text + image/document context is replayed.
     *
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    private function toConversationInputs(array $messages): array {
        $inputs = [];
        foreach ($messages as $msg) {
            $role = $msg['role'] ?? 'user';
            if ($role !== 'user' && $role !== 'assistant') {
                $role = 'user';
            }
            $content = $msg['content'] ?? '';

            if (is_string($content)) {
                if ($content !== '') {
                    $inputs[] = ['role' => $role, 'content' => $content];
                }
                continue;
            }
            if (!is_array($content)) {
                continue;
            }

            $blocks = array_values(array_filter(
                $content,
                fn($b) => is_array($b) && in_array($b['type'] ?? '', ['text', 'image', 'document'], true)
            ));
            $parts = $this->toMistralContentParts($blocks);
            if ($parts === []) {
                continue;
            }
            if (count($parts) === 1 && ($parts[0]['type'] ?? '') === 'text') {
                $inputs[] = ['role' => $role, 'content' => $parts[0]['text']];
            } else {
                $inputs[] = ['role' => $role, 'content' => $parts];
            }
        }
        if ($inputs === []) {
            $inputs[] = ['role' => 'user', 'content' => ''];
        }
        return $inputs;
    }

    /**
     * Normalize NativeMcpService connector entries into Conversations API
     * connector tool entries, keeping only those with a non-empty connector_id.
     *
     * @return list<array{type: string, connector_id: string}>
     */
    private function normalizeConnectorTools(array $mcpServers): array {
        $out = [];
        foreach ($mcpServers as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = $entry['connector_id'] ?? null;
            if (is_string($id) && $id !== '') {
                $out[] = ['type' => 'connector', 'connector_id' => $id];
            }
        }
        return $out;
    }

    /**
     * Open a streaming Conversations request. Returns a readable PHP stream
     * resource (Nextcloud detaches the body when `stream => true`).
     *
     * @return resource
     */
    private function openConversationStream(array $body, string $apiKey) {
        $client = $this->clientService->newClient();
        $response = $client->post(self::CONVERSATIONS_URL, [
            'headers' => $this->headers($apiKey) + ['Accept' => 'text/event-stream'],
            'body' => json_encode($body),
            'stream' => true,
            'timeout' => self::STREAM_TIMEOUT,
        ] + $this->sseTransportOptions());
        $stream = $response->getBody();
        if (!is_string($stream) && is_resource($stream)) {
            $this->tuneSseStream($stream);
            return $stream;
        }

        $tmp = fopen('php://temp', 'r+');
        if ($tmp === false) {
            throw new \RuntimeException('Could not open a temporary stream');
        }
        fwrite($tmp, is_string($stream) ? $stream : '');
        rewind($tmp);

        return $tmp;
    }

    /**
     * Extract the answer text from a `content` field. Mistral returns a plain
     * string normally, but a list of chunks when reasoning is on (and for
     * Conversations API deltas). ThinkChunks are skipped here — they are
     * carried separately by extractThinkingText().
     *
     * @param mixed $content
     */
    private function extractMessageText($content): string {
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            $text = '';
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text') {
                    $text .= $part['text'] ?? '';
                }
            }
            return $text;
        }
        return '';
    }

    /**
     * Extract the reasoning trace from a `content` field: the concatenated text
     * of every ThinkChunk (`{type: thinking, thinking: [TextChunk, …]}`).
     *
     * @param mixed $content
     */
    private function extractThinkingText($content): string {
        if (!is_array($content)) {
            return '';
        }
        $text = '';
        foreach ($content as $part) {
            if (!is_array($part) || ($part['type'] ?? '') !== 'thinking') {
                continue;
            }
            $inner = $part['thinking'] ?? '';
            $text .= is_string($inner) ? $inner : $this->extractMessageText($inner);
        }
        return $text;
    }

    /**
     * Flatten the `info` payload of a tool.execution.done event into a string
     * suitable for yielding as a tool_result output.
     */
    private function extractToolDoneOutput(array $event): string {
        $info = $event['info'] ?? null;
        if (is_string($info)) {
            return $info;
        }
        if (is_array($info)) {
            return json_encode($info) ?: '';
        }
        return '';
    }

    // ── Request building / HTTP ─────────────────────────────────────────────

    /**
     * Build a Mistral chat-completions request body from app-format messages.
     */
    private function buildBody(array $messages, ?string $system, ?string $userId, array $options, bool $stream = false): array {
        $model = isset($options['model']) && is_string($options['model']) && $options['model'] !== ''
            ? $options['model']
            : $this->getModel($userId);
        $this->lastModel = $model;
        $body = [
            'model' => $model,
            'max_tokens' => $this->getMaxTokens($userId),
            'messages' => $this->toMistralMessages($messages, $system),
        ];
        if ($stream) {
            $body['stream'] = true;
        }
        $effort = $this->resolveEffort($model, $options['effort'] ?? null, $userId);
        if ($effort !== null) {
            $body['reasoning_effort'] = $effort;
        }
        foreach (['temperature', 'top_p'] as $key) {
            if (array_key_exists($key, $options)) {
                $body[$key] = $options[$key];
            }
        }
        if (array_key_exists('stop_sequences', $options)) {
            $body['stop'] = $options['stop_sequences'];
        }
        $tools = $this->toMistralTools($options['tools'] ?? []);
        if ($tools !== null) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }
        return $body;
    }

    private function requestJson(array $body, ?string $userId): array {
        $client = $this->clientService->newClient();
        $response = $client->post(self::API_BASE . '/chat/completions', [
            'headers' => $this->headers($this->requireApiKey($userId)),
            'body' => json_encode($body),
            'timeout' => (int)$this->config->getAppValue(self::APP_NAME, 'api_timeout', '30'),
        ]);
        $decoded = json_decode((string)$response->getBody(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Mistral returned a non-JSON response');
        }
        return $decoded;
    }

    /**
     * Open a streaming chat-completions request. Returns a readable PHP stream
     * resource (Nextcloud detaches the body when `stream => true`).
     *
     * @return resource
     */
    private function openStream(array $body, ?string $userId) {
        $client = $this->clientService->newClient();
        $response = $client->post(self::API_BASE . '/chat/completions', [
            'headers' => $this->headers($this->requireApiKey($userId)) + ['Accept' => 'text/event-stream'],
            'body' => json_encode($body),
            'stream' => true,
            'timeout' => self::STREAM_TIMEOUT,
        ] + $this->sseTransportOptions());
        $stream = $response->getBody();
        if (!is_string($stream) && is_resource($stream)) {
            $this->tuneSseStream($stream);
            return $stream;
        }

        // Some client backends return the full body instead of a resource;
        // wrap it so the SSE reader can consume it uniformly.
        $tmp = fopen('php://temp', 'r+');
        if ($tmp === false) {
            throw new \RuntimeException('Could not open a temporary stream');
        }
        fwrite($tmp, is_string($stream) ? $stream : '');
        rewind($tmp);

        return $tmp;
    }

    private function requireApiKey(?string $userId): string {
        $key = $this->getApiKey($userId);
        if ($key === '') {
            throw new \RuntimeException('No API key configured');
        }
        return $key;
    }

    /** @return array<string, string> */
    private function headers(string $apiKey): array {
        return [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ];
    }

    // ── Message / tool translation (Anthropic blocks → Mistral) ─────────────

    /**
     * Convert app-format (Anthropic-block) messages to Mistral's OpenAI-style
     * message list. A single app message may expand to several Mistral messages
     * (e.g. a user turn carrying multiple tool_result blocks).
     */
    private function toMistralMessages(array $messages, ?string $system): array {
        // Mid-conversation system messages are a Claude feature; fold them into
        // the user turn, which every chat template accepts.
        $messages = SystemMessages::prepare($messages, false);
        $out = [];
        if ($system !== null && $system !== '') {
            $out[] = ['role' => 'system', 'content' => $system];
        }
        foreach ($messages as $msg) {
            $role = $msg['role'] ?? 'user';
            $content = $msg['content'] ?? '';

            if (is_string($content)) {
                $out[] = ['role' => $role, 'content' => $content];
                continue;
            }
            if (!is_array($content)) {
                continue;
            }

            // tool_result blocks (always carried on a user turn) → role:tool messages.
            $toolResults = array_filter($content, fn($b) => is_array($b) && ($b['type'] ?? '') === 'tool_result');
            if ($toolResults !== []) {
                foreach ($toolResults as $b) {
                    $out[] = [
                        'role' => 'tool',
                        'tool_call_id' => $b['tool_use_id'] ?? '',
                        'content' => is_string($b['content'] ?? null) ? $b['content'] : json_encode($b['content'] ?? ''),
                    ];
                }
                continue;
            }

            // assistant turn with tool_use blocks → tool_calls.
            $toolUses = array_values(array_filter($content, fn($b) => is_array($b) && ($b['type'] ?? '') === 'tool_use'));
            if ($role === 'assistant' && $toolUses !== []) {
                $text = '';
                $thinking = '';
                foreach ($content as $b) {
                    if (!is_array($b)) {
                        continue;
                    }
                    if (($b['type'] ?? '') === 'text') {
                        $text .= $b['text'] ?? '';
                    } elseif (($b['type'] ?? '') === 'thinking') {
                        $thinking .= is_string($b['thinking'] ?? '') ? $b['thinking'] : '';
                    }
                }
                $toolCalls = [];
                foreach ($toolUses as $b) {
                    $toolCalls[] = [
                        'id' => $b['id'] ?? '',
                        'type' => 'function',
                        // `arguments` is the JSON text of an object; an empty input must be "{}", not "[]".
                        'function' => ['name' => $b['name'] ?? '', 'arguments' => json_encode(JsonShape::object($b['input'] ?? null))],
                    ];
                }
                $out[] = [
                    'role' => 'assistant',
                    'content' => $thinking === ''
                        ? $text
                        : [
                            ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => $thinking]]],
                            ['type' => 'text', 'text' => $text],
                        ],
                    'tool_calls' => $toolCalls,
                ];
                continue;
            }

            // user/assistant turn with text/image/document parts.
            $parts = $this->toMistralContentParts($content);
            $out[] = ['role' => $role, 'content' => $parts];
        }
        return $out;
    }

    /**
     * Translate text/image/document content blocks into Mistral content parts.
     *
     * @return list<array<string, mixed>>
     */
    private function toMistralContentParts(array $blocks): array {
        $parts = [];
        foreach ($blocks as $b) {
            if (!is_array($b)) {
                continue;
            }
            $type = $b['type'] ?? '';
            if ($type === 'text') {
                $parts[] = ['type' => 'text', 'text' => $b['text'] ?? ''];
            } elseif ($type === 'image') {
                $source = $b['source'] ?? [];
                if (($source['type'] ?? '') === 'base64') {
                    $dataUri = 'data:' . ($source['media_type'] ?? 'image/jpeg') . ';base64,' . ($source['data'] ?? '');
                    $parts[] = ['type' => 'image_url', 'image_url' => $dataUri];
                }
            } elseif ($type === 'document') {
                $source = $b['source'] ?? [];
                if (($source['type'] ?? '') === 'text') {
                    $parts[] = ['type' => 'text', 'text' => $source['data'] ?? ''];
                } elseif (($source['type'] ?? '') === 'base64') {
                    $dataUri = 'data:' . ($source['media_type'] ?? 'application/pdf') . ';base64,' . ($source['data'] ?? '');
                    $parts[] = ['type' => 'document_url', 'document_url' => $dataUri];
                }
            }
        }
        return $parts;
    }

    /**
     * Convert Anthropic-format tool definitions to Mistral function tools.
     *
     * @return list<array<string, mixed>>|null
     */
    private function toMistralTools(array $tools): ?array {
        if ($tools === []) {
            return null;
        }
        $out = [];
        foreach ($tools as $tool) {
            if (!is_array($tool) || !isset($tool['name'])) {
                continue;
            }
            $out[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'] ?? '',
                    'parameters' => JsonShape::toolInputSchema($tool['input_schema'] ?? null),
                ],
            ];
        }
        return $out !== [] ? $out : null;
    }

    // ── Tool-call helpers (shared by streaming + non-streaming) ──────────────

    /**
     * Build an app-format assistant message from streamed/returned tool calls.
     *
     * $thinking is the reasoning trace, kept as its own block: Mistral's docs
     * are explicit that stripping it before replaying an assistant turn costs
     * coherence across turns, so toMistralMessages() sends it straight back.
     */
    private function assistantMessageFromToolCalls(string $text, array $toolCalls, string $thinking = ''): array {
        $assistantContent = [];
        if ($thinking !== '') {
            $assistantContent[] = ['type' => 'thinking', 'thinking' => $thinking];
        }
        if ($text !== '') {
            $assistantContent[] = ['type' => 'text', 'text' => $text];
        }
        foreach ($toolCalls as $tc) {
            $assistantContent[] = [
                'type' => 'tool_use',
                'id' => $tc['id'] ?? '',
                'name' => $tc['function']['name'] ?? '',
                'input' => $this->decodeArguments($tc['function']['arguments'] ?? ''),
            ];
        }
        return ['role' => 'assistant', 'content' => $assistantContent];
    }

    /**
     * Execute each tool call and return app-format tool_result blocks.
     *
     * @return list<array<string, mixed>>
     */
    private function executeToolCalls(array $toolCalls, callable $toolExecutor): array {
        $results = [];
        foreach ($toolCalls as $tc) {
            $name = $tc['function']['name'] ?? '';
            $input = $this->decodeArguments($tc['function']['arguments'] ?? '');
            $result = $toolExecutor($name, $input);

            $resultContent = '';
            if (isset($result['content']) && is_array($result['content'])) {
                foreach ($result['content'] as $part) {
                    if (($part['type'] ?? '') === 'text') {
                        $resultContent .= $part['text'] ?? '';
                    }
                }
            } else {
                $resultContent = json_encode($result);
            }

            $block = ['type' => 'tool_result', 'tool_use_id' => $tc['id'] ?? '', 'content' => $resultContent];
            if (!empty($result['isError'])) {
                $block['is_error'] = true;
            }
            $results[] = $block;
        }
        return $results;
    }

    /**
     * Convert index-keyed streamed tool-call accumulators into the response
     * tool_calls shape used by the non-streaming path.
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeAccumulatedToolCalls(array $toolAcc): array {
        $out = [];
        ksort($toolAcc);
        foreach ($toolAcc as $tc) {
            if (($tc['name'] ?? '') === '') {
                continue;
            }
            $out[] = [
                'id' => $tc['id'] ?? '',
                'function' => ['name' => $tc['name'], 'arguments' => $tc['arguments'] ?? ''],
            ];
        }
        return $out;
    }

    private function decodeArguments(string $arguments): array {
        if ($arguments === '') {
            return [];
        }
        $decoded = json_decode($arguments, true);
        return is_array($decoded) ? $decoded : [];
    }

    // ── Usage accounting ────────────────────────────────────────────────────

    /** @return array{input: int, output: int} */
    private function newUsage(): array {
        return ['input' => 0, 'output' => 0];
    }

    private function accumulateUsage(array &$total, array $usage): void {
        $total['input'] += (int)($usage['prompt_tokens'] ?? 0);
        $total['output'] += (int)($usage['completion_tokens'] ?? 0);
    }

    /** @return array{input_tokens: int, output_tokens: int, cache_creation_tokens: null, cache_read_tokens: null} */
    private function finalizeUsage(array $total): array {
        return [
            'input_tokens' => $total['input'],
            'output_tokens' => $total['output'],
            'cache_creation_tokens' => null,
            'cache_read_tokens' => null,
        ];
    }

    /** @return array{input_tokens: int, output_tokens: int} */
    private function extractUsage(array $usage): array {
        return [
            'input_tokens' => (int)($usage['prompt_tokens'] ?? 0),
            'output_tokens' => (int)($usage['completion_tokens'] ?? 0),
        ];
    }

    // ── Non-text modalities ─────────────────────────────────────────────────

    /**
     * Transcription via Voxtral (`POST /v1/audio/transcriptions`).
     *
     * The request is multipart rather than JSON: the audio travels as a file
     * part, and the endpoint reads the container format from the filename, so
     * the caller's name is passed through rather than a generic one. Given a
     * stream, cURL reads the part from it while sending, so the recording is
     * never held in memory.
     *
     * The answer is requested as Server-Sent Events (`stream=true`), which
     * changes two things for a long recording. First, a stalled connection is
     * caught by an idle limit (AUDIO_TIMEOUT without a byte) rather than a
     * fixed cap on the whole call, and an hour of audio does not have to
     * finish inside one. Second, the transcript arriving piece by piece feeds
     * the task's progress. cURL hands the response to a sink rather than
     * returning it, so StreamTap decodes the events as they are written.
     * The `transcription.done` event carries the same fields as an
     * unstreamed answer, and an endpoint that ignores `stream` and answers
     * with JSON is still read.
     *
     * A stream that ends without `transcription.done` is an error, even when
     * text arrived before it. Mistral splits a recording into pieces and
     * transcribes them in parallel. When it runs short of capacity for some of
     * them, an unstreamed request fails with 429 `backend_out_of_capacity`, but
     * a streamed one ends with 200 after the pieces that did finish. Returning
     * that text would pass off part of a recording as all of it.
     *
     * `language` is sent whenever it is given, timestamps or not. Mistral
     * once refused it alongside `timestamp_granularities` and now takes both.
     *
     * `diarize` labels each segment with a `speaker_id`; without streaming
     * Mistral requires segment timestamps alongside it, so they are always
     * asked for together. `context_bias` is one repeated form field per
     * entry, capped at CONTEXT_BIAS_MAX.
     */
    public function transcribeAudio(mixed $audio, string $mimeType, string $filename = 'audio', ?string $userId = null, array $options = []): array {
        if ($audio === '') {
            return ['error' => 'No audio to transcribe.'];
        }
        $parts = [
            ['name' => 'model', 'contents' => $this->config->getAppValue(self::APP_NAME, 'mistral_transcribe_model', self::DEFAULT_TRANSCRIBE_MODEL)],
            ['name' => 'file', 'contents' => $audio, 'filename' => $filename],
            ['name' => 'stream', 'contents' => 'true'],
        ];
        $language = $options['language'] ?? '';
        $diarize = ($options['diarize'] ?? false) === true;
        $timestamps = $diarize || ($options['timestamps'] ?? false) === true;
        if (is_string($language) && $language !== '') {
            $parts[] = ['name' => 'language', 'contents' => $language];
        }
        if ($timestamps) {
            $parts[] = ['name' => 'timestamp_granularities', 'contents' => 'segment'];
        }
        if ($diarize) {
            $parts[] = ['name' => 'diarize', 'contents' => 'true'];
        }
        foreach (array_slice(ContextBias::terms($options['contextBias'] ?? null), 0, self::CONTEXT_BIAS_MAX) as $term) {
            $parts[] = ['name' => 'context_bias', 'contents' => $term];
        }

        $progress = TranscriptionProgress::from($options);
        $decoder = new SseDecoder();
        $text = '';
        /** @var list<mixed> $segments */
        $segments = [];
        /** @var array<array-key, mixed>|null $done */
        $done = null;
        $streamed = false;
        // Characters received in text deltas and segments together. With
        // timestamps, the text arrives in the segment events and the deltas
        // are empty.
        $received = 0;
        $onChunk = function (string $chunk) use ($decoder, $progress, &$text, &$segments, &$done, &$streamed, &$received): void {
            foreach ($decoder->feed($chunk) as $event) {
                $payload = json_decode($event['data'], true);
                if (!is_array($payload)) {
                    continue;
                }
                $type = $payload['type'] ?? $event['event'];
                if (is_string($type) && str_starts_with($type, 'transcription.')) {
                    $streamed = true;
                }
                if ($type === 'transcription.text.delta' && is_string($payload['text'] ?? null)) {
                    $text .= $payload['text'];
                    $received += strlen($payload['text']);
                    $progress->answered($received);
                } elseif ($type === 'transcription.segment' || $type === 'transcription.segment.delta') {
                    // Mistral sends `transcription.segment`; the guide's
                    // `.segment.delta` is accepted in case it ever does.
                    $segments[] = $payload;
                    if (is_string($payload['text'] ?? null)) {
                        $received += strlen($payload['text']);
                        $progress->answered($received);
                    }
                } elseif ($type === 'transcription.done') {
                    $done = $payload;
                }
            }
        };

        $sink = fopen('php://temp', 'w+b');
        if ($sink === false) {
            return ['error' => 'Could not buffer the Mistral response.'];
        }
        try {
            StreamTap::attach($sink, $onChunk);
            $headers = $this->headers($this->requireApiKey($userId));
            // Guzzle writes Content-Type itself, boundary included.
            unset($headers['Content-Type']);
            $this->clientService->newClient()->post(self::API_BASE . '/audio/transcriptions', [
                'headers' => $headers,
                'multipart' => $parts,
                'sink' => $sink,
                'timeout' => self::AUDIO_TRANSCRIBE_CEILING,
                'curl' => [
                    CURLOPT_LOW_SPEED_LIMIT => 1,
                    CURLOPT_LOW_SPEED_TIME => self::AUDIO_TIMEOUT,
                ],
            ] + $progress->requestOptions());

            if ($done === null && $streamed) {
                return ['error' => self::TRANSCRIPTION_CUT_OFF];
            }
            if ($done === null) {
                // Not an event stream: an endpoint that answered in one piece.
                rewind($sink);
                $done = json_decode((string)stream_get_contents($sink), true);
            }
            if (!is_array($done)) {
                return ['error' => 'Mistral returned no transcript.'];
            }
            $final = $done['text'] ?? ($text !== '' ? $text : null);
            if (!is_string($final)) {
                return ['error' => 'Mistral returned no transcript.'];
            }
            $usage = $done['usage'] ?? null;
            $result = [
                'response' => $final,
                'usage' => $this->extractUsage(is_array($usage) ? $usage : []),
            ];
            if ($timestamps) {
                $doneSegments = $done['segments'] ?? null;
                $result['segments'] = TranscriptSegments::parse(is_array($doneSegments) && $doneSegments !== [] ? $doneSegments : $segments);
            }
            return $result;
        } catch (\Throwable $e) {
            return $this->handleException($e, 'transcribeAudio');
        } finally {
            // Guzzle wraps the sink in a stream of its own, which may close it first.
            /** @psalm-suppress RedundantCondition */
            if (is_resource($sink)) {
                fclose($sink);
            }
        }
    }

    /**
     * Speech via Voxtral TTS (`POST /v1/audio/speech`).
     *
     * Mistral documents a JSON body carrying base64 in `audio_data`, but the
     * OpenAI-shaped route this mirrors answers with the audio bytes directly.
     * Both are accepted: a body that parses as JSON with that key is decoded,
     * anything else is taken as the bytes themselves.
     */
    public function synthesizeSpeech(string $text, ?string $userId = null, array $options = []): array {
        if (trim($text) === '') {
            return ['error' => 'No text to speak.'];
        }
        // Mistral answers 400 to a request with neither a voice nor ref_audio.
        $voice = $options['voice'] ?? '';
        if (!is_string($voice) || $voice === '') {
            $voice = $this->settingOr('mistral_tts_voice', self::DEFAULT_TTS_VOICE);
        }
        $body = [
            'model' => $this->settingOr('mistral_tts_model', self::DEFAULT_TTS_MODEL),
            'input' => $text,
            'voice_id' => $voice,
            'response_format' => 'mp3',
            'stream' => false,
        ];

        try {
            $client = $this->clientService->newClient();
            $response = $client->post(self::API_BASE . '/audio/speech', [
                'headers' => $this->headers($this->requireApiKey($userId)),
                'body' => json_encode($body),
                'timeout' => self::AUDIO_TIMEOUT,
            ]);
            $audio = $this->decodeSpeechBody((string)$response->getBody());
            if ($audio === '') {
                return ['error' => 'Mistral returned no audio.'];
            }
            return ['audio' => $audio, 'mimeType' => 'audio/mpeg'];
        } catch (\Throwable $e) {
            return $this->handleException($e, 'synthesizeSpeech');
        }
    }

    /** An instance setting, or $default when it is unset or was saved blank. */
    private function settingOr(string $key, string $default): string {
        $value = trim($this->config->getAppValue(self::APP_NAME, $key, ''));
        return $value !== '' ? $value : $default;
    }

    /** Raw audio bytes, whether they arrived raw or base64 inside a JSON envelope. */
    private function decodeSpeechBody(string $body): string {
        if ($body === '' || $body[0] !== '{') {
            return $body;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !isset($decoded['audio_data']) || !is_string($decoded['audio_data'])) {
            return $body;
        }
        $bytes = base64_decode($decoded['audio_data'], true);
        return $bytes === false ? '' : $bytes;
    }

    /**
     * Image generation through the Conversations API.
     *
     * Mistral has no plain images endpoint: generation is a server-side tool the
     * model calls. The same inline-tool path the native MCP connector already
     * uses works here — no agent needs creating — and the model answers with
     * `tool_file` chunks naming files to fetch separately.
     *
     * $count is phrased into the prompt because the model, not the caller,
     * decides how many files the tool emits; callers handle a shorter list.
     */
    public function generateImages(string $prompt, int $count = 1, ?string $userId = null, array $options = []): array {
        if (trim($prompt) === '') {
            return ['error' => 'No prompt to generate from.'];
        }
        $count = max(1, $count);
        $instruction = $count > 1
            ? $prompt . "\n\nGenerate " . $count . ' distinct images for this description.'
            : $prompt;

        $body = $this->buildConversationBody(
            [['role' => 'user', 'content' => $instruction]],
            'Use the image generation tool to produce the requested images. Do not describe them in words.',
            [['type' => 'image_generation']],
            $userId,
            $options,
            false,
            $this->config->getAppValue(self::APP_NAME, 'mistral_image_model', self::DEFAULT_IMAGE_MODEL),
        );

        try {
            $apiKey = $this->requireApiKey($userId);
            $client = $this->clientService->newClient();
            $response = $client->post(self::CONVERSATIONS_URL, [
                'headers' => $this->headers($apiKey),
                'body' => json_encode($body),
                'timeout' => self::AUDIO_TIMEOUT,
            ]);
            $decoded = json_decode((string)$response->getBody(), true);
            if (!is_array($decoded)) {
                return ['error' => 'Mistral returned a non-JSON response'];
            }

            $files = $this->extractToolFiles($decoded);
            if ($files === []) {
                return ['error' => 'Mistral generated no images for this prompt.'];
            }

            $images = [];
            $mimeType = 'image/png';
            foreach (array_slice($files, 0, $count) as $file) {
                $bytes = $this->downloadFile($file['file_id'], $apiKey);
                if ($bytes === '') {
                    continue;
                }
                $images[] = $bytes;
                $mimeType = $this->imageMimeType($file['file_type']);
            }
            if ($images === []) {
                return ['error' => 'Mistral generated images but none could be downloaded.'];
            }

            $usage = $decoded['usage'] ?? null;
            return [
                'images' => $images,
                'mimeType' => $mimeType,
                'usage' => $this->extractUsage(is_array($usage) ? $usage : []),
            ];
        } catch (\Throwable $e) {
            return $this->handleException($e, 'generateImages');
        }
    }

    /**
     * Collect `tool_file` chunks out of a non-streaming conversation response.
     *
     * @param array<string, mixed> $response
     * @return list<array{file_id: string, file_type: string}>
     */
    private function extractToolFiles(array $response): array {
        $files = [];
        foreach ($response['outputs'] ?? [] as $output) {
            if (!is_array($output) || !is_array($output['content'] ?? null)) {
                continue;
            }
            foreach ($output['content'] as $chunk) {
                if (!is_array($chunk) || ($chunk['type'] ?? '') !== 'tool_file') {
                    continue;
                }
                $id = $chunk['file_id'] ?? null;
                if (is_string($id) && $id !== '') {
                    $files[] = ['file_id' => $id, 'file_type' => (string)($chunk['file_type'] ?? 'png')];
                }
            }
        }
        return $files;
    }

    private function downloadFile(string $fileId, string $apiKey): string {
        $response = $this->clientService->newClient()->get(self::API_BASE . '/files/' . rawurlencode($fileId) . '/content', [
            'headers' => ['Authorization' => 'Bearer ' . $apiKey],
            'timeout' => self::AUDIO_TIMEOUT,
        ]);
        return (string)$response->getBody();
    }

    private function imageMimeType(string $fileType): string {
        $type = strtolower($fileType);
        return 'image/' . ($type === 'jpg' ? 'jpeg' : ($type !== '' ? $type : 'png'));
    }

    // ── Errors ──────────────────────────────────────────────────────────────

    private function handleException(\Throwable $e, string $context, string $model = ''): array {
        $this->logger->error("AIquila Mistral: $context error", ['error' => $e->getMessage()]);
        return ['error' => $this->errorMessage($e, $model)];
    }

    /** @param string $model the chat model the failed request named, '' for anything else */
    private function errorMessage(\Throwable $e, string $model = ''): string {
        $msg = $e->getMessage();
        // Mistral answers a retired or unknown model id with a 404
        // (https://docs.mistral.ai/inference/model-lifecycle); the endpoints
        // themselves are fixed, so a 404 on a request that named a model is
        // about that model.
        if ($model !== '' && preg_match('/\b404\b/', $msg) === 1) {
            return ModelCompatibility::missingMessage(
                $model,
                $this->getLabel(),
                'Mistral answers 404 for a model ID that is retired or does not exist; pick a current one from the list on the provider card.',
            );
        }
        if (stripos($msg, '401') !== false || stripos($msg, 'unauthorized') !== false) {
            return 'Invalid Mistral API key. Please check your configuration.';
        }
        if (stripos($msg, '429') !== false) {
            return 'Rate limit exceeded. Please try again later.';
        }
        return 'Mistral API error: ' . $msg;
    }
}
