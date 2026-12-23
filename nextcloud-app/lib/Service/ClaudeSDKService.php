<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\AIquila\Service;

use Anthropic\Beta\AnthropicBeta;
use Anthropic\Bedrock\MantleClient;
use Anthropic\Beta\Messages\BetaMetadata;
use Anthropic\Client;
use Anthropic\Core\BaseClient;
use Anthropic\Core\Contracts\BaseStream;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\FileParam;
use Anthropic\EnforcedSpendLimitReachedException;
use Anthropic\Files\FileMetadata;
use Anthropic\Foundry\Client as FoundryClient;
use Anthropic\Messages\Batches\MessageBatch;
use Anthropic\Messages\Batches\MessageBatchCanceledResult;
use Anthropic\Messages\Batches\MessageBatchErroredResult;
use Anthropic\Messages\Batches\MessageBatchExpiredResult;
use Anthropic\Messages\Batches\MessageBatchIndividualResponse;
use Anthropic\Messages\Batches\MessageBatchSucceededResult;
use Anthropic\Messages\Message;
use Anthropic\Messages\Metadata;
use Anthropic\Messages\Usage;
use Anthropic\Models\ModelInfo;
use OCA\AIquila\Service\Exception\ModelUnavailableException;
use OCA\AIquila\Service\Exception\RefusalException;
use OCA\AIquila\Service\Exception\RequestTimeoutException;
use OCA\AIquila\Service\Exception\SchemaEnforcementException;
use Anthropic\ServiceContracts\MessagesContract;
use OCA\AIquila\Service\Provider\LLMProviderInterface;
use OCA\AIquila\Service\Provider\ModelCatalog;
use OCA\AIquila\Service\Provider\ModelCatalogInterface;
use OCA\AIquila\Service\Provider\ModelCompatibility;
use OCA\AIquila\Service\Provider\ProviderActionsInterface;
use OCA\AIquila\Service\Provider\ProviderProbe;
use OCA\AIquila\Service\Provider\ProviderSettingsSchema;
use OCA\AIquila\Service\Provider\SystemMessages;
use OCA\AIquila\Service\Provider\ThinkingProfileInterface;
use OCA\AIquila\Service\Provider\UnsupportedModalities;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Claude AI Service using official Anthropic PHP SDK
 *
 * This is the new implementation using the official SDK.
 * Provides better error handling, type safety, and streaming support.
 */
class ClaudeSDKService implements LLMProviderInterface, ProviderActionsInterface, ThinkingProfileInterface, ModelCatalogInterface {
    // Anthropic publishes no transcription, speech or image-generation endpoint.
    use UnsupportedModalities;

    protected AppSettings $config;
    protected LoggerInterface $logger;
    protected CredentialService $credentials;
    private ICache $cache;
    private RequestMetadataService $requestMetadata;
    protected string $appName = 'aiquila';

    /**
     * Platform features — the parts of the Claude API that are not the
     * Messages endpoint itself. The Claude API has all of them; the cloud
     * platforms in Provider\Cloud\ each switch off what they do not serve, and
     * every code path that touches one asks platformFeatures() first instead
     * of failing against the platform.
     */
    /** Files API (beta): upload once, reference by file_id. */
    public const FEATURE_FILES_API = 'files_api';
    /** Message Batches API (and with it the batch summary/cowork paths). */
    public const FEATURE_BATCHES = 'batches';
    /** Models API: live model list and per-model capabilities. */
    public const FEATURE_MODELS_API = 'models_api';
    /** Native MCP connector (beta `mcp-client-2025-11-20`). */
    public const FEATURE_NATIVE_MCP = 'native_mcp';
    /**
     * The native MCP connector's successor header `mcp-client-2026-09-15`,
     * sent in place of `mcp-client-2025-11-20`, which it includes. With
     * `inline-tools-2026-09-15` it lets a server be added mid-conversation
     * (McpToolsetChanges). The Claude API and Claude on Google Cloud
     * (Anthropic managed); Claude Platform on AWS and Foundry take only the
     * older header.
     */
    public const FEATURE_MCP_CLIENT_2026_09_15 = 'mcp_client_2026_09_15';
    /** Fast mode (beta `fast-mode-2026-02-01`). */
    public const FEATURE_FAST_MODE = 'fast_mode';
    /** Extended batch output (beta `output-300k-2026-03-24`). */
    public const FEATURE_EXTENDED_BATCH_OUTPUT = 'extended_batch_output';
    /** `service_tier` request parameter (Priority Tier routing). */
    public const FEATURE_SERVICE_TIER = 'service_tier';
    /** `metadata.user_id` request parameter. */
    public const FEATURE_METADATA = 'metadata';
    /** Top-level automatic `cache_control` (explicit breakpoints work everywhere). */
    public const FEATURE_AUTO_CACHE = 'auto_cache';
    /**
     * `role: "system"` entries inside `messages` (GA, model-gated): every
     * platform the docs list, which is all of them.
     */
    public const FEATURE_MID_CONVERSATION_SYSTEM = 'mid_conversation_system';
    /**
     * Server-side refusal fallback (`fallbacks: "default"`, beta
     * `server-side-fallback-2026-07-01`). The Claude API and Claude Models on
     * Google Cloud (Anthropic managed) serve it; other platforms do not.
     */
    public const FEATURE_SERVER_FALLBACK = 'server_fallback';
    /**
     * Task budgets (`output_config.task_budget`, beta `task-budgets-2026-03-13`):
     * the Claude API, Claude Platform on AWS, Vertex AI and Foundry.
     */
    public const FEATURE_TASK_BUDGET = 'task_budget';
    /**
     * Adding and removing tools mid-conversation (`tool_addition` /
     * `tool_removal` system blocks, `defer_loading` tools; beta
     * `mid-conversation-tool-changes-2026-07-01`): every platform, Amazon
     * Bedrock on both routes.
     */
    public const FEATURE_MID_CONVERSATION_TOOL_CHANGES = 'mid_conversation_tool_changes';
    /**
     * Tool definitions by value in `tool_addition` blocks, so a changed tool
     * is redefined in place (beta `inline-tools-2026-09-15`, which also covers
     * the by-reference changes): the Claude API, Claude Platform on AWS,
     * Claude on Google Cloud (Anthropic managed) and Microsoft Foundry. Not
     * Amazon Bedrock or Vertex AI, which keep the reference-only header.
     */
    public const FEATURE_INLINE_TOOLS = 'inline_tools';
    /** Smallest `task_budget.total` the API accepts; smaller is a 400. */
    public const MIN_TASK_BUDGET = 20000;

    private const CAPABILITY_CACHE_TTL = 3600; // 1 hour

    /** Upper bound on models read from one listing, across pages. */
    private const MODEL_LIST_CAP = 5000;
    /** Smallest budget the Messages API accepts for thinking type 'enabled'. */
    public const MIN_THINKING_BUDGET = 1024;
    /** Bumped whenever the cached capability array grows a key. */
    private const CAPABILITY_CACHE_PREFIX = 'v2:';

    /**
     * Above this max_tokens value, non-streaming requests risk HTTP timeouts
     * (Anthropic recommends streaming for outputs over ~16K tokens), so
     * createMessage() transparently switches to the streaming transport.
     */
    private const STREAMING_THRESHOLD = 16384;

    /** Seconds a request may take unless the admin says otherwise; the SDK's own default. */
    public const DEFAULT_REQUEST_TIMEOUT = 600;

    /** Seconds a model metadata lookup may take at most; the static tables answer without it. */
    private const MODEL_LOOKUP_TIMEOUT = 15;

    /** Seconds to go without the lookup after one timed out: a request makes several. */
    private const CAPABILITY_TIMEOUT_TTL = 60;

    /** Seconds a file upload gets at least, however low the request timeout is. */
    private const MIN_UPLOAD_TIMEOUT = 300;

    /**
     * The API accepts at most four cache_control breakpoints per request and
     * rejects a fifth with a 400, so the top-level automatic marker is only
     * added while the explicit markers leave a slot free.
     */
    private const MAX_CACHE_BREAKPOINTS = 4;

    /** Ids of the settings-card actions handled by runAction(). */
    private const ACTION_REVEAL_SALT = 'reveal_metadata_salt';
    private const ACTION_ROTATE_SALT = 'rotate_metadata_salt';

    public function __construct(AppSettings $config, LoggerInterface $logger, CredentialService $credentials, ICacheFactory $cacheFactory, RequestMetadataService $requestMetadata) {
        $this->config = $config;
        $this->logger = $logger;
        $this->credentials = $credentials;
        $this->cache = $cacheFactory->createDistributed('aiquila_model_caps');
        $this->requestMetadata = $requestMetadata;
    }

    public function getId(): string {
        return 'anthropic';
    }

    public function getLabel(): string {
        return 'Claude (Anthropic)';
    }

    /**
     * Which platform features this endpoint serves; see the FEATURE_*
     * constants. The Claude API serves all of them.
     *
     * @return array<string, bool>
     */
    protected function platformFeatures(): array {
        return [
            self::FEATURE_FILES_API => true,
            self::FEATURE_BATCHES => true,
            self::FEATURE_MODELS_API => true,
            self::FEATURE_NATIVE_MCP => true,
            self::FEATURE_MCP_CLIENT_2026_09_15 => true,
            self::FEATURE_FAST_MODE => true,
            self::FEATURE_EXTENDED_BATCH_OUTPUT => true,
            self::FEATURE_SERVICE_TIER => true,
            self::FEATURE_METADATA => true,
            self::FEATURE_AUTO_CACHE => true,
            self::FEATURE_MID_CONVERSATION_SYSTEM => true,
            self::FEATURE_SERVER_FALLBACK => true,
            self::FEATURE_TASK_BUDGET => true,
            self::FEATURE_MID_CONVERSATION_TOOL_CHANGES => true,
            self::FEATURE_INLINE_TOOLS => true,
        ];
    }

    final public function hasFeature(string $feature): bool {
        return $this->platformFeatures()[$feature] ?? false;
    }

    public function supportsNativeMcp(): bool {
        return $this->hasFeature(self::FEATURE_NATIVE_MCP);
    }

    /** Whether this platform serves $model in fast mode. */
    public function supportsFastMode(string $model): bool {
        return $this->hasFeature(self::FEATURE_FAST_MODE) && ClaudeModels::supportsFastMode($model);
    }

    /**
     * Whether `role: "system"` messages go to $model as such; otherwise
     * SystemMessages folds them into the user turn.
     */
    public function supportsMidConversationSystem(string $model): bool {
        // A Foundry deployment name says nothing; its base model does.
        return $this->hasFeature(self::FEATURE_MID_CONVERSATION_SYSTEM)
            && ClaudeModels::supportsMidConversationSystem($this->capabilityModel($model));
    }

    /**
     * Whether a conversation answered by this provider can change its tools
     * between turns without rebuilding the prompt cache (see ToolChanges).
     * Same models as mid-conversation system messages, which carry the change.
     */
    public function supportsMidConversationToolChanges(?string $userId, array $options = []): bool {
        $model = $this->capabilityModel($this->resolveRequestModel($userId, $options));
        return $this->hasFeature(self::FEATURE_MID_CONVERSATION_TOOL_CHANGES)
            && $this->supportsMidConversationSystem($model);
    }

    /**
     * Whether a conversation's changed tools can be redefined in place
     * (ToolChanges by value) rather than starting their state over.
     */
    public function supportsInlineTools(?string $userId, array $options = []): bool {
        return $this->hasFeature(self::FEATURE_INLINE_TOOLS)
            && $this->supportsMidConversationToolChanges($userId, $options);
    }

    /**
     * Whether a native-connector conversation can offer an MCP server that
     * appears mid-conversation without rebuilding the prompt cache
     * (McpToolsetChanges): the toolset goes by value in a `tool_addition`.
     */
    public function supportsMcpToolsetChanges(?string $userId, array $options = []): bool {
        return $this->hasFeature(self::FEATURE_NATIVE_MCP)
            && $this->hasFeature(self::FEATURE_MCP_CLIENT_2026_09_15)
            && $this->supportsInlineTools($userId, $options);
    }

    /** Whether the Message Batches API is available, i.e. the batch paths may be used. */
    public function supportsBatch(): bool {
        return $this->hasFeature(self::FEATURE_BATCHES);
    }

    /**
     * Whether uploads to the Files API are possible and allowed; otherwise
     * callers inline base64. The admin can switch uploads off (app config
     * `files_api`): uploaded files are kept by Anthropic until they expire,
     * so the Files API is not eligible for zero data retention.
     */
    public function supportsFilesApi(): bool {
        return $this->hasFeature(self::FEATURE_FILES_API)
            && in_array($this->appValue('files_api', '1'), ['true', '1'], true);
    }

    public function isConfigured(?string $userId = null): bool {
        return $this->getApiKey($userId) !== '';
    }

    /**
     * Config key for a setting of this provider. The Claude API keeps the
     * unsuffixed keys it has always used; cloud providers namespace theirs
     * (`model_bedrock`, `user_effort_vertex`, …) so each card has its own.
     */
    protected function configKey(string $key): string {
        return $key;
    }

    /** Instance-scope setting, read through configKey(). */
    protected function appValue(string $key, string $default = ''): string {
        return $this->config->getAppValue($this->appName, $this->configKey($key), $default);
    }

    /** User-scope setting, read through configKey(); '' when unset. */
    protected function userValue(string $userId, string $key): string {
        return $this->config->getUserValue($userId, $this->appName, $this->configKey($key), '');
    }

    /** Model used when nothing is configured. */
    protected function defaultModel(): string {
        return ClaudeModels::DEFAULT_MODEL;
    }

    /**
     * Gate for every model ID before it is sent. Identity here: on the Claude
     * API the model only ever travels in the request body. Cloud providers
     * whose SDK puts it in the URL path override this to reject anything that
     * is not a plain identifier.
     *
     * @throws \InvalidArgumentException
     */
    protected function validateModel(string $model): string {
        return $model;
    }

    /**
     * The model whose capability tables apply to $model. Identity here, and
     * ClaudeModels maps platform spellings itself; a platform whose model field
     * can hold an arbitrary deployment name lets the admin say what is behind it.
     */
    protected function capabilityModel(string $model): string {
        return $model;
    }

    /**
     * Client for this endpoint. Cloud subclasses return their platform client;
     * Foundry's and Bedrock Mantle's only implement the Messages endpoint, which
     * is why the return type is the SDK's common base. Paths that need more go
     * through getFullClient().
     */
    protected function getClient(?string $userId = null): BaseClient {
        $apiKey = $this->getApiKey($userId);
        if (!$apiKey) {
            throw new \RuntimeException('No API key configured');
        }

        return new Client(apiKey: $apiKey, requestOptions: $this->clientRequestOptions());
    }

    /**
     * Seconds a request to this provider may take. A stream is only limited
     * until it opens; after that the SDK ends it when it stays silent for
     * five minutes.
     *
     * Separate from `api_timeout`, the other hosted providers' setting: its
     * 30 s would cut off ordinary non-streaming answers here, and saving any
     * of their cards stores it.
     */
    protected function requestTimeout(): int {
        $stored = (int)$this->appValue('claude_timeout', (string)self::DEFAULT_REQUEST_TIMEOUT);
        return $stored > 0 ? $stored : self::DEFAULT_REQUEST_TIMEOUT;
    }

    /**
     * Options every SDK client of this provider is built with.
     *
     * @return array{timeout: float, middleware: list<\Closure(RequestInterface, \Closure): ResponseInterface>}
     */
    protected function clientRequestOptions(): array {
        return [
            'timeout' => (float)$this->requestTimeout(),
            'middleware' => [self::failOnTimeout(...)],
        ];
    }

    /**
     * Ends a request at its first timeout. The SDK would retry it twice; it
     * passes on unchanged any exception that is not a PSR-18 one.
     *
     * @param \Closure(RequestInterface): ResponseInterface $next
     */
    private static function failOnTimeout(RequestInterface $request, \Closure $next): ResponseInterface {
        try {
            return $next($request);
        } catch (APITimeoutException $e) {
            throw new RequestTimeoutException('Request timed out.', 0, $e);
        }
    }

    /**
     * Client for the Files, Models, Batches and beta endpoints. Only reached
     * once the matching platform feature has been checked, so a failure here
     * is a missing gate, not a configuration problem.
     */
    protected function getFullClient(?string $userId = null): Client {
        $client = $this->getClient($userId);
        if (!$client instanceof Client) {
            throw new \RuntimeException($this->getLabel() . ' only serves the Messages API.');
        }
        return $client;
    }

    /** The Messages service of any SDK client this class hands out. */
    protected function messagesService(BaseClient $client): MessagesContract {
        if ($client instanceof Client || $client instanceof FoundryClient || $client instanceof MantleClient) {
            return $client->messages;
        }
        throw new \RuntimeException('SDK client ' . $client::class . ' has no Messages service.');
    }

    /**
     * Get API key (user-specific or admin)
     */
    public function getApiKey(?string $userId = null): string {
        return $this->credentials->getApiKey($userId);
    }

    /**
     * Get configured model, checking user preference first
     */
    public function getModel(?string $userId = null): string {
        if ($userId) {
            $userModel = $this->userValue($userId, 'user_model');
            if ($userModel && $this->acceptsModel($userModel)) return ClaudeModels::resolveModel($userModel);
        }
        $model = ClaudeModels::resolveModel($this->appValue('model', $this->defaultModel()));
        // A stored value the gate refuses (written past the settings API, e.g.
        // with occ) degrades to the default instead of breaking every caller.
        return $this->acceptsModel($model) ? $model : $this->defaultModel();
    }

    private function acceptsModel(string $model): bool {
        try {
            $this->validateModel($model);
            return true;
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('AIquila SDK: Ignoring invalid model id for ' . $this->getId(), ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Get configured max tokens, clamped to the model's output ceiling
     */
    public function getMaxTokens(?string $userId = null): int {
        $stored = (int)$this->appValue('max_tokens', (string)ClaudeModels::DEFAULT_MAX_TOKENS);
        $caps = $this->resolveModelCapabilities($this->getModel($userId), $userId);
        return min($stored, $caps['max_tokens']);
    }

    /**
     * Resolve model capabilities dynamically via the SDK, with caching and static fallback.
     *
     * @return array{max_tokens: int, context_window: int, supports_thinking: bool, supports_thinking_enabled: bool, supports_effort: bool}
     */
    private function resolveModelCapabilities(string $model, ?string $userId = null): array {
        // Versioned so entries written before a shape change are ignored rather
        // than returned with keys missing.
        $cacheKey = self::CAPABILITY_CACHE_PREFIX . $model;
        $cached = $this->cache->get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        // No Models API on this platform: the static tables are the only answer,
        // so do not pay for a request that is certain to fail.
        if (!$this->hasFeature(self::FEATURE_MODELS_API)) {
            return $this->staticCapabilities($model);
        }

        try {
            $client = $this->getFullClient($userId);
            $info = $this->callRetrieveModel($client, $model);

            $caps = [
                'max_tokens' => $info->maxTokens ?? ClaudeModels::getMaxTokenCeiling($model),
                'context_window' => $info->maxInputTokens ?? ClaudeModels::getContextWindow($model),
                'supports_thinking' => $info->capabilities->thinking->supported ?? false,
                'supports_thinking_enabled' => $info->capabilities->thinking->types->enabled->supported ?? false,
                'supports_effort' => $info->capabilities->effort->supported ?? false,
            ];

            $this->cache->set($cacheKey, $caps, self::CAPABILITY_CACHE_TTL);

            $this->logger->debug('AIquila SDK: Resolved model capabilities dynamically', [
                'model' => $model,
                'caps' => $caps,
            ]);

            return $caps;
        } catch (\Throwable $e) {
            $this->logger->debug('AIquila SDK: Falling back to static capabilities', [
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            $caps = $this->staticCapabilities($model);
            if ($e instanceof RequestTimeoutException) {
                $this->cache->set($cacheKey, $caps, self::CAPABILITY_TIMEOUT_TTL);
            }
            return $caps;
        }
    }

    /**
     * Capabilities from the static registry, for when the Models API cannot
     * answer. ClaudeModels maps cloud model IDs to the first-party ones itself.
     *
     * @return array{max_tokens: int, context_window: int, supports_thinking: bool, supports_thinking_enabled: bool, supports_effort: bool}
     */
    private function staticCapabilities(string $model): array {
        $model = $this->capabilityModel($model);
        return [
            'max_tokens' => ClaudeModels::getMaxTokenCeiling($model),
            'context_window' => ClaudeModels::getContextWindow($model),
            'supports_thinking' => ClaudeModels::supportsThinking($model),
            // No static table for per-type support: without a live answer we
            // only claim adaptive, so an explicit budget is refused rather
            // than sent to a model that may reject it.
            'supports_thinking_enabled' => false,
            'supports_effort' => ClaudeModels::supportsEffort($model),
        ];
    }

    /**
     * Build the base request payload for a messages->create() call.
     * Merges model-specific params (thinking, effort, …) so individual
     * calling methods remain model-agnostic.
     *
     * Supported $options keys:
     *   system        (string)  – system prompt text
     *   cache_system  (bool)    – apply ephemeral cache_control to system block
     *   cache_tools   (bool)    – apply ephemeral cache_control to the last tool
     *   auto_cache    (bool)    – request top-level automatic cache_control, which
     *                             lets the API place a breakpoint on the growing
     *                             conversation tail (multi-turn callers only)
     *   stop_sequences (array)
     *   tools          (array)  – Anthropic-format tool definitions
     *   effort         (string) – per-conversation effort override (low…max)
     *   thinking       (bool|string) – thinking override: true/false from a
     *                             conversation, or 'auto'/'on'/'off'
     *   thinking_display (bool) – request readable thinking summaries where
     *                             the model omits them by default
     *   context        (string) – 'task' for background surfaces (Assistant
     *                             tasks, coworkers); picks up task_effort and
     *                             task_thinking before the chat defaults
     *   model          (string) – pin a model for this request
     *   thinking_budget (int)   – explicit thinking budget in tokens; switches
     *                             thinking from adaptive to enabled mode
     *   service_tier   (string) – 'auto' or 'standard_only'; whether the request
     *                             may use purchased priority capacity
     *   speed          (bool)   – per-conversation fast-mode override; true asks
     *                             for `speed: fast` at premium pricing
     *   agentic_loop   (bool)   – set by the tool loops: the request is one step
     *                             of an agentic loop, so a task budget applies
     *   task_budget    (int)    – task budget in tokens for this loop, instead of
     *                             the admin default (agentic loops only)
     */
    /**
     * Model for a single request.
     *
     * A conversation may pin a model (`$options['model']`), which outranks the
     * user preference and the instance default — that is what keeps an existing
     * conversation on the model it started on after the user switches their
     * default. Unknown/blank falls back to the normal resolution.
     */
    private function resolveRequestModel(?string $userId, array $options): string {
        $pinned = $options['model'] ?? null;
        if (is_string($pinned) && $pinned !== '') {
            return $this->validateModel(ClaudeModels::resolveModel($pinned));
        }
        return $this->getModel($userId);
    }

    private function buildRequestParams(
        array   $messages,
        ?string $userId  = null,
        array   $options = []
    ): array {
        $model = $this->resolveRequestModel($userId, $options);
        $caps = $this->resolveModelCapabilities($model, $userId);

        $params = [
            'model'      => $model,
            'max_tokens' => $this->getMaxTokens($userId),
            'messages'   => SystemMessages::prepare($messages, $this->supportsMidConversationSystem($model)),
        ];

        // Pseudonymous attribution for Anthropic's abuse detection. Never the
        // raw UID — see RequestMetadataService.
        $userHash = $this->hasFeature(self::FEATURE_METADATA)
            ? $this->requestMetadata->hashUserId($userId)
            : null;
        if ($userHash !== null) {
            $params['metadata'] = ['user_id' => $userHash];
        }

        $plan = $this->resolveThinkingPlan($model, $caps, $userId, $options, $params['max_tokens']);
        if ($plan['thinking'] !== null) {
            $params['thinking'] = $plan['thinking'];
        }
        if ($plan['effort'] !== null) {
            $params['outputConfig'] = ['effort' => $plan['effort']];
        }
        // JSON outputs: the answer is constrained to the caller's schema. Only
        // where the model takes it and the admin left it on; elsewhere the
        // caller checks a prompted answer itself. Citations are incompatible with it (400), and no
        // caller asks for both.
        if (is_array($options['json_schema'] ?? null) && $this->structuredOutputsEnabled() && ClaudeModels::supportsStructuredOutputs($model)) {
            $params['outputConfig'] = ($params['outputConfig'] ?? []) + [
                'format' => ['type' => 'json_schema', 'schema' => $options['json_schema']],
            ];
        }
        if ($plan['adjustments'] !== []) {
            $this->logger->debug('AIquila SDK: Adjusted thinking/effort for model', [
                'model' => $model,
                'adjustments' => $plan['adjustments'],
            ]);
        }

        // Priority capacity routing. Left unset by default so the account's own
        // Anthropic default applies; no model rejects either value.
        $serviceTier = $this->resolveServiceTier($options['service_tier'] ?? null);
        if ($serviceTier !== null) {
            $params['service_tier'] = $serviceTier;
        }

        // Fast mode. Only ever written as 'fast' — `speed: standard` is the
        // default, so sending it would change the request body (and with it the
        // prompt-cache prefix) for no behavioural gain.
        if ($this->resolveSpeed($options, $model)) {
            $params['speed'] = 'fast';
        }

        // System prompt — cache by default; caller can opt out with cache_system: false.
        // The API silently skips caching for prompts under the model minimum, so it is safe
        // to always mark; large reusable system prompts are the common case.
        if (!empty($options['system'])) {
            $systemBlock = ['type' => 'text', 'text' => $options['system']];
            $cacheSystem = $options['cache_system'] ?? true;
            if ($cacheSystem) {
                $systemBlock['cache_control'] = ['type' => 'ephemeral'];
            }
            $params['system'] = [$systemBlock];
        }

        // API version 2026-10-21 rejects temperature/top_p/top_k with a 400 on
        // every model, so they are never forwarded.
        if (array_key_exists('stop_sequences', $options)) {
            $params['stop_sequences'] = $options['stop_sequences'];
        }

        // Tools — mark the last tool with cache_control so the entire tool block
        // (typically large and reused across turns) becomes a cache breakpoint.
        // Caller can opt out with cache_tools: false.
        if (!empty($options['tools'])) {
            $tools = $options['tools'];
            $cacheTools = $options['cache_tools'] ?? true;
            if ($cacheTools && is_array($tools) && $tools !== []) {
                // A deferred definition cannot carry cache_control, and is not
                // part of the prefix until a tool_addition surfaces it: mark the
                // last tool that is loaded from the start.
                $lastIdx = null;
                foreach ($tools as $idx => $tool) {
                    if (empty($tool['defer_loading'])) {
                        $lastIdx = $idx;
                    }
                }
                if ($lastIdx !== null) {
                    $tools[$lastIdx]['cache_control'] = ['type' => 'ephemeral'];
                }
            }
            $params['tools'] = $tools;
        }

        // Server-side refusal fallback. With "default" the API picks the
        // fallback model per refusal category; on a model without fallback
        // support the request runs on the requested model alone, so it is safe
        // to send on every request. Never forwarded to the Batch API, which
        // rejects it per item (see toBatchParams()).
        if ($this->hasFeature(self::FEATURE_SERVER_FALLBACK) && $this->serverFallbackEnabled()) {
            $params['fallbacks'] = 'default';
        }

        $taskBudget = $this->resolveTaskBudget($model, $options);
        if ($taskBudget !== null) {
            $params['task_budget'] = $taskBudget;
        }

        // Top-level automatic cache_control: the API places a breakpoint on the
        // last cacheable block and moves it forward as the conversation grows, so
        // a tool loop reads back its own history instead of re-processing it on
        // every iteration. Only multi-turn callers opt in — on a single-shot call
        // the breakpoint lands after a one-off tail and bills a cache write that
        // nothing ever reads.
        if (($options['auto_cache'] ?? false)
            && $this->hasFeature(self::FEATURE_AUTO_CACHE)
            && $this->autoCacheEnabled()
            && $this->countExplicitBreakpoints($params) < self::MAX_CACHE_BREAKPOINTS) {
            $params['cache_control'] = ['type' => 'ephemeral'];
        }

        return $params;
    }

    /**
     * Whether top-level automatic caching is allowed on this instance
     * (app config `auto_cache`, default on).
     */
    private function autoCacheEnabled(): bool {
        // Checkboxes have persisted as 'true' or '1' over the app's history.
        return in_array($this->appValue('auto_cache', '1'), ['true', '1'], true);
    }

    /**
     * Whether requests may carry `output_config.format` (app config
     * `structured_outputs`, default on).
     *
     * Organisations with customer-managed encryption keys cannot use it on
     * Fable and Mythos models, and nothing in the API tells them apart, so the
     * admin says so.
     */
    private function structuredOutputsEnabled(): bool {
        return in_array($this->appValue('structured_outputs', '1'), ['true', '1'], true);
    }

    /**
     * Whether server-side refusal fallback is allowed on this instance
     * (app config `server_fallback`, default on).
     */
    private function serverFallbackEnabled(): bool {
        return in_array($this->appValue('server_fallback', '1'), ['true', '1'], true);
    }

    /**
     * Task budget for one request of an agentic loop, or null for none.
     *
     * A task budget is an advisory token ceiling for the whole loop that the
     * model sees counting down, so it paces itself and wraps up instead of
     * being cut off by max_tokens. It only means anything to a loop, so only
     * the tool loops ask for it (`agentic_loop`). A per-request `task_budget`
     * wins over the admin default (`task_budget` on the provider card, blank
     * = off). The value is part of the rendered prompt: it stays the same for
     * every request of a loop, so the prompt cache keeps matching, and
     * `remaining` is never sent because no history is compacted.
     *
     * Skipped where the platform or the model does not take it. An explicit
     * budget below MIN_TASK_BUDGET is an error; an admin default that is
     * invalid is logged and ignored, so one setting cannot break every loop.
     *
     * @throws \InvalidArgumentException
     */
    private function resolveTaskBudget(string $model, array $options): ?int {
        if (($options['agentic_loop'] ?? false) !== true) {
            return null;
        }
        $explicit = $options['task_budget'] ?? null;
        $raw = $explicit ?? $this->appValue('task_budget');
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!$this->hasFeature(self::FEATURE_TASK_BUDGET) || !ClaudeModels::supportsTaskBudget($this->capabilityModel($model))) {
            $this->logger->debug('AIquila SDK: task budget not supported here, sending none', ['model' => $model]);
            return null;
        }
        $budget = is_int($raw) ? $raw : (ctype_digit((string)$raw) ? (int)$raw : null);
        if ($budget !== null && $budget >= self::MIN_TASK_BUDGET) {
            return $budget;
        }
        $message = sprintf('task_budget must be at least %d tokens, got %s.', self::MIN_TASK_BUDGET, (string)$raw);
        if ($explicit !== null) {
            throw new \InvalidArgumentException($message);
        }
        $this->logger->warning('AIquila SDK: Ignoring invalid task_budget default', ['value' => $raw, 'error' => $message]);
        return null;
    }

    /**
     * Count the cache_control markers this request already carries. The
     * automatic breakpoint consumes one of the four available slots, so it must
     * stand down once the explicit markers have taken them all.
     */
    private function countExplicitBreakpoints(array $params): int {
        $count = 0;
        foreach ([$params['system'] ?? [], $params['tools'] ?? []] as $blocks) {
            foreach ($blocks as $block) {
                if (is_array($block) && isset($block['cache_control'])) {
                    $count++;
                }
            }
        }
        foreach ($params['messages'] ?? [] as $message) {
            $content = $message['content'] ?? null;
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $block) {
                if (!is_array($block)) {
                    continue;
                }
                // Document blocks carry the marker on the nested source.
                if (isset($block['cache_control']) || isset($block['source']['cache_control'])) {
                    $count++;
                }
            }
        }
        return $count;
    }

    /**
     * Resolve thinking and effort for one request on one model.
     *
     * @param array{supports_thinking: bool, supports_thinking_enabled: bool, supports_effort: bool, ...} $caps
     *
     * @return array{thinking: array<string, mixed>|null, effort: string|null, state: string, always_on: bool, adjustments: list<string>, mode: string}
     *
     * @throws \InvalidArgumentException when the request asks for a budget the model cannot honour
     */
    private function resolveThinkingPlan(string $model, array $caps, ?string $userId, array $options, int $maxTokens): array {
        $model = $this->capabilityModel($model);
        $mode = $this->resolveThinkingMode($userId, $options);
        // A deliberate "off" is more specific than any budget, so it wins.
        $budget = $mode === ThinkingPolicy::MODE_OFF
            ? null
            : $this->resolveThinkingBudget($options, $model, $caps, $maxTokens);
        $effort = $caps['supports_effort']
            ? $this->resolveEffort($model, $userId, $options)
            : null;

        $plan = ThinkingPolicy::resolve(
            $model,
            $caps['supports_thinking'],
            $mode,
            $budget,
            $effort,
            (bool)($options['thinking_display'] ?? false),
        );
        $plan['mode'] = $mode;
        return $plan;
    }

    /**
     * Effective thinking/effort for a request with these options, without
     * sending anything — what the chat header badge shows.
     *
     * @return array{model: string, mode: string, state: string, always_on: bool, effort: string|null, budget: int|null, adjustments: list<string>}
     */
    public function describeThinking(?string $userId, array $options = []): array {
        $model = $this->resolveRequestModel($userId, $options);
        $caps = $this->resolveModelCapabilities($model, $userId);
        try {
            $plan = $this->resolveThinkingPlan($model, $caps, $userId, $options, $this->getMaxTokens($userId));
        } catch (\InvalidArgumentException $e) {
            // A budget the model refuses surfaces when the message is sent;
            // describe the request as if no budget had been asked for.
            unset($options['thinking_budget']);
            $plan = $this->resolveThinkingPlan($model, $caps, $userId, $options, $this->getMaxTokens($userId));
        }
        return [
            'model' => $model,
            'mode' => $plan['mode'],
            'state' => $plan['state'],
            'always_on' => $plan['always_on'],
            'effort' => $plan['effort'],
            'budget' => $plan['thinking']['budget_tokens'] ?? null,
            'adjustments' => $plan['adjustments'],
        ];
    }

    /**
     * Whether this request comes from a background surface (Assistant tasks,
     * coworkers) rather than an interactive chat.
     */
    private function isTaskRequest(array $options): bool {
        return ($options['context'] ?? null) === 'task';
    }

    /**
     * Resolve the effort level for a request: request override → task default
     * (background requests only) → user preference → admin default → model
     * default. Values not allowed for the model fall through to the next level.
     */
    private function resolveEffort(string $model, ?string $userId, array $options): string {
        $candidates = [$options['effort'] ?? null];
        if ($this->isTaskRequest($options)) {
            $candidates[] = $this->appValue('task_effort');
        }
        if ($userId !== null && $userId !== '') {
            $candidates[] = $this->userValue($userId, 'user_effort');
        }
        $candidates[] = $this->appValue('effort');

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && ClaudeModels::isAllowedEffort($model, $candidate)) {
                return $candidate;
            }
        }
        return ClaudeModels::getEffortLevel($model);
    }

    /**
     * Resolve the thinking mode (auto / on / off): request override → task
     * default (background requests only) → user preference → admin default →
     * auto. A blank value at any level inherits from the next one.
     *
     * The request override is a bool from a conversation (/thinking:on|off)
     * or a mode string from API callers.
     */
    private function resolveThinkingMode(?string $userId, array $options): string {
        $override = $options['thinking'] ?? null;
        if ($override === true) {
            return ThinkingPolicy::MODE_ON;
        }
        if ($override === false) {
            return ThinkingPolicy::MODE_OFF;
        }
        if (is_string($override) && in_array($override, ThinkingPolicy::MODES, true)) {
            return $override;
        }

        $sources = [];
        if ($this->isTaskRequest($options)) {
            $sources[] = $this->appValue('task_thinking');
        }
        if ($userId !== null && $userId !== '') {
            $sources[] = $this->userValue($userId, 'user_thinking');
        }
        $sources[] = $this->appValue('thinking');

        foreach ($sources as $raw) {
            if ($raw !== '') {
                return ThinkingPolicy::normalizeMode($raw);
            }
        }
        return ThinkingPolicy::MODE_AUTO;
    }

    /**
     * Resolve an explicit thinking budget: per-request override → admin default
     * (app config `thinking_budget`, blank = unset) → null, which leaves the
     * adaptive path in charge.
     *
     * A bad per-request value throws, because the caller asked for something
     * specific and silently ignoring it would hide the mistake. A bad *admin*
     * value falls through to null instead, so one wrong setting cannot break
     * every request on the instance.
     *
     * @param array{supports_thinking: bool, supports_thinking_enabled: bool, ...} $caps
     *
     * @throws \InvalidArgumentException when the request asks for a budget the
     *                                   model or max_tokens cannot honour
     */
    private function resolveThinkingBudget(array $options, string $model, array $caps, int $maxTokens): ?int {
        $requested = $options['thinking_budget'] ?? null;
        if ($requested !== null) {
            $budget = $this->validateThinkingBudget($requested, $maxTokens);
            if (!$caps['supports_thinking'] || !$caps['supports_thinking_enabled']) {
                throw new \InvalidArgumentException(
                    sprintf('Model %s does not support an explicit thinking budget; use adaptive thinking instead.', $model)
                );
            }
            return $budget;
        }

        $adminDefault = $this->appValue('thinking_budget');
        if ($adminDefault === '' || !$caps['supports_thinking'] || !$caps['supports_thinking_enabled']) {
            return null;
        }
        try {
            return $this->validateThinkingBudget($adminDefault, $maxTokens);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('AIquila SDK: Ignoring invalid thinking_budget default', [
                'value' => $adminDefault,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * The API requires a budget of at least MIN_THINKING_BUDGET and strictly
     * below max_tokens, which caps thinking and response text together.
     *
     * @throws \InvalidArgumentException
     */
    private function validateThinkingBudget(mixed $value, int $maxTokens): int {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new \InvalidArgumentException('thinking_budget must be an integer number of tokens.');
        }
        $budget = (int)$value;
        if ($budget < self::MIN_THINKING_BUDGET) {
            throw new \InvalidArgumentException(
                sprintf('thinking_budget must be at least %d tokens, got %d.', self::MIN_THINKING_BUDGET, $budget)
            );
        }
        if ($budget >= $maxTokens) {
            throw new \InvalidArgumentException(
                sprintf('thinking_budget must be below max_tokens (%d), got %d.', $maxTokens, $budget)
            );
        }
        return $budget;
    }

    /**
     * Resolve the service tier for a request: per-request override → admin
     * default (app config `service_tier`, blank = unset) → null, which leaves
     * the account's Anthropic default in charge.
     *
     * Values outside the API's enum fall through to the next level rather than
     * throwing: unlike a thinking budget, a wrong tier here cannot be validated
     * against anything the caller can fix, and refusing the request would be a
     * harsher failure than simply not asking for priority capacity.
     */
    private function resolveServiceTier(?string $override): ?string {
        // Priority Tier is a Claude API product; other platforms reject or
        // ignore the field, so it is never sent there.
        if (!$this->hasFeature(self::FEATURE_SERVICE_TIER)) {
            return null;
        }
        if ($override !== null && ClaudeModels::isAllowedServiceTier($override)) {
            return $override;
        }
        $adminDefault = $this->appValue('service_tier');
        if ($adminDefault !== '' && ClaudeModels::isAllowedServiceTier($adminDefault)) {
            return $adminDefault;
        }
        return null;
    }

    /**
     * Whether this request should ask for fast mode: per-request override →
     * admin default (app config `speed_fast`, default off).
     *
     * Only some models have fast mode (supportsFastMode()) and the API rejects the combination
     * at create time, so the model gate is applied here. A per-request `true`
     * on an unsupported model throws — the caller pinned something specific and
     * silently dropping it would hide the mistake — while an *admin* default is
     * logged and ignored, so one instance setting cannot break every request
     * made on a model that has no fast mode.
     *
     * @throws \InvalidArgumentException when the request asks for fast mode on
     *                                   a model that does not support it
     */
    private function resolveSpeed(array $options, string $model): bool {
        $override = $options['speed'] ?? null;
        if ($override !== null) {
            if (!$override) {
                return false;
            }
            if (!$this->hasFeature(self::FEATURE_FAST_MODE)) {
                throw new \InvalidArgumentException(
                    sprintf('Fast mode is not available on %s.', $this->getLabel())
                );
            }
            if (!$this->supportsFastMode($model)) {
                throw new \InvalidArgumentException(
                    sprintf('Model %s does not support fast mode on %s.', $model, $this->getLabel())
                );
            }
            return true;
        }

        $adminDefault = in_array($this->appValue('speed_fast', 'false'), ['true', '1'], true);
        if (!$adminDefault || !$this->hasFeature(self::FEATURE_FAST_MODE)) {
            return false;
        }
        if (!$this->supportsFastMode($model)) {
            $this->logger->debug('AIquila SDK: Ignoring fast-mode default on a model without fast mode', [
                'model' => $model,
            ]);
            return false;
        }
        return true;
    }

    /**
     * Upload bytes to Anthropic's Files API and return the file's metadata.
     * Overridable for testing.
     */
    protected function callFilesUpload(Client $client, FileParam $file, ?int $expiresInSeconds): FileMetadata {
        return $client->files->upload(
            file: $file,
            expiresInSeconds: $expiresInSeconds,
            requestOptions: ['timeout' => (float)max($this->requestTimeout(), self::MIN_UPLOAD_TIMEOUT)],
        );
    }

    /** Delete a file from Anthropic's Files API. Overridable for testing. */
    protected function callFilesDelete(Client $client, string $fileId): void {
        $client->files->delete($fileId);
    }

    /**
     * Upload a file to Anthropic's Files API. The returned id can be passed
     * as `source: { type: 'file', file_id: ... }` on document/image content
     * blocks instead of inlining base64.
     *
     * Without $expiresInSeconds the file stays on Anthropic's side until it is
     * deleted; with it (3600 – 7776000) Anthropic expires it by itself.
     *
     * @return array{id: string, expiresAt: ?int} Anthropic file_id and expiry (unix seconds)
     */
    public function uploadFile(string $bytes, string $filename, string $mimeType, ?string $userId = null, ?int $expiresInSeconds = null): array {
        if (!$this->supportsFilesApi()) {
            throw new \RuntimeException($this->getLabel() . ' has no Files API.');
        }
        $client = $this->getFullClient($userId);
        $param = FileParam::fromString($bytes, $filename, $mimeType);
        $meta = $this->callFilesUpload($client, $param, $expiresInSeconds);
        return ['id' => $meta->id, 'expiresAt' => $meta->expiresAt?->getTimestamp()];
    }

    /**
     * Delete an uploaded file with $userId's key. A file that is already gone
     * counts as deleted.
     */
    public function deleteFile(string $fileId, ?string $userId = null): void {
        try {
            $this->callFilesDelete($this->getFullClient($userId), $fileId);
        } catch (\Anthropic\Core\Exceptions\NotFoundException) {
        }
    }

    /**
     * Build per-request options (extra headers, extra body params). Returns
     * null when none are needed.
     *
     * What rides through here is fast mode and server-side refusal fallback,
     * neither of which the GA `messages->create()` signature has no argument
     *    for. `speed` is a plain top-level body field, so it goes in as an
     *    extra body param (merged by the SDK in Core\BaseClient) together with
     *    its beta flag. That keeps the GA endpoint — and its `Message` return
     *    type — instead of moving every call to `beta->messages`.
     *
     * Beta flags accumulate into a single comma-separated header. Uploaded
     * file_ids need none: the Files API is GA.
     */
    protected function requestOptionsForMessages(array $params): ?array {
        $betas = [];
        $options = [];

        if (($params['speed'] ?? null) === 'fast') {
            $betas[] = AnthropicBeta::FAST_MODE_2026_02_01->value;
            $options['extraBodyParams']['speed'] = 'fast';
        }

        // Exactly this date: `2026-06-01` accepts only the explicit-list
        // form, and any other value rejects `fallbacks` with a 400.
        if (isset($params['fallbacks'])) {
            $betas[] = AnthropicBeta::SERVER_SIDE_FALLBACK_2026_07_01->value;
            $options['extraBodyParams']['fallbacks'] = $params['fallbacks'];
        }

        // inline-tools covers the by-reference changes too, so one header
        // is sent, never both.
        if (ToolChanges::needsInlineTools($params)) {
            $betas[] = AnthropicBeta::INLINE_TOOLS_2026_09_15->value;
        } elseif (ToolChanges::inRequest($params)) {
            $betas[] = AnthropicBeta::MID_CONVERSATION_TOOL_CHANGES_2026_07_01->value;
        }

        // The GA OutputConfig has no task_budget, and extra body params
        // replace a top-level key whole, so output_config goes out in full
        // here — effort included — and supersedes the named argument.
        if (isset($params['task_budget'])) {
            $betas[] = AnthropicBeta::TASK_BUDGETS_2026_03_13->value;
            $options['extraBodyParams']['output_config'] = self::outputConfigWithTaskBudget($params);
        }

        if ($betas !== []) {
            $options['extraHeaders'] = ['anthropic-beta' => implode(',', $betas)];
        }

        return $options === [] ? null : $options;
    }

    /**
     * `output_config` as sent on the wire, with the task budget added.
     *
     * @return array<string, mixed>
     */
    private static function outputConfigWithTaskBudget(array $params): array {
        $config = is_array($params['outputConfig'] ?? null) ? $params['outputConfig'] : [];
        $config['task_budget'] = ['type' => 'tokens', 'total' => (int)$params['task_budget']];
        return $config;
    }

    /**
     * Dispatch a non-streaming create call. Overridable for testing.
     */
    /**
     * Metadata param for a create call, or null when nothing is attached.
     * The SDK property is `userID`; it serializes as `user_id`.
     */
    private function metadataParam(array $params): ?Metadata {
        $userId = $params['metadata']['user_id'] ?? null;
        return is_string($userId) ? Metadata::with(userID: $userId) : null;
    }

    /** Beta-endpoint twin of metadataParam(). */
    private function betaMetadataParam(array $params): ?BetaMetadata {
        $userId = $params['metadata']['user_id'] ?? null;
        return is_string($userId) ? BetaMetadata::with(userID: $userId) : null;
    }

    protected function callCreate(BaseClient $client, array $params): Message {
        return $this->messagesService($client)->create(
            maxTokens: $params['max_tokens'],
            messages: $params['messages'],
            model: $params['model'],
            cacheControl: $params['cache_control'] ?? null,
            system: $params['system'] ?? null,
            thinking: $params['thinking'] ?? null,
            outputConfig: $params['outputConfig'] ?? null,
            stopSequences: $params['stop_sequences'] ?? null,
            tools: $params['tools'] ?? null,
            serviceTier: $params['service_tier'] ?? null,
            metadata: $this->metadataParam($params),
            requestOptions: $this->requestOptionsForMessages($params),
        );
    }

    /**
     * Create a message, transparently using the streaming transport when the
     * requested max_tokens is large enough to risk an HTTP timeout on a plain
     * create call. Callers receive the same Message shape either way.
     */
    protected function createMessage(BaseClient $client, array $params): Message {
        $response = $this->withSystemRoleFallback($params, function (array $params) use ($client): Message {
            if (($params['max_tokens'] ?? 0) > self::STREAMING_THRESHOLD) {
                return $this->createViaStream($client, $params);
            }
            return $this->callCreate($client, $params);
        });
        $this->checkRefusal($response, (string)$params['model']);
        $this->checkSchemaEnforcement($response);
        return $response;
    }

    /**
     * Raise a refusal as an error and record a fallback-served response.
     *
     * A refusal is an HTTP 200 with `stop_reason: "refusal"`; its partial
     * output is incomplete and is dropped with the response. Branch on
     * `stop_reason` only — `stop_details.category` can be null on a refusal.
     * When server-side fallback ran, a refusal here means every model in the
     * chain declined.
     *
     * Both are logged at info as their own signal: neither shows up as an
     * HTTP error, so error-rate monitoring cannot see them.
     *
     * @throws RefusalException
     */
    private function checkRefusal(Message $response, string $requestedModel): void {
        if (FallbackHandoff::servedByFallback($response)) {
            $this->logger->info('AIquila SDK: response served by a fallback model', [
                'requested_model' => $requestedModel,
                'served_by' => $response->model,
            ]);
        }
        if (($response->stopReason ?? null) !== 'refusal') {
            return;
        }
        $category = $response->stopDetails->category ?? null;
        $this->logger->info('AIquila SDK: request refused', [
            'model' => $response->model,
            'category' => $category,
        ]);
        throw new RefusalException(
            is_string($category) ? $category : ($category instanceof \BackedEnum ? (string)$category->value : null),
            $response->stopDetails->explanation ?? null,
            $this->extractUsage($response),
        );
    }

    /**
     * Raise an answer that never matched the requested schema as an error, so
     * no caller parses its cut-off JSON.
     *
     * @throws SchemaEnforcementException
     */
    private function checkSchemaEnforcement(Message $response): void {
        if (($response->stopReason ?? null) !== SchemaEnforcementException::STOP_REASON) {
            return;
        }
        $this->logger->info('AIquila SDK: answer did not match the requested schema', ['model' => $response->model]);
        throw new SchemaEnforcementException($this->extractUsage($response));
    }

    /**
     * Send $params; if the API rejects a `role: "system"` message on this
     * model, send it again with those messages folded into the user turn.
     *
     * ClaudeModels decides up front which models get the role, so this only
     * fires when that table is wrong for a model or a platform. It is logged,
     * so it gets fixed rather than costing a second request forever.
     *
     * @template T
     * @param callable(array): T $send
     * @return T
     */
    private function withSystemRoleFallback(array $params, callable $send): mixed {
        try {
            return $send($params);
        } catch (\Throwable $e) {
            $this->throwIfModelUnavailable($e, (string)($params['model'] ?? ''));
            if (!SystemMessages::contains($params['messages'] ?? []) || !SystemMessages::isRejection($e)) {
                throw $e;
            }
            $this->logger->warning('AIquila SDK: model rejected mid-conversation system messages; folding them into the user turn', [
                'model' => $params['model'] ?? null,
                'error' => $e->getMessage(),
            ]);
            $params['messages'] = SystemMessages::prepare($params['messages'], false);
            return $send($params);
        }
    }

    /**
     * Run a streaming create call and aggregate the events into a final
     * Message equivalent to what a non-streaming create would have returned.
     */
    private function createViaStream(BaseClient $client, array $params): Message {
        $stream = $this->callCreateStream($client, $params);

        /** @var Message|null $base */
        $base = null;
        /** @var array<int, \stdClass> $blocks */
        $blocks = [];
        /** @var array<int, string> $jsonBuffers */
        $jsonBuffers = [];
        $stopReason = null;
        $stopSequence = null;
        $stopDetails = null;
        $outputTokens = 0;
        // After a mid-output handoff `message_start` still names the requested
        // model; the `fallback` block names the one that continued.
        $servedBy = null;

        foreach ($stream as $event) {
            switch ($event->type ?? null) {
                case 'message_start':
                    $base = $event->message;
                    break;

                case 'content_block_start':
                    $idx = $event->index;
                    $cb = $event->contentBlock;
                    $block = new \stdClass();
                    $block->type = $cb->type ?? 'unknown';
                    if ($block->type === 'text') {
                        $block->text = '';
                        $block->citations = [];
                    } elseif ($block->type === 'tool_use') {
                        $block->id = $cb->id ?? '';
                        $block->name = $cb->name ?? '';
                        $block->input = [];
                        $jsonBuffers[$idx] = '';
                    } elseif ($block->type === 'thinking') {
                        $block->thinking = $cb->thinking ?? '';
                        $block->signature = $cb->signature ?? '';
                    } elseif ($block->type === 'redacted_thinking') {
                        $block->data = $cb->data ?? '';
                    } elseif ($block->type === 'fallback') {
                        $handoff = FallbackHandoff::toParam($cb);
                        $block->from = $handoff['from'] ?? null;
                        $block->to = $handoff['to'] ?? null;
                        $block->trigger = $handoff['trigger'] ?? null;
                        $servedBy = FallbackHandoff::servedBy($cb) ?? $servedBy;
                    }
                    $blocks[$idx] = $block;
                    break;

                case 'content_block_delta':
                    $idx = $event->index;
                    $delta = $event->delta;
                    $deltaType = $delta->type ?? null;
                    if ($deltaType === 'text_delta' && isset($blocks[$idx])) {
                        $blocks[$idx]->text = ($blocks[$idx]->text ?? '') . ($delta->text ?? '');
                    } elseif ($deltaType === 'input_json_delta') {
                        $jsonBuffers[$idx] = ($jsonBuffers[$idx] ?? '') . ($delta->partialJSON ?? '');
                    } elseif ($deltaType === 'citations_delta' && isset($blocks[$idx])) {
                        $citation = $delta->citation ?? null;
                        if ($citation !== null) {
                            $blocks[$idx]->citations[] = $citation;
                        }
                    } elseif ($deltaType === 'thinking_delta' && isset($blocks[$idx])) {
                        $blocks[$idx]->thinking = ($blocks[$idx]->thinking ?? '') . ($delta->thinking ?? '');
                    } elseif ($deltaType === 'signature_delta' && isset($blocks[$idx])) {
                        $blocks[$idx]->signature = $delta->signature ?? '';
                    }
                    break;

                case 'content_block_stop':
                    $idx = $event->index;
                    if (isset($blocks[$idx], $jsonBuffers[$idx]) && $blocks[$idx]->type === 'tool_use') {
                        $blocks[$idx]->input = json_decode($jsonBuffers[$idx], true) ?? [];
                    }
                    break;

                case 'message_delta':
                    $stopReason = $event->delta->stopReason ?? $stopReason;
                    $stopSequence = $event->delta->stopSequence ?? $stopSequence;
                    $stopDetails = $event->delta->stopDetails ?? $stopDetails;
                    $outputTokens = $event->usage->outputTokens ?? $outputTokens;
                    break;

                default:
                    break;
            }
        }

        ksort($blocks);
        $blocks = FallbackHandoff::afterHandoff($blocks);

        $usage = Usage::with(
            cacheCreation: null,
            cacheCreationInputTokens: $base?->usage->cacheCreationInputTokens ?? null,
            cacheReadInputTokens: $base?->usage->cacheReadInputTokens ?? null,
            inferenceGeo: $base?->usage->inferenceGeo ?? null,
            inputTokens: $base?->usage->inputTokens ?? 0,
            outputTokens: $outputTokens,
            outputTokensDetails: null,
            serverToolUse: null,
            serviceTier: $base?->usage->serviceTier ?? null,
            speed: $base?->usage->speed ?? null,
        );

        // The accumulated blocks are the loosely-typed stdClass shapes the stream
        // hands us; Message::with() stores them as-is and every reader in this
        // class goes through the same property access.
        /** @psalm-suppress InvalidArgument */
        return Message::with(
            id: $base?->id ?? '',
            container: null,
            content: $blocks,
            diagnostics: null,
            model: $servedBy ?? $base?->model ?? $params['model'],
            stopDetails: $stopDetails,
            stopReason: $stopReason,
            stopSequence: $stopSequence,
            usage: $usage,
        );
    }

    /**
     * Dispatch a streaming create call. Overridable for testing.
     */
    protected function callCreateStream(BaseClient $client, array $params): BaseStream {
        return $this->messagesService($client)->createStream(
            maxTokens: $params['max_tokens'],
            messages: $params['messages'],
            model: $params['model'],
            cacheControl: $params['cache_control'] ?? null,
            system: $params['system'] ?? null,
            thinking: $params['thinking'] ?? null,
            outputConfig: $params['outputConfig'] ?? null,
            stopSequences: $params['stop_sequences'] ?? null,
            tools: $params['tools'] ?? null,
            serviceTier: $params['service_tier'] ?? null,
            metadata: $this->metadataParam($params),
            requestOptions: $this->requestOptionsForMessages($params),
        );
    }

    /**
     * Dispatch models->list(). Returns the raw items array for easy stubbing.
     * @return list<ModelInfo>
     */
    protected function callListModels(Client $client, array $params): array {
        $page = $client->models->list(
            lifecycle: $params['lifecycle'] ?? null,
            limit: $params['limit'] ?? 1000,
        );
        // Follows has_more / last_id; the cap only guards against a cursor
        // that never ends.
        $items = [];
        foreach ($page->pagingEachItem() as $item) {
            $items[] = $item;
            if (count($items) >= self::MODEL_LIST_CAP) {
                break;
            }
        }
        return $items;
    }

    /**
     * Dispatch models->retrieve(). Overridable for testing.
     */
    protected function callRetrieveModel(Client $client, string $modelId): ModelInfo {
        return $client->models->retrieve(
            $modelId,
            requestOptions: ['timeout' => (float)min($this->requestTimeout(), self::MODEL_LOOKUP_TIMEOUT)],
        );
    }

    /**
     * List all available models for this API key.
     * Returns array of model ID strings, or null on error (caller should fall back).
     */
    public function listModels(?string $userId = null): ?array {
        $catalog = $this->fetchModelCatalog($userId);
        if ($catalog === null || $catalog->isFailure()) {
            // The settings service falls back to the static registry, or to
            // the configured model on a platform without one.
            return null;
        }
        return $catalog->ids();
    }

    /**
     * The Models API listing with a verdict per model
     * (https://platform.claude.com/docs/en/api/models/list):
     *
     *   - `lifecycle` active → chat; tool use has no flag because every
     *     Claude chat model has it. `capabilities.image_input` says vision.
     *   - `deprecated` → still selectable, with `retires_at`.
     *   - `retired` models are absent from the default listing, so they are
     *     asked for separately and kept out of the picker: they only explain
     *     why a saved or conversation-pinned id stopped working.
     *   - The replacement suggested is the newest active model of the same
     *     `line` — the API's own grouping, never a guess from the id.
     *
     * Null on a platform without the Models API; those subclasses override.
     */
    public function fetchModelCatalog(?string $userId = null): ?ModelCatalog {
        if (!$this->hasFeature(self::FEATURE_MODELS_API)) {
            return null;
        }
        if (!$this->isConfigured($userId)) {
            return ModelCatalog::failed($this->getLabel(), $this->unconfiguredMessage() . '.');
        }
        try {
            $client = $this->getFullClient($userId);
            $items = $this->callListModels($client, ['limit' => 1000]);
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila SDK: Could not list models', ['provider' => $this->getId(), 'error' => $e->getMessage()]);
            return ModelCatalog::failed($this->getLabel(), $this->listingErrorMessage($e));
        }
        try {
            $retired = $this->callListModels($client, ['limit' => 1000, 'lifecycle' => ['retired']]);
        } catch (\Throwable $e) {
            // Only explanations are lost: the picker is complete without them.
            $this->logger->info('AIquila SDK: Could not list retired models', ['provider' => $this->getId(), 'error' => $e->getMessage()]);
            $retired = [];
        }
        foreach ($items as $m) {
            $this->cacheModelInfoCapabilities($m);
        }
        return self::claudeCatalog($items, $retired, $this->getLabel());
    }

    public function assessUnlistedModel(string $model): ?ModelCompatibility {
        return null;
    }

    /**
     * @param list<ModelInfo> $items   active and deprecated models
     * @param list<ModelInfo> $retired retired models
     */
    public static function claudeCatalog(array $items, array $retired, string $providerLabel, string $source = 'models-api'): ModelCatalog {
        $replacement = self::replacementsByLine($items);
        $models = [];
        foreach ($items as $m) {
            $models[] = self::assessModelInfo($m, $replacement);
        }
        $gone = [];
        foreach ($retired as $m) {
            $gone[] = self::assessModelInfo($m, $replacement);
        }
        return ModelCatalog::listed($models, $source, $providerLabel, '', $gone);
    }

    /**
     * @param array<string, string> $replacement line → display name of its newest active model
     */
    private static function assessModelInfo(ModelInfo $m, array $replacement): ModelCompatibility {
        $date = $m->retiresAt?->format('Y-m-d') ?? '';
        $instead = $m->line !== null ? ($replacement[$m->line] ?? '') : '';
        return match ($m->lifecycle) {
            'retired' => ModelCompatibility::retired($m->id, $m->displayName, $date, $instead),
            'deprecated' => ModelCompatibility::deprecated($m->id, $m->displayName, $date, $instead),
            default => ModelCompatibility::chat($m->id, $m->displayName, true, $m->capabilities?->imageInput->supported),
        };
    }

    /**
     * The newest active model per `line`, by `created_at`, as "Name (id)".
     *
     * @param list<ModelInfo> $items
     * @return array<string, string>
     */
    private static function replacementsByLine(array $items): array {
        $newest = [];
        foreach ($items as $m) {
            if ($m->lifecycle !== 'active' || $m->line === null) {
                continue;
            }
            $current = $newest[$m->line] ?? null;
            if ($current === null || $m->createdAt > $current->createdAt) {
                $newest[$m->line] = $m;
            }
        }
        return array_map(static fn(ModelInfo $m) => $m->displayName !== '' && $m->displayName !== $m->id
            ? $m->displayName . ' (' . $m->id . ')'
            : $m->id, $newest);
    }

    /**
     * Why the Models API listing failed, for the card. The platform card
     * names its own credential; the status light already says the same in
     * more detail, so this stays one sentence.
     */
    protected function listingErrorMessage(\Throwable $e): string {
        return match (true) {
            $e instanceof AuthenticationException => 'the credentials were rejected.',
            $e instanceof PermissionDeniedException => 'these credentials are not allowed to list models.',
            $e instanceof RequestTimeoutException, $e instanceof APITimeoutException => 'the service did not answer in time.',
            $e instanceof APIConnectionException => 'the service could not be reached.',
            default => self::probeDetail($e),
        };
    }

    /**
     * The sentence for a 403. On a cloud platform it is usually the model
     * that is not enabled for the account rather than the key, so the
     * platforms override this with where to enable it.
     */
    protected function permissionDeniedMessage(): string {
        return 'Your API key does not have permission to use this resource.';
    }

    /**
     * A platform's own sentence for an API error only it sends, matched on
     * the error itself rather than its status, or null. Checked before the
     * generic sentences, so a 403 or 400 that has a better one gets it.
     */
    protected function platformErrorMessage(APIStatusException $e): ?string {
        return null;
    }

    /**
     * A 404 on a Messages request means the model: the path is fixed, so the
     * model is the only resource the request names. Rethrown as a
     * ModelUnavailableException carrying the sentence the picker would show.
     */
    private function throwIfModelUnavailable(\Throwable $e, string $model): void {
        if (!$e instanceof NotFoundException || $model === '') {
            return;
        }
        $this->logger->warning('AIquila SDK: model not found', ['provider' => $this->getId(), 'model' => $model] + $this->buildErrorLogContext($e));
        throw new ModelUnavailableException($this->platformErrorMessage($e) ?? $this->modelNotFoundMessage($model), $model, $e);
    }

    /**
     * The sentence for a model the platform answered 404 for. With the
     * Models API, ask it about the id: a retired model is still in its
     * catalogue and gets its retirement date; anything else is missing.
     * Platforms without the Models API override this with their own reasons.
     */
    protected function modelNotFoundMessage(string $model): string {
        if ($this->hasFeature(self::FEATURE_MODELS_API)) {
            try {
                $info = $this->callRetrieveModel($this->getFullClient(), $model);
                if ($info->lifecycle === 'retired') {
                    return ModelCompatibility::retired($info->id, $info->displayName, $info->retiresAt?->format('Y-m-d') ?? '')->message;
                }
            } catch (\Throwable $e) {
                // Unknown to the catalogue as well: missing, as below.
            }
        }
        return ModelCompatibility::missingMessage($model, $this->getLabel(), 'Check the model name, or pick one from the list on the provider card.');
    }

    public function probe(?string $userId = null): array {
        $model = $this->getModel($userId);
        $label = $this->getLabel();
        if (!$this->isConfigured($userId)) {
            return ProviderProbe::unconfigured($this->unconfiguredMessage(), $model);
        }
        try {
            if ($this->hasFeature(self::FEATURE_MODELS_API)) {
                $client = $this->getFullClient($userId);
                $items = $this->callListModels($client, ['limit' => 1000]);
                return ProviderProbe::fromModels(array_map(fn (ModelInfo $m) => $m->id, $items), $model);
            }
            // No model listing to check against: a one-token request proves the
            // credentials, the endpoint and the model in one go.
            $this->callCreate($this->getClient($userId), [
                'model' => $model,
                'max_tokens' => 1,
                'messages' => [['role' => 'user', 'content' => 'ping']],
            ]);
            return ProviderProbe::fromModels([$model], $model);
        } catch (AuthenticationException|PermissionDeniedException $e) {
            // The SDK types these, so no message sniffing is needed here.
            return ProviderProbe::unauthorized($label . ' rejected the credentials: ' . self::probeDetail($e), $model);
        } catch (RateLimitException $e) {
            return ProviderProbe::rateLimited($label . ' is rate-limiting these credentials: ' . self::probeDetail($e), $model);
        } catch (APIConnectionException|RequestTimeoutException $e) {
            return ProviderProbe::unreachable('Could not reach ' . $label . ': ' . self::probeDetail($e), $model);
        } catch (\Throwable $e) {
            return ProviderProbe::fromThrowable($e, $label . ' error: ' . self::probeDetail($e), $model);
        }
    }

    /** Status-light text when isConfigured() is false. */
    protected function unconfiguredMessage(): string {
        return 'No Anthropic API key configured';
    }

    /**
     * The SDK renders its exceptions as a headline plus a pretty-printed JSON
     * body. Only the headline belongs in a tooltip; the full text is already in
     * the log line the status endpoint writes.
     */
    protected static function probeDetail(\Throwable $e): string {
        if ($e instanceof APIStatusException && ($apiMessage = $e->getAPIMessage()) !== null && $apiMessage !== '') {
            return $apiMessage;
        }
        $first = strtok($e->getMessage(), "\n");
        return $first === false ? $e->getMessage() : trim($first);
    }

    /**
     * Retrieve info for a single model ID.
     * Returns ['id' => ..., 'display_name' => ...] or null on error.
     */
    public function retrieveModel(string $modelId, ?string $userId = null): ?array {
        if (!$this->hasFeature(self::FEATURE_MODELS_API)) {
            return null;
        }
        try {
            $client = $this->getFullClient($userId);
            $info   = $this->callRetrieveModel($client, $modelId);

            $this->cacheModelInfoCapabilities($info);

            return ['id' => $info->id, 'display_name' => $info->displayName];
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila SDK: Could not retrieve model', [
                'model' => $modelId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Extract and cache capabilities from a ModelInfo object.
     */
    private function cacheModelInfoCapabilities(ModelInfo $info): void {
        $caps = [
            'max_tokens' => $info->maxTokens ?? ClaudeModels::getMaxTokenCeiling($info->id),
            'context_window' => $info->maxInputTokens ?? ClaudeModels::getContextWindow($info->id),
            'supports_thinking' => $info->capabilities->thinking->supported ?? false,
            'supports_thinking_enabled' => $info->capabilities->thinking->types->enabled->supported ?? false,
            'supports_effort' => $info->capabilities->effort->supported ?? false,
        ];
        $this->cache->set(self::CAPABILITY_CACHE_PREFIX . $info->id, $caps, self::CAPABILITY_CACHE_TTL);
    }

    /**
     * Extract text from a Message response content array.
     */
    private function extractText(Message $response): string {
        $text = '';
        foreach ($response->content as $content) {
            if ($content->type === 'text') {
                $text .= $content->text;
            }
        }
        return $text;
    }

    /**
     * Extract citations from text blocks in a Message response.
     * Returns a flat list of citation entries in API-native shape; an empty
     * list when no document had citations enabled or no citations were emitted.
     *
     * @return list<array<string, mixed>>
     */
    private function extractCitations(Message $response): array {
        $out = [];
        foreach ($response->content as $block) {
            if ($block->type !== 'text') {
                continue;
            }
            $citations = $block->citations ?? null;
            if (!is_array($citations) || $citations === []) {
                continue;
            }
            foreach ($citations as $c) {
                // SDK exposes citation entries as objects; normalise to array.
                $out[] = is_object($c) ? json_decode((string)json_encode($c), true) : $c;
            }
        }
        return $out;
    }

    /**
     * Extract usage data from a Message response, including cache tokens.
     *
     * @return array{input_tokens: int, output_tokens: int, cache_creation_tokens: int|null, cache_read_tokens: int|null, service_tier: string|null, speed: string|null}
     */
    private function extractUsage(Message $response): array {
        return [
            'input_tokens' => $response->usage->inputTokens ?? 0,
            'output_tokens' => $response->usage->outputTokens ?? 0,
            'cache_creation_tokens' => $response->usage->cacheCreationInputTokens,
            'cache_read_tokens' => $response->usage->cacheReadInputTokens,
            // Which tier actually served the request ('standard'/'priority'/
            // 'batch') — not necessarily the one asked for. Null on providers
            // or SDK paths that do not report it.
            'service_tier' => $response->usage->serviceTier ?? null,
            // 'fast' bills at the model's fast-mode rates; null on paths that
            // do not report it.
            'speed' => $response->usage->speed ?? null,
        ];
    }

    /**
     * Log informational response metadata (inference geo, service tier, refusal details)
     * at debug level.
     */
    private function logResponseMetadata(Message $response): void {
        $meta = [];
        if (isset($response->usage->inferenceGeo) && $response->usage->inferenceGeo !== null) {
            $meta['inference_geo'] = $response->usage->inferenceGeo;
        }
        if (isset($response->usage->serviceTier) && $response->usage->serviceTier !== null) {
            $meta['service_tier'] = $response->usage->serviceTier;
        }
        if (isset($response->stopDetails) && $response->stopDetails !== null) {
            $meta['stop_details'] = [
                'type' => $response->stopDetails->type,
                'category' => $response->stopDetails->category ?? null,
                'explanation' => $response->stopDetails->explanation ?? null,
            ];
        }
        if (!empty($meta)) {
            $this->logger->debug('AIquila SDK: Response metadata', $meta);
        }
    }

    /**
     * Shared exception handler for non-streaming calls.
     * Returns ['error' => string].
     */
    private function handleException(\Throwable $e, string $context = ''): array {
        if ($e instanceof RefusalException) {
            // Already logged by checkRefusal(); not an error on our side.
            return $e->toResult();
        }
        if ($e instanceof SchemaEnforcementException) {
            // Already logged by checkSchemaEnforcement().
            return $e->toResult();
        }
        $prefix = $context ? "AIquila SDK: $context" : 'AIquila SDK';
        $logCtx = $this->buildErrorLogContext($e);
        $described = $this->describeSdkException($e);
        if ($described !== null) {
            $this->logger->error("$prefix: {$described[0]}", $logCtx);
            return ['error' => $described[1]];
        }
        $this->logger->error("$prefix: Error", $logCtx + ['class' => get_class($e)]);
        return ['error' => 'Error: ' . $e->getMessage()];
    }

    /**
     * The log headline and the user-facing message for an SDK exception the
     * app reports in its own words, or null for anything else.
     *
     * Since SDK v1.5 the class is picked by HTTP status and then by
     * `error.details.error_code`, so the subclasses are checked before their
     * parents: a spend-limit 429 is a RateLimitException and a 529 an
     * InternalServerException.
     *
     * @return array{string, string}|null
     */
    private function describeSdkException(\Throwable $e): ?array {
        $platform = $e instanceof APIStatusException ? $this->platformErrorMessage($e) : null;
        return match (true) {
            $platform !== null => ['Platform error', $platform],
            $e instanceof ModelUnavailableException => ['Model unavailable', $e->getMessage()],
            $e instanceof AuthenticationException => ['Authentication error', 'Invalid API key. Please check your configuration.'],
            $e instanceof PermissionDeniedException => ['Permission denied', $this->permissionDeniedMessage()],
            $e instanceof EnforcedSpendLimitReachedException => [
                'Spend limit reached',
                'Your Anthropic organization has reached the monthly spend limit of its API tier. Please ask an administrator to raise it.',
            ],
            $e instanceof RateLimitException => ['Rate limit exceeded', 'Rate limit exceeded. Please try again later.'],
            $e instanceof OverloadedException => ['Overloaded', 'Claude is overloaded right now. Please try again in a moment.'],
            $e instanceof InternalServerException => ['Anthropic server error', 'Anthropic API is temporarily unavailable. Please try again later.'],
            $e instanceof RequestTimeoutException => ['Request timeout', $this->timeoutMessage()],
            // The answer had begun, so the setting would not help. Before its parent, APIConnectionException.
            $e instanceof APITimeoutException => ['Response timeout', $this->getLabel() . ' stopped answering partway. Please try again.'],
            $e instanceof APIConnectionException => ['Connection error', 'Connection to Claude API failed: ' . $e->getMessage()],
            default => null,
        };
    }

    private function timeoutMessage(): string {
        return $this->getLabel() . ' did not answer in time. If this keeps happening, an administrator can raise '
            . '"Request timeout" under Advanced on the provider\'s card (now ' . $this->requestTimeout() . ' seconds).';
    }

    /**
     * The text of a stream's `error` event: the app's own wording for the
     * errors describeSdkException() knows, the exception message otherwise.
     */
    private function streamErrorMessage(\Throwable $e): string {
        return $this->describeSdkException($e)[1] ?? $e->getMessage();
    }

    /**
     * Build a log context for an SDK exception: the status, `error.type`,
     * `error.details.error_code` and `error.message` from the response body
     * when it carries them, and the request ID support asks for.
     *
     * @return array{error: string, status?: int, error_type?: string, error_code?: string, api_message?: string, request_id?: string}
     */
    private function buildErrorLogContext(\Throwable $e): array {
        $ctx = ['error' => $e->getMessage()];
        if (!$e instanceof APIStatusException) {
            return $ctx;
        }
        if ($e->status !== null) {
            $ctx['status'] = $e->status;
        }
        $optional = [
            'error_type' => $e->getType(),
            'error_code' => $e->getErrorCode(),
            'api_message' => $e->getAPIMessage(),
            'request_id' => $e->getRequestID(),
        ];
        foreach ($optional as $key => $value) {
            if ($value !== null && $value !== '') {
                $ctx[$key] = $value;
            }
        }
        return $ctx;
    }

    /**
     * Ask Claude a question with optional context
     *
     * @param string $prompt The question/prompt
     * @param string $context Optional context
     * @param string|null $userId User ID for user-specific API key
     * @param array $options Optional: system, stop_sequences, cache_system
     * @return array{response: string, usage?: array, citations?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function ask(
        string  $prompt,
        string  $context = '',
        ?string $userId  = null,
        array   $options = []
    ): array {
        try {
            $client = $this->getClient($userId);

            // Build messages array
            $messages = [];
            if ($context) {
                $messages[] = [
                    'role' => 'user',
                    'content' => "Context:\n$context\n\nQuestion: $prompt"
                ];
            } else {
                $messages[] = ['role' => 'user', 'content' => $prompt];
            }

            $this->logger->debug('AIquila SDK: Sending request', [
                'model' => $this->getModel($userId),
                'max_tokens' => $this->getMaxTokens($userId),
                'user' => $userId
            ]);

            $response = $this->createMessage($client, $this->buildRequestParams($messages, $userId, $options));

            $usage = $this->extractUsage($response);

            $this->logger->info('AIquila SDK: Successful response', [
                'stop_reason' => $response->stopReason ?? 'unknown',
                'usage' => $usage,
            ]);

            $this->logResponseMetadata($response);

            return [
                'response' => $this->extractText($response),
                'usage' => $usage,
                'citations' => $this->extractCitations($response),
            ];

        } catch (\Throwable $e) {
            return $this->handleException($e, 'ask');
        }
    }

    /**
     * Multi-turn conversation: accepts a pre-built messages array.
     *
     * @param array $messages Alternating user/assistant messages, e.g.
     *                        [['role'=>'user','content'=>'...'], ...]
     * @param string|null $system Optional system prompt
     * @param string|null $userId User ID for API key resolution
     * @param array $options Optional: stop_sequences, cache_system
     * @return array{response: string, usage?: array, citations?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function chat(
        array   $messages,
        ?string $system  = null,
        ?string $userId  = null,
        array   $options = []
    ): array {
        try {
            $client = $this->getClient($userId);

            if ($system !== null) {
                $options['system'] = $system;
            }
            // chat() serves both real conversations and one-shot requests that
            // just happen to need structured content blocks (ChatController's
            // mixed image+PDF branch). Only the former has a prefix a later
            // request can read back, and the latter's blocks are large base64
            // payloads — exactly what must not be written to cache for nothing.
            // History is the discriminator: a lone user message is a one-shot.
            $options['auto_cache'] = count($messages) > 1;

            $this->logger->debug('AIquila SDK: chat() request', [
                'model'        => $this->getModel($userId),
                'message_count' => count($messages),
                'has_system'   => $system !== null,
                'user'         => $userId,
            ]);

            $response = $this->createMessage($client, $this->buildRequestParams($messages, $userId, $options));

            $usage = $this->extractUsage($response);

            $this->logger->info('AIquila SDK: chat() response', [
                'stop_reason' => $response->stopReason ?? 'unknown',
                'usage' => $usage,
            ]);

            $this->logResponseMetadata($response);

            return [
                'response' => $this->extractText($response),
                'usage' => $usage,
                'citations' => $this->extractCitations($response),
            ];

        } catch (\Throwable $e) {
            return $this->handleException($e, 'chat');
        }
    }

    /**
     * Agentic tool-use loop: sends messages + tools to Claude, executes tool
     * calls via the provided callback, and loops until Claude produces a final
     * text response or the iteration cap is reached.
     *
     * @param array $messages Conversation messages
     * @param array $tools Anthropic-format tool definitions
     * @param callable $toolExecutor fn(string $name, array $input): array — returns MCP tool result
     * @param string|null $system Optional system prompt
     * @param string|null $userId User ID for API key resolution
     * @param array $options Optional: stop_sequences, cache_system, etc.
     * @param int $maxIterations Safety cap on tool-use loop iterations
     * @return array{response: string, usage?: array, citations?: array, tool_trace?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function chatWithTools(
        array    $messages,
        array    $tools,
        callable $toolExecutor,
        ?string  $system = null,
        ?string  $userId = null,
        array    $options = [],
        int      $maxIterations = 10
    ): array {
        // Where this loop's own turns begin: they are returned as tool_trace.
        $traceStart = count($messages);
        try {
            $client = $this->getClient($userId);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'chatWithTools');
        }

        if ($system !== null) {
            $options['system'] = $system;
        }
        $options['tools'] = $tools;
        // Multi-turn: let the API keep a breakpoint on the growing tail.
        $options['auto_cache'] = true;
        $options['agentic_loop'] = true;

        $totalInputTokens = 0;
        $totalOutputTokens = 0;
        $totalCacheCreationTokens = 0;
        $totalCacheReadTokens = 0;
        // Which tier and speed served the calls: both change the price (UsageCost).
        $serviceTier = null;
        $speed = null;
        $allCitations = [];

        for ($i = 0; $i < $maxIterations; $i++) {
            try {
                $params = $this->buildRequestParams($messages, $userId, $options);
                $response = $this->createMessage($client, $params);
            } catch (\Throwable $e) {
                return $this->handleException($e, 'chatWithTools');
            }

            $totalInputTokens += $response->usage->inputTokens ?? 0;
            $totalOutputTokens += $response->usage->outputTokens ?? 0;
            $totalCacheCreationTokens += $response->usage->cacheCreationInputTokens ?? 0;
            $totalCacheReadTokens += $response->usage->cacheReadInputTokens ?? 0;
            $serviceTier = $response->usage->serviceTier ?? $serviceTier;
            $speed = $response->usage->speed ?? $speed;
            $allCitations = array_merge($allCitations, $this->extractCitations($response));

            $this->logResponseMetadata($response);

            // Check if response contains tool use blocks. Blocks the declined
            // model produced before a fallback handoff are not part of the turn.
            $content = FallbackHandoff::afterHandoff($response->content);
            $toolUseBlocks = [];
            $textParts = [];
            foreach ($content as $block) {
                if ($block->type === 'tool_use') {
                    $toolUseBlocks[] = $block;
                } elseif ($block->type === 'text') {
                    $textParts[] = $block->text;
                }
            }

            // If no tool use, return the text response
            if (empty($toolUseBlocks) || ($response->stopReason ?? '') === 'end_turn') {
                if (empty($toolUseBlocks)) {
                    return [
                        'response' => implode('', $textParts),
                        'usage' => [
                            'input_tokens' => $totalInputTokens,
                            'output_tokens' => $totalOutputTokens,
                            'cache_creation_tokens' => $totalCacheCreationTokens ?: null,
                            'cache_read_tokens' => $totalCacheReadTokens ?: null,
                            'service_tier' => $serviceTier,
                            'speed' => $speed,
                        ],
                        'citations' => $allCitations,
                        'tool_trace' => array_slice($messages, $traceStart),
                    ];
                }
            }

            // Replay the assistant turn in full — thinking blocks included,
            // unmodified and in order. Models with preserved thinking reject a
            // tool loop whose earlier turn lost its thinking.
            $assistantContent = [];
            foreach ($content as $block) {
                $replayed = self::replayableBlock($block);
                if ($replayed !== null) {
                    $assistantContent[] = $replayed;
                }
            }
            $messages[] = ['role' => 'assistant', 'content' => $assistantContent];

            // Execute each tool and build tool_result blocks
            $toolResults = [];
            foreach ($toolUseBlocks as $block) {
                $input = is_array($block->input) ? $block->input : (array)$block->input;
                $result = $toolExecutor($block->name, $input);

                // Convert MCP result to Anthropic tool_result format
                $resultContent = '';
                if (isset($result['content']) && is_array($result['content'])) {
                    foreach ($result['content'] as $part) {
                        if (($part['type'] ?? '') === 'text') {
                            $resultContent .= $part['text'];
                        }
                    }
                } else {
                    $resultContent = json_encode($result);
                }

                $toolResult = [
                    'type' => 'tool_result',
                    'tool_use_id' => $block->id,
                    'content' => $resultContent,
                ];
                if (!empty($result['isError'])) {
                    $toolResult['is_error'] = true;
                }
                $toolResults[] = $toolResult;
            }

            $messages[] = ['role' => 'user', 'content' => $toolResults];

            $this->logger->debug('AIquila SDK: chatWithTools iteration', [
                'iteration' => $i + 1,
                'tool_calls' => count($toolUseBlocks),
            ]);
        }

        // Max iterations reached — return whatever text we have
        $this->logger->warning('AIquila SDK: chatWithTools reached max iterations', [
            'maxIterations' => $maxIterations,
        ]);

        return [
            'response' => implode('', $textParts ?? []) ?: 'I was unable to complete the request within the allowed number of tool-use iterations.',
            'usage' => [
                'input_tokens' => $totalInputTokens,
                'output_tokens' => $totalOutputTokens,
                'cache_creation_tokens' => $totalCacheCreationTokens ?: null,
                'cache_read_tokens' => $totalCacheReadTokens ?: null,
                'service_tier' => $serviceTier,
                'speed' => $speed,
            ],
            'citations' => $allCitations,
            'tool_trace' => array_slice($messages, $traceStart),
        ];
    }

    /**
     * A response content block as a request param for replaying the
     * assistant turn in a tool loop, or null for blocks that are not replayed.
     *
     * @return array<string, mixed>|null
     */
    private static function replayableBlock(object $block): ?array {
        return match ($block->type ?? null) {
            'text' => ['type' => 'text', 'text' => $block->text],
            'thinking' => ['type' => 'thinking', 'thinking' => $block->thinking, 'signature' => $block->signature],
            'redacted_thinking' => ['type' => 'redacted_thinking', 'data' => $block->data],
            // Kept in place: the API validates the thinking around it by position.
            'fallback' => FallbackHandoff::toParam($block),
            'tool_use' => [
                'type' => 'tool_use',
                'id' => $block->id,
                'name' => $block->name,
                'input' => $block->input,
            ],
            default => null,
        };
    }

    /**
     * One model turn with tools, returning the requested calls instead of
     * running them. See LLMProviderInterface::chatToolsTurn().
     *
     * @param array $tools Anthropic-format tool definitions
     * @return array{response: string, tool_calls: list<array{id: string, name: string, arguments: array}>, usage?: array}|array{error: string}
     */
    public function chatToolsTurn(array $messages, array $tools, ?string $system = null, ?string $userId = null, array $options = []): array {
        try {
            $client = $this->getClient($userId);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'chatToolsTurn');
        }

        if ($system !== null) {
            $options['system'] = $system;
        }
        $options['tools'] = $tools;
        // One step of a loop the caller runs (ChatWithToolsProvider).
        $options['agentic_loop'] = true;

        try {
            $params = $this->buildRequestParams($messages, $userId, $options);
            $response = $this->createMessage($client, $params);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'chatToolsTurn');
        }

        $this->logResponseMetadata($response);

        $textParts = [];
        $calls = [];
        foreach (FallbackHandoff::afterHandoff($response->content) as $block) {
            if ($block->type === 'text') {
                $textParts[] = $block->text;
            } elseif ($block->type === 'tool_use') {
                $calls[] = [
                    'id' => (string)$block->id,
                    'name' => (string)$block->name,
                    'arguments' => is_array($block->input) ? $block->input : (array)$block->input,
                ];
            }
        }

        return [
            'response' => implode('', $textParts),
            'tool_calls' => $calls,
            'usage' => [
                'input_tokens' => $response->usage->inputTokens ?? 0,
                'output_tokens' => $response->usage->outputTokens ?? 0,
                'cache_creation_tokens' => ($response->usage->cacheCreationInputTokens ?? 0) ?: null,
                'cache_read_tokens' => ($response->usage->cacheReadInputTokens ?? 0) ?: null,
                'service_tier' => $response->usage->serviceTier ?? null,
                'speed' => $response->usage->speed ?? null,
            ],
        ];
    }

    /**
     * Summarize content using Claude
     *
     * @param string $content Content to summarize
     * @param string|null $userId User ID for user-specific API key
     * @return array{response: string, usage?: array, citations?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function summarize(string $content, ?string $userId = null): array {
        return $this->ask("Summarize the following content concisely:\n\n$content", '', $userId);
    }

    /**
     * Summarize via the Anthropic Batches API (50% input/output token discount).
     *
     * Submits a single-request batch, polls until ended, then fetches and
     * unpacks the result. Same return shape as ask()/summarize() so it is a
     * drop-in for non-interactive callers (TaskProcessing summary provider).
     *
     * Holds the calling worker open for the lifetime of the batch — only suitable
     * for non-interactive paths (`TaskProcessing` runs `process()` from a
     * background job already). Do not use from HTTP request handlers.
     *
     * @return array{response: string, usage: array, citations: array}|array{error: string, error_type: string, refusal_category?: string|null, usage?: array}
     */
    public function summarizeViaBatch(string $content, ?string $userId = null, ?callable $reportProgress = null): array {
        try {
            $messages = [['role' => 'user', 'content' => "Summarize the following content concisely:\n\n$content"]];
            $customId = 'aiquila-summary-' . bin2hex(random_bytes(8));

            // Batch work is background work by definition.
            $batchId = $this->submitBatch([[
                'custom_id' => $customId,
                'messages' => $messages,
                'options' => self::TASK_OPTIONS,
            ]], $userId);
            if ($reportProgress !== null) {
                $reportProgress(0.1);
            }

            $batch = $this->waitForBatch($this->getFullClient($userId), $batchId, $reportProgress);
            if ($batch->processingStatus !== 'ended') {
                throw new \RuntimeException("Batch did not complete: status={$batch->processingStatus}");
            }

            $results = $this->fetchBatchResults($batchId, $userId);
            if (!isset($results[$customId])) {
                throw new \RuntimeException("Batch result for custom_id $customId not found");
            }

            $result = $results[$customId];
            if (isset($result['response'])) {
                $this->logger->info('AIquila SDK: batch summary completed', [
                    'batch_id' => $batchId,
                    'usage' => $result['usage'] ?? null,
                ]);
            }
            return $result;
        } catch (\Throwable $e) {
            return $this->handleException($e, 'summarizeViaBatch');
        }
    }

    // ── Message Batches transport ─────────────────────────────────────────
    //
    // Four thin methods rather than one blocking call, because a batch can
    // take up to 24 hours: a caller that cannot hold a worker open (a cron
    // job) submits, stores the id, and comes back later. summarizeViaBatch()
    // above is the exception — one request, run inside a TaskProcessing
    // worker that already owns a long-running lifecycle, so it may block.

    /** Requests per batch. The API allows far more; this is a cost guard. */
    public const MAX_BATCH_REQUESTS = 500;

    /** Whether the batch being submitted carries the extended-output beta. */
    private bool $batchExtendedOutput = false;

    /**
     * Submit N message requests as a single batch and return its id.
     *
     * Each entry carries the `custom_id` the caller will key results by and
     * the messages to send; `options` is the same per-request option array
     * ask()/chat() accept, so a caller can pin a model or an effort level per
     * request.
     *
     * @param list<array{custom_id: string, messages: list<array<string, mixed>>, options?: array<string, mixed>}> $requests
     *
     * @throws \InvalidArgumentException when the batch is empty, too large, or
     *                                   carries a malformed or duplicated custom_id
     */
    public function submitBatch(array $requests, ?string $userId = null): string {
        if (!$this->supportsBatch()) {
            throw new \RuntimeException($this->getLabel() . ' has no Message Batches API.');
        }
        if ($requests === []) {
            throw new \InvalidArgumentException('Cannot submit an empty batch');
        }
        if (count($requests) > self::MAX_BATCH_REQUESTS) {
            throw new \InvalidArgumentException(
                'Batch holds ' . count($requests) . ' requests, the limit is ' . self::MAX_BATCH_REQUESTS
            );
        }

        $seen = [];
        $built = [];
        foreach ($requests as $request) {
            $customId = (string)($request['custom_id'] ?? '');
            // The API's own constraint. Enforced here so a bad id fails before
            // the whole batch is rejected, naming the offending entry.
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $customId) !== 1) {
                throw new \InvalidArgumentException("Invalid custom_id: '$customId'");
            }
            if (isset($seen[$customId])) {
                throw new \InvalidArgumentException("Duplicate custom_id: '$customId'");
            }
            $seen[$customId] = true;

            $built[$customId] = $this->buildRequestParams($request['messages'], $userId, $request['options'] ?? []);
        }

        // The beta header is one HTTP option for the whole batch, so it can
        // only go on when *every* request in the batch names a model that
        // accepts it — and each request's ceiling has to be derived from the
        // model it actually carries, which a per-request `model` option may
        // have pinned to something other than the instance default.
        $extended = $this->extendedBatchOutputEnabled();
        foreach ($built as $params) {
            if (!ClaudeModels::supportsExtendedOutput((string)$params['model'])) {
                $extended = false;
                break;
            }
        }

        $payload = [];
        foreach ($built as $customId => $params) {
            $payload[] = [
                'custom_id' => $customId,
                'params' => $this->toBatchParams($params, $userId, $extended),
            ];
        }

        // callBatchCreate() cannot take this as a parameter without breaking
        // subclasses that override the seam, so it is parked for the call.
        $this->batchExtendedOutput = $extended;
        try {
            $batch = $this->callBatchCreate($this->getFullClient($userId), $payload);
        } finally {
            $this->batchExtendedOutput = false;
        }
        $this->logger->info('AIquila SDK: batch submitted', [
            'batch_id' => $batch->id,
            'requests' => count($payload),
        ]);

        return $batch->id;
    }

    /**
     * Where a batch has got to. `ended` means every request reached a terminal
     * state — succeeded, errored, canceled or expired — not that they all
     * succeeded.
     *
     * @return array{status: string, ended: bool, counts: array{processing: int, succeeded: int, errored: int, canceled: int, expired: int}}
     */
    public function getBatchStatus(string $batchId, ?string $userId = null): array {
        $batch = $this->callBatchRetrieve($this->getFullClient($userId), $batchId);
        $counts = $batch->requestCounts;

        return [
            'status' => $batch->processingStatus,
            'ended'  => $batch->processingStatus === 'ended',
            'counts' => [
                'processing' => $counts->processing,
                'succeeded'  => $counts->succeeded,
                'errored'    => $counts->errored,
                'canceled'   => $counts->canceled,
                'expired'    => $counts->expired,
            ],
        ];
    }

    /**
     * Every result of an ended batch, keyed by `custom_id`.
     *
     * Results arrive in **any order** — the API makes no promise that they
     * come back in submission order, so they are keyed rather than listed.
     * Reading them positionally would silently pair a request with another
     * request's answer.
     *
     * A `custom_id` that is simply absent from the map has no result at all;
     * that is a condition for the caller to report, not an exception here.
     *
     * @return array<string, array{response: string, usage: array, citations: array}|array{error: string, error_type: string, refusal_category?: string|null, usage?: array}>
     */
    public function fetchBatchResults(string $batchId, ?string $userId = null): array {
        $results = [];
        foreach ($this->callBatchResults($this->getFullClient($userId), $batchId) as $entry) {
            $results[$entry->customID] = $this->convertBatchResult($entry);
        }
        return $results;
    }

    /**
     * Ask the API to stop a batch. Requests already in flight still finish and
     * are still billed, so this is a best-effort stop, not an undo.
     */
    public function cancelBatch(string $batchId, ?string $userId = null): bool {
        try {
            $this->callBatchCancel($this->getFullClient($userId), $batchId);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila SDK: batch cancel failed', [
                'batch_id' => $batchId,
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * Convert the snake_case Messages API params shape produced by
     * buildRequestParams() into the camelCase shape required by
     * BatchCreateParams\Request\Params.
     */
    private function toBatchParams(array $params, ?string $userId = null, bool $extended = false): array {
        $out = [
            // Not $params['max_tokens']: that was clamped for the synchronous
            // API. Batches may go higher when the extended-output beta applies.
            'maxTokens' => $this->batchMaxTokens((string)$params['model'], $userId, $extended),
            'messages'  => $params['messages'],
            'model'     => $params['model'],
        ];
        foreach (['system', 'thinking', 'outputConfig', 'tools'] as $k) {
            if (isset($params[$k])) {
                $out[$k] = $params[$k];
            }
        }
        if (isset($params['stop_sequences'])) {
            $out['stopSequences'] = $params['stop_sequences'];
        }
        if (isset($params['service_tier'])) {
            $out['serviceTier'] = $params['service_tier'];
        }
        // `speed` is deliberately not forwarded: fast mode is not available on
        // the Batch API, and batch work is not latency-sensitive anyway.
        // Neither is `fallbacks`: the Batch API turns a request carrying it
        // into an errored result, so a batch refusal stays a refusal.
        // The SDK model wants a Metadata object here, not our snake_case array.
        $metadata = $this->metadataParam($params);
        if ($metadata !== null) {
            $out['metadata'] = $metadata;
        }
        return $out;
    }

    /**
     * Poll a batch until processingStatus === 'ended', reporting progress.
     *
     * Polls every 5 s up to ~20 min. The Anthropic API guarantees batches
     * complete within 24 h; for one-request summaries the typical end-to-end
     * latency is single-digit seconds.
     */
    private function waitForBatch(Client $client, string $batchId, ?callable $reportProgress): MessageBatch {
        $maxAttempts = 240;
        for ($i = 0; $i < $maxAttempts; $i++) {
            $batch = $this->callBatchRetrieve($client, $batchId);
            if ($batch->processingStatus === 'ended') {
                if ($reportProgress !== null) {
                    $reportProgress(0.95);
                }
                return $batch;
            }
            if ($reportProgress !== null) {
                $progress = min(0.9, 0.1 + ((float)$i / (float)$maxAttempts) * 0.8);
                $reportProgress($progress);
            }
            $this->sleepBetweenBatchPolls();
        }
        throw new \RuntimeException("Batch $batchId did not complete within poll window");
    }

    /**
     * Convert one MessageBatchIndividualResponse into the array shape used by
     * other ClaudeSDKService entry points.
     *
     * Every failure carries an `error_type` alongside the human-readable
     * `error`, because a caller submitting many requests has to tell the
     * outcomes apart to report them: an errored request may be worth retrying,
     * an expired one means the batch ran out of time, and a refused one never
     * will be. The Batch API offers no server-side refusal `fallbacks` and
     * returns no `fallback_credit_token`, so a refusal is terminal for that
     * request — whether to re-issue it synchronously is the caller's decision.
     *
     * A refusal arrives as a *succeeded* result whose message stopped with
     * `refusal`, not as an error, so it has to be unpacked before the text is
     * read; otherwise it would surface as an empty response.
     *
     * @return array{response: string, usage: array, citations: array}|array{error: string, error_type: string, refusal_category?: string|null, usage?: array}
     */
    private function convertBatchResult(MessageBatchIndividualResponse $entry): array {
        $r = $entry->result;
        if ($r instanceof MessageBatchSucceededResult) {
            if (($r->message->stopReason ?? null) === 'refusal') {
                return [
                    'error'            => $r->message->stopDetails->explanation
                        ?? 'Request refused by the safety classifiers',
                    'error_type'       => 'refused',
                    'refusal_category' => $r->message->stopDetails->category ?? null,
                ];
            }
            if (($r->message->stopReason ?? null) === SchemaEnforcementException::STOP_REASON) {
                return (new SchemaEnforcementException($this->extractUsage($r->message)))->toResult();
            }
            return [
                'response'  => $this->extractText($r->message),
                'usage'     => $this->extractUsage($r->message),
                'citations' => $this->extractCitations($r->message),
            ];
        }
        if ($r instanceof MessageBatchErroredResult) {
            $message = $r->error->error->message ?? 'Batch request errored';
            $type = $r->error->error->type ?? null;
            return [
                'error'      => $type !== null ? "$type: $message" : $message,
                'error_type' => 'errored',
            ];
        }
        if ($r instanceof MessageBatchCanceledResult) {
            return ['error' => 'Batch request canceled', 'error_type' => 'canceled'];
        }
        if ($r instanceof MessageBatchExpiredResult) {
            return ['error' => 'Batch request expired before processing', 'error_type' => 'expired'];
        }
        return ['error' => 'Unknown batch result type', 'error_type' => 'unknown'];
    }

    /**
     * Sleep between batch poll attempts. Overridable for tests.
     */
    protected function sleepBetweenBatchPolls(): void {
        sleep(5);
    }

    /**
     * Dispatch a batches->create. Overridable for testing.
     *
     * The extended-output beta rides on the GA endpoint as a header rather
     * than going through `$client->beta->messages->batches`: the beta only
     * changes what the API accepts, and staying on GA keeps one set of result
     * types and one convertBatchResult(). The header is resolved here rather
     * than passed in so the seam's signature stays stable for subclasses.
     *
     * The requests use the API's wire names (`custom_id`, `max_tokens`), where
     * the SDK's array shapes name its PHP properties (`customID`, `maxTokens`).
     * The SDK maps either name to the property when it serializes, which
     * AnthropicSdkEncodingTest pins, so the shape mismatch is suppressed
     * rather than every request rewritten to the PHP names.
     *
     * @param list<array{custom_id: string, params: array}> $requests
     * @psalm-suppress InvalidArgument
     */
    protected function callBatchCreate(Client $client, array $requests): MessageBatch {
        $options = $this->batchRequestOptions();
        if ($options === null) {
            return $client->messages->batches->create($requests);
        }
        return $client->messages->batches->create($requests, requestOptions: $options);
    }

    /**
     * Dispatch a batches->cancel. Overridable for testing.
     */
    protected function callBatchCancel(Client $client, string $batchId): MessageBatch {
        return $client->messages->batches->cancel($batchId);
    }

    /**
     * Request options for a batch create: the extended-output beta header when
     * submitBatch() decided this batch qualifies, otherwise nothing.
     *
     * Only `create` needs it. Retrieving a batch and streaming its results
     * parse into the same GA types either way, so adding the header there
     * would be noise.
     *
     * @return array{extraHeaders: array<string, string>}|null
     */
    protected function batchRequestOptions(): ?array {
        if (!$this->batchExtendedOutput) {
            return null;
        }
        return ['extraHeaders' => ['anthropic-beta' => AnthropicBeta::OUTPUT_300K_2026_03_24->value]];
    }

    /**
     * Whether the admin has opted into the extended output ceiling on batch
     * requests. Historically this flag has been persisted as both 'true' and
     * '1', hence the two-value check.
     */
    private function extendedBatchOutputEnabled(): bool {
        if (!$this->hasFeature(self::FEATURE_EXTENDED_BATCH_OUTPUT)) {
            return false;
        }
        return in_array(
            $this->appValue('batch_output_300k', 'false'),
            ['true', '1'],
            true
        );
    }

    /**
     * Output ceiling for a batch request.
     *
     * getMaxTokens() clamps against the model's ordinary 128,000 ceiling, so
     * turning the beta on would otherwise change nothing. This re-clamps the
     * stored value against the extended ceiling when the beta applies. It
     * lifts a cap rather than setting one: an instance still on the default
     * max_tokens sees no difference until that is raised too.
     *
     * Takes the model explicitly rather than reading the configured one,
     * because a per-request `model` option can pin a different one and the
     * ceiling has to match what is actually being sent.
     */
    private function batchMaxTokens(string $model, ?string $userId, bool $extended): int {
        $stored = (int)$this->appValue('max_tokens', (string)ClaudeModels::DEFAULT_MAX_TOKENS);
        $ceiling = $extended
            ? ClaudeModels::getExtendedMaxTokenCeiling($model)
            : $this->resolveModelCapabilities($model, $userId)['max_tokens'];

        return min($stored, $ceiling);
    }

    /**
     * Dispatch a batches->retrieve. Overridable for testing.
     */
    protected function callBatchRetrieve(Client $client, string $batchId): MessageBatch {
        return $client->messages->batches->retrieve($batchId);
    }

    /**
     * Dispatch a batches->resultsStream. Overridable for testing.
     *
     * @return iterable<MessageBatchIndividualResponse>
     */
    protected function callBatchResults(Client $client, string $batchId): iterable {
        return $client->messages->batches->resultsStream($batchId);
    }

    /**
     * Ask Claude about a document (PDF or plain text).
     *
     * @param string $prompt What to ask about the document
     * @param string $documentData Raw bytes (PDF) or plain text
     * @param string $mediaType 'application/pdf' | 'text/plain'
     * @param string $title Optional document title
     * @param string|null $userId User ID for API key resolution
     * @param bool $cacheDoc Add cache_control to the document block (default true — documents are large and benefit from cache reuse)
     * @param bool $citations Enable citations on the document block (default true). Cited text spans are returned alongside the response.
     * @param string|null $fileId Optional Anthropic Files API file_id. When provided, the document source is `{type:'file', file_id}` instead of inline base64/text.
     * @return array{response: string, usage?: array, citations?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function askWithDocument(
        string  $prompt,
        string  $documentData,
        string  $mediaType,
        string  $title     = '',
        ?string $userId    = null,
        bool    $cacheDoc  = true,
        bool    $citations = true,
        ?string $fileId    = null
    ): array {
        // A file_id only exists on the Claude API; elsewhere the inline
        // payload the caller also passed is what gets sent.
        if (!$this->supportsFilesApi()) {
            $fileId = null;
        }
        try {
            $client = $this->getClient($userId);

            if ($fileId !== null) {
                $source = [
                    'type'    => 'file',
                    'file_id' => $fileId,
                ];
            } elseif ($mediaType === 'application/pdf') {
                $source = [
                    'type'       => 'base64',
                    'media_type' => 'application/pdf',
                    'data'       => base64_encode($documentData),
                ];
            } else {
                // text/plain and other text types
                $source = [
                    'type'       => 'text',
                    'media_type' => 'text/plain',
                    'data'       => $documentData,
                ];
            }

            if ($cacheDoc) {
                $source['cache_control'] = ['type' => 'ephemeral'];
            }

            $docBlock = ['type' => 'document', 'source' => $source];
            if ($title !== '') {
                $docBlock['title'] = $title;
            }
            if ($citations) {
                $docBlock['citations'] = ['enabled' => true];
            }

            $messages = [
                [
                    'role' => 'user',
                    'content' => [
                        $docBlock,
                        ['type' => 'text', 'text' => $prompt],
                    ],
                ],
            ];

            $response = $this->createMessage($client, $this->buildRequestParams($messages, $userId));

            $usage = $this->extractUsage($response);

            $this->logger->info('AIquila SDK: Document analysis response', [
                'stop_reason' => $response->stopReason ?? 'unknown',
                'media_type'  => $mediaType,
                'usage' => $usage,
            ]);

            $this->logResponseMetadata($response);

            return [
                'response' => $this->extractText($response),
                'usage' => $usage,
                'citations' => $this->extractCitations($response),
            ];

        } catch (\Throwable $e) {
            return $this->handleException($e, 'askWithDocument');
        }
    }

    /**
     * Send a message to Claude, routing to the correct method based on file type.
     *
     * @param string $prompt The prompt
     * @param string|null $userId User ID
     * @param string|null $filePath Optional file path to include as context
     * @return string Response text
     * @throws \Exception If error occurs
     */
    public function sendMessage(string $prompt, ?string $userId = null, ?string $filePath = null): string {
        if ($filePath && file_exists($filePath)) {
            $mimeType = mime_content_type($filePath);
            if ($mimeType === false) {
                $mimeType = 'application/octet-stream';
            }

            if (str_starts_with($mimeType, 'image/')) {
                $imageData = file_get_contents($filePath);
                if ($imageData === false) {
                    throw new \Exception('Could not read image file: ' . $filePath);
                }
                $result = $this->askWithImage($prompt, base64_encode($imageData), $mimeType, $userId);

            } elseif ($mimeType === 'application/pdf') {
                $pdfData = file_get_contents($filePath);
                if ($pdfData === false) {
                    throw new \Exception('Could not read PDF file: ' . $filePath);
                }
                $result = $this->askWithDocument($prompt, $pdfData, 'application/pdf', basename($filePath), $userId);

            } elseif (str_starts_with($mimeType, 'text/')) {
                $textData = file_get_contents($filePath);
                if ($textData === false) {
                    throw new \Exception('Could not read text file: ' . $filePath);
                }
                $result = $this->askWithDocument($prompt, $textData, 'text/plain', basename($filePath), $userId);

            } else {
                $this->logger->debug('AIquila SDK: Unsupported file type, falling back to plain ask', [
                    'file'      => $filePath,
                    'mime_type' => $mimeType,
                ]);
                $result = $this->ask($prompt, '', $userId);
            }
        } else {
            if ($filePath) {
                $this->logger->warning('AIquila SDK: File not found, falling back to plain ask', [
                    'file' => $filePath,
                ]);
            }
            $result = $this->ask($prompt, '', $userId);
        }

        if (isset($result['error'])) {
            throw new \Exception($result['error']);
        }

        return $result['response'] ?? 'No response';
    }

    /**
     * Get current configuration for display/testing
     *
     * @return array{api_key: string, model: string, max_tokens: int, timeout: int}
     */
    /**
     * Anthropic keeps the unsuffixed config keys (`model`, `max_tokens`) for
     * backwards compatibility — it predates the provider abstraction. `effort`
     * and `thinking` are Anthropic-only and previously lived in AdminModelDeclarativeSettings; they now render on this card,
     * which is also the only place they are meaningful.
     */
    public function getSettingsSchema(): array {
        return [
            ProviderSettingsSchema::apiKey(
                'API key',
                'From console.anthropic.com. Stored encrypted in Nextcloud\'s credential manager; a personal key overrides the instance key.',
            ),
            ProviderSettingsSchema::model(
                'model',
                'user_model',
                ClaudeModels::DEFAULT_MODEL,
                'Opus is the most capable and most expensive, Haiku the fastest and cheapest, Sonnet sits in the middle.',
            ),
            ProviderSettingsSchema::select(
                'effort',
                'effort',
                'Default effort level',
                'How much work Claude puts into each response. Blank picks a sensible level per model. "xhigh" is '
                    . 'accepted by the Fable, Opus 5 and Sonnet 5 families and Opus 4.7+; elsewhere it falls back to the '
                    . 'model default. Overridable per conversation with /effort.',
                array_merge([''], ClaudeModels::ALL_EFFORTS),
                group: ProviderSettingsSchema::GROUP_BASIC,
                scope: ProviderSettingsSchema::SCOPE_BOTH,
                userKey: 'user_effort',
            ),
            ProviderSettingsSchema::select(
                'thinking',
                'thinking',
                'Thinking',
                'Blank follows the model: Fable, Opus 5, Opus 5.5 and Sonnet 5 think adaptively on their own, older '
                    . 'models do not. "on" asks for adaptive thinking everywhere. "off" turns it off where the model '
                    . 'allows it: Fable and Opus 5.5 always think (lower the effort instead), and Opus 5 runs at most '
                    . 'at effort "high" with thinking off. Overridable per conversation with /thinking.',
                ['', ThinkingPolicy::MODE_ON, ThinkingPolicy::MODE_OFF],
                group: ProviderSettingsSchema::GROUP_BASIC,
                scope: ProviderSettingsSchema::SCOPE_BOTH,
                userKey: 'user_thinking',
            ),
            ProviderSettingsSchema::number(
                'thinking_budget',
                'thinking_budget',
                'Thinking budget (tokens)',
                'Blank lets Claude decide how long to think (adaptive). A number pins the budget instead: at least '
                    . self::MIN_THINKING_BUDGET . ' tokens and below max output tokens, which caps thinking and the '
                    . 'reply together. Only models that support non-adaptive thinking accept this. Overridable per '
                    . 'conversation with /thinking-budget.',
                group: ProviderSettingsSchema::GROUP_BASIC,
            ),
            ProviderSettingsSchema::number(
                'task_budget',
                'task_budget',
                'Task budget for tool use (tokens)',
                'Blank is off. A number gives Claude a token budget for each tool-using answer (chat with MCP '
                    . 'tools, Assistant tool calls), counting thinking, tool calls, tool results and text. Claude '
                    . 'sees it count down and wraps up instead of being cut off. Advisory, not a hard cap: '
                    . 'max output tokens still is. At least ' . self::MIN_TASK_BUDGET . ' tokens. Too small a '
                    . 'budget makes Claude scope work down or decline it, so measure typical usage first. Opus 4.7 '
                    . 'and later, the Fable models, Sonnet 5.5 and Haiku 5.5 only; not Sonnet 5.',
            ),
            ProviderSettingsSchema::select(
                'task_effort',
                'task_effort',
                'Effort for background tasks',
                'Effort for Assistant tasks (proofread, headline, summary, …) and coworkers. Blank uses the default '
                    . 'effort above. A lower level makes these routine jobs cheaper and faster.',
                array_merge([''], ClaudeModels::ALL_EFFORTS),
            ),
            ProviderSettingsSchema::select(
                'task_thinking',
                'task_thinking',
                'Thinking for background tasks',
                'Thinking for Assistant tasks and coworkers. Blank uses the thinking setting above.',
                ['', ThinkingPolicy::MODE_ON, ThinkingPolicy::MODE_OFF],
            ),
            ProviderSettingsSchema::select(
                'service_tier',
                'service_tier',
                'Service tier',
                'Whether requests may use priority capacity. "auto" only changes anything if your Anthropic '
                    . 'organisation has purchased Priority Tier — otherwise it is served at standard capacity '
                    . 'anyway, at the same price. "standard_only" never uses priority capacity. Priority Tier is '
                    . 'not offered on Opus 5, Sonnet 5 or the Fable models, so it has no effect on this app\'s '
                    . 'default model. Blank leaves your account default in charge.',
                array_merge([''], ClaudeModels::ALL_SERVICE_TIERS),
                group: ProviderSettingsSchema::GROUP_ADVANCED,
            ),
            ProviderSettingsSchema::checkbox(
                'speed_fast',
                'speed_fast',
                'Fast mode (premium pricing)',
                'Generates output roughly 2.5x faster at about twice the token price. Available on Fable 5.2, '
                    . 'Opus 5.5, Opus 5 (Claude API only) and Opus 5.6 (Google Cloud only), and silently ignored '
                    . 'on every other model, including the default. Fast mode '
                    . 'has its own rate limit. Overridable per conversation with /fast.',
                storage: ProviderSettingsSchema::STORAGE_BOOL,
                group: ProviderSettingsSchema::GROUP_ADVANCED,
            ),
            ProviderSettingsSchema::checkbox(
                'batch_output_300k',
                'batch_output_300k',
                'Extended output on batch requests (beta)',
                'Raises the output ceiling on Batch API requests from 128,000 to 300,000 tokens. Available on '
                    . 'Opus 5.5 and 5, Opus 4.8/4.7/4.6, Sonnet 5.5 and 5, Sonnet 4.6 and Haiku 5.5, and silently ignored on every other '
                    . 'model. Interactive requests are unaffected and keep the standard ceiling. It lifts a cap '
                    . 'rather than setting one, so it changes nothing until "Max output tokens" is also raised '
                    . 'above 128,000.',
                storage: ProviderSettingsSchema::STORAGE_BOOL,
                group: ProviderSettingsSchema::GROUP_ADVANCED,
            ),
            ProviderSettingsSchema::checkbox(
                'structured_outputs',
                'structured_outputs',
                'Structured outputs for data extraction',
                'Lets the API hold extraction answers to their JSON schema. Turn this off if your organisation uses '
                    . 'customer-managed encryption keys (CMEK): Anthropic turns structured outputs off there for '
                    . 'Fable and Mythos models, so extraction on them would fail. When off, the model is asked for JSON '
                    . 'instead. Every answer is checked either way.',
                default: true,
                storage: ProviderSettingsSchema::STORAGE_BOOL,
                group: ProviderSettingsSchema::GROUP_ADVANCED,
            ),
            ProviderSettingsSchema::maxTokens('max_tokens', ClaudeModels::DEFAULT_MAX_TOKENS),
            ProviderSettingsSchema::timeout(
                'claude_timeout',
                self::DEFAULT_REQUEST_TIMEOUT,
                'How long to wait for an answer before giving up. A streamed answer may take longer: there it limits only the wait until the stream opens.',
            ),
            ProviderSettingsSchema::checkbox(
                RequestMetadataService::ENABLED_KEY,
                RequestMetadataService::ENABLED_KEY,
                'Send a pseudonymous user id with each request',
                'Attaches metadata.user_id — an HMAC-SHA256 of the Nextcloud user id, salted with a secret unique to this instance. The login name itself is never sent, and the hash cannot be correlated with any other AIquila deployment. Anthropic uses it to attribute abuse; only an admin holding the salt can resolve it back to an account.',
                storage: ProviderSettingsSchema::STORAGE_BOOL,
            ),
            ProviderSettingsSchema::action(
                self::ACTION_REVEAL_SALT,
                'Metadata salt',
                'Reveal',
                'Needed to resolve a hashed user id back to an account, e.g. when answering an abuse report. Also available as `occ aiquila:metadata-salt`.',
            ),
            ProviderSettingsSchema::action(
                self::ACTION_ROTATE_SALT,
                'Rotate the metadata salt',
                'Rotate',
                'Issues a fresh salt. All hashes sent before this point become permanently unresolvable.',
                confirm: true,
            ),
        ];
    }

    public function runAction(string $actionId): array {
        switch ($actionId) {
            case self::ACTION_REVEAL_SALT:
                return ['value' => $this->requestMetadata->getSalt()];
            case self::ACTION_ROTATE_SALT:
                return [
                    'value' => $this->requestMetadata->rotateSalt(),
                    'message' => 'A new metadata salt was generated. Hashes sent earlier can no longer be resolved.',
                ];
            default:
                throw new \InvalidArgumentException('Unknown action: ' . $actionId);
        }
    }

    public function getCapabilities(): array {
        return ProviderSettingsSchema::capabilities([
            'vision' => true,
            'tools' => true,
            'streaming' => true,
            'thinking' => true,
            'effort' => true,
            'native_mcp' => $this->supportsNativeMcp(),
            'documents' => true,
            'fast_mode' => $this->hasFeature(self::FEATURE_FAST_MODE),
        ]);
    }

    /**
     * @return list<string>
     */
    public function getAllowedEfforts(string $model): array {
        return ClaudeModels::getAllowedEfforts($this->capabilityModel(ClaudeModels::resolveModel($model)));
    }

    public function getThinkingProfile(string $model): array {
        $model = ClaudeModels::resolveModel($model);
        $base = $this->capabilityModel($model);
        $efforts = ClaudeModels::getAllowedEfforts($base);
        if (!ClaudeModels::supportsThinking($base)) {
            $thinking = self::THINKING_NONE;
        } elseif (!ClaudeModels::canDisableThinking($base)) {
            $thinking = self::THINKING_ALWAYS_ON;
        } elseif (ClaudeModels::thinkingDefault($base) === ClaudeModels::THINKING_DEFAULT_ADAPTIVE) {
            $thinking = self::THINKING_ADAPTIVE_BY_DEFAULT;
        } else {
            $thinking = self::THINKING_OFF_BY_DEFAULT;
        }
        return [
            'model' => $model,
            'thinking' => $thinking,
            'can_disable' => $thinking !== self::THINKING_ALWAYS_ON,
            'off_max_effort' => ClaudeModels::maxEffortWithThinkingDisabled($base),
            'efforts' => $efforts,
            'default_effort' => $efforts !== [] ? ClaudeModels::getEffortLevel($base) : null,
        ];
    }

    public function getConfiguration(): array {
        return [
            'api_key' => $this->config->getAppValue($this->appName, 'api_key', ''),
            'model' => $this->getModel(),
            'max_tokens' => $this->getMaxTokens(),
            'timeout' => $this->requestTimeout(),
        ];
    }

    /**
     * Ask Claude about an image using vision capabilities.
     *
     * @param string $prompt What to ask about the image
     * @param string $base64Image Base64-encoded image data
     * @param string $mimeType Image mime type (image/jpeg, image/png, image/gif, image/webp)
     * @param string|null $userId User ID for API key
     * @param string|null $fileId Optional Anthropic Files API file_id. When provided, the image source is `{type:'file', file_id}` instead of inline base64.
     * @param array $options Request options, as for buildRequestParams()
     * @return array{response: string, usage?: array, citations?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function askWithImage(string $prompt, string $base64Image, string $mimeType, ?string $userId = null, ?string $fileId = null, array $options = []): array {
        try {
            $client = $this->getClient($userId);

            $imageSource = $fileId !== null && $this->supportsFilesApi()
                ? ['type' => 'file', 'file_id' => $fileId]
                : ['type' => 'base64', 'media_type' => $mimeType, 'data' => $base64Image];

            $messages = [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'image',
                            'source' => $imageSource,
                            'cache_control' => ['type' => 'ephemeral'],
                        ],
                        [
                            'type' => 'text',
                            'text' => $prompt,
                        ],
                    ],
                ],
            ];
            $response = $this->createMessage($client, $this->buildRequestParams($messages, $userId, $options));

            $usage = $this->extractUsage($response);

            $this->logger->info('AIquila SDK: Image analysis response', [
                'stop_reason' => $response->stopReason ?? 'unknown',
                'usage' => $usage,
            ]);

            $this->logResponseMetadata($response);

            return ['response' => $this->extractText($response), 'usage' => $usage];

        } catch (\Throwable $e) {
            return $this->handleException($e, 'Image analysis');
        }
    }

    /**
     * Ask Claude about multiple images using vision capabilities.
     *
     * Builds a single user message with N image content blocks followed by
     * the text prompt, per Claude best practice (images before text).
     *
     * @param string $prompt What to ask about the images
     * @param array<array{base64: string, mimeType: string, ...}> $images Image data array
     * @param string|null $userId User ID for API key
     * @param array<int, string|null>|null $fileIds Optional per-image Anthropic Files API file_ids, indexed parallel to $images. A non-null entry triggers a `{type:'file', file_id}` source for that image; null entries fall back to inline base64.
     * @param array $options Request options, as for buildRequestParams()
     * @return array{response: string, usage?: array, citations?: array}|array{error: string, error_type?: string, refusal_category?: string|null, usage?: array}
     */
    public function askWithImages(string $prompt, array $images, ?string $userId = null, ?array $fileIds = null, array $options = []): array {
        if (empty($images)) {
            return ['error' => 'No images provided'];
        }

        if (count($images) > 20) {
            return ['error' => 'Too many images. Maximum 20 images per request.'];
        }

        try {
            $client = $this->getClient($userId);

            $content = [];
            foreach (array_values($images) as $i => $img) {
                $fid = $this->supportsFilesApi() ? ($fileIds[$i] ?? null) : null;
                $source = $fid !== null
                    ? ['type' => 'file', 'file_id' => $fid]
                    : ['type' => 'base64', 'media_type' => $img['mimeType'], 'data' => $img['base64']];
                $content[] = [
                    'type' => 'image',
                    'source' => $source,
                ];
            }
            $lastImageIdx = count($content) - 1;
            $content[$lastImageIdx]['cache_control'] = ['type' => 'ephemeral'];
            $content[] = [
                'type' => 'text',
                'text' => $prompt,
            ];

            $messages = [
                [
                    'role' => 'user',
                    'content' => $content,
                ],
            ];
            $response = $this->createMessage($client, $this->buildRequestParams($messages, $userId, $options));

            $usage = $this->extractUsage($response);

            $this->logger->info('AIquila SDK: Multi-image analysis response', [
                'image_count' => count($images),
                'stop_reason' => $response->stopReason ?? 'unknown',
                'usage' => $usage,
            ]);

            $this->logResponseMetadata($response);

            return ['response' => $this->extractText($response), 'usage' => $usage];

        } catch (\Throwable $e) {
            return $this->handleException($e, 'Multi-image analysis');
        }
    }

    /**
     * Stream response from Claude
     *
     * @param string $prompt The question/prompt
     * @param string $context Optional context
     * @param string|null $userId User ID for user-specific API key
     * @param array $options Optional: system, stop_sequences, cache_system
     * @return \Generator Yields text chunks as they arrive
     * @throws \Exception If error occurs
     */
    public function askStream(
        string  $prompt,
        string  $context = '',
        ?string $userId  = null,
        array   $options = []
    ): \Generator {
        $client = $this->getClient($userId);

        // Build messages array
        $messages = [];
        if ($context) {
            $messages[] = [
                'role' => 'user',
                'content' => "Context:\n$context\n\nQuestion: $prompt"
            ];
        } else {
            $messages[] = ['role' => 'user', 'content' => $prompt];
        }

        $this->logger->debug('AIquila SDK: Starting stream request', [
            'model' => $this->getModel($userId),
            'user' => $userId
        ]);

        try {
            $stream = $this->withSystemRoleFallback(
                $this->buildRequestParams($messages, $userId, $options),
                fn (array $p): BaseStream => $this->callCreateStream($client, $p),
            );

            foreach ($stream as $event) {
                if ($event->type === 'content_block_delta' && isset($event->delta->text)) {
                    yield $event->delta->text;
                } elseif ($event->type === 'message_delta' && ($event->delta->stopReason ?? null) === 'refusal') {
                    // Text already yielded is incomplete; the caller is told
                    // to discard it by the exception.
                    $details = $event->delta->stopDetails ?? null;
                    $this->logger->info('AIquila SDK: stream refused', ['category' => $details->category ?? null]);
                    throw new RefusalException($details->category ?? null, $details->explanation ?? null);
                }
            }

            $this->logger->info('AIquila SDK: Stream completed successfully');

        } catch (RefusalException $e) {
            throw $e;
        } catch (\Exception $e) {
            $described = $this->describeSdkException($e);
            if ($described !== null) {
                $this->logger->error('AIquila SDK: Stream: ' . $described[0], $this->buildErrorLogContext($e));
                throw new \Exception($described[1]);
            }
            $this->logger->error('AIquila SDK: Stream error', $this->buildErrorLogContext($e) + ['class' => get_class($e)]);
            throw new \Exception('Stream error: ' . $e->getMessage());
        }
    }

    /**
     * Streaming variant of chatWithTools(). Yields a sequence of event arrays
     * the caller can re-encode (e.g. as Server-Sent Events) for incremental
     * delivery to the UI. Event shapes:
     *
     *   ['type' => 'text_delta',  'text' => string]
     *   ['type' => 'tool_use',    'id' => string, 'name' => string, 'input' => array]
     *   ['type' => 'tool_result', 'tool_use_id' => string, 'output' => string, 'is_error' => bool]
     *   ['type' => 'done',        'usage' => [...], 'citations' => [...]]
     *   ['type' => 'error',       'error' => string, 'usage' => [...]]
     *
     * The internal loop accumulates streamed content blocks into text and
     * tool_use blocks; tool execution still happens locally, and the loop
     * re-enters with tool_result messages until the model emits end_turn or
     * $maxIterations is reached.
     *
     * @param array $messages
     * @param array $tools
     * @param callable $toolExecutor fn(string $name, array $input): array
     * @param string|null $system
     * @param string|null $userId
     * @param array $options
     * @param int $maxIterations
     */
    public function chatWithToolsStream(
        array    $messages,
        array    $tools,
        callable $toolExecutor,
        ?string  $system = null,
        ?string  $userId = null,
        array    $options = [],
        int      $maxIterations = 10
    ): \Generator {
        // Where this loop's own turns begin: they are returned as tool_trace.
        $traceStart = count($messages);
        try {
            $client = $this->getClient($userId);
        } catch (\Throwable $e) {
            yield ['type' => 'error', 'error' => $e->getMessage(), 'usage' => null];
            return;
        }

        if ($system !== null) {
            $options['system'] = $system;
        }
        $options['tools'] = $tools;
        // Multi-turn: let the API keep a breakpoint on the growing tail.
        $options['auto_cache'] = true;
        $options['agentic_loop'] = true;

        $totalInput = 0;
        $totalOutput = 0;
        $totalCacheCreate = 0;
        $totalCacheRead = 0;
        // Which tier and speed served the calls: both change the price (UsageCost).
        $serviceTier = null;
        $speed = null;
        $allCitations = [];

        for ($i = 0; $i < $maxIterations; $i++) {
            $params = $this->buildRequestParams($messages, $userId, $options);
            try {
                $stream = $this->withSystemRoleFallback($params, fn (array $p): BaseStream => $this->callCreateStream($client, $p));
            } catch (\Throwable $e) {
                $this->logger->error('AIquila SDK: chatWithToolsStream open failed', $this->buildErrorLogContext($e));
                yield ['type' => 'error', 'error' => $this->streamErrorMessage($e), 'usage' => null];
                return;
            }

            // Per-block accumulators, keyed by content-block index.
            /** @var array<int, array<string, mixed>> $blocks */
            $blocks = [];
            /** @var array<int, string> $jsonBuffers */
            $jsonBuffers = [];
            $stopReason = null;
            $stopDetails = null;

            try {
                foreach ($stream as $event) {
                    $type = $event->type ?? null;
                    switch ($type) {
                        case 'message_start':
                            if (isset($event->message->usage)) {
                                $totalInput += $event->message->usage->inputTokens ?? 0;
                                $totalCacheCreate += $event->message->usage->cacheCreationInputTokens ?? 0;
                                $totalCacheRead += $event->message->usage->cacheReadInputTokens ?? 0;
                                $serviceTier = $event->message->usage->serviceTier ?? $serviceTier;
                                $speed = $event->message->usage->speed ?? $speed;
                            }
                            break;

                        case 'content_block_start':
                            $idx = $event->index;
                            $cb = $event->contentBlock;
                            $cbType = $cb->type ?? null;
                            if ($cbType === 'text') {
                                $blocks[$idx] = ['type' => 'text', 'text' => '', 'citations' => []];
                            } elseif ($cbType === 'tool_use') {
                                $blocks[$idx] = [
                                    'type' => 'tool_use',
                                    'id' => $cb->id ?? '',
                                    'name' => $cb->name ?? '',
                                    'input' => null,
                                ];
                                $jsonBuffers[$idx] = '';
                            } elseif ($cbType === 'thinking') {
                                $blocks[$idx] = ['type' => 'thinking', 'thinking' => '', 'signature' => '', 'started' => microtime(true)];
                                yield ['type' => 'thinking_start'];
                            } elseif ($cbType === 'redacted_thinking') {
                                $blocks[$idx] = ['type' => 'redacted_thinking', 'data' => $cb->data ?? ''];
                            } elseif ($cbType === 'fallback') {
                                // Mid-output handoff: the text streamed so far
                                // stays (the fallback model continues from it).
                                $blocks[$idx] = FallbackHandoff::toParam($cb) ?? ['type' => 'fallback'];
                                $this->logger->info('AIquila SDK: stream handed over to a fallback model', [
                                    'served_by' => FallbackHandoff::servedBy($cb),
                                ]);
                            } else {
                                // Server tools etc. — preserve type so downstream may handle.
                                $blocks[$idx] = ['type' => $cbType ?? 'unknown'];
                            }
                            break;

                        case 'content_block_delta':
                            $idx = $event->index;
                            $delta = $event->delta;
                            $deltaType = $delta->type ?? null;
                            if ($deltaType === 'text_delta') {
                                $text = $delta->text ?? '';
                                if (isset($blocks[$idx])) {
                                    $blocks[$idx]['text'] = ($blocks[$idx]['text'] ?? '') . $text;
                                }
                                if ($text !== '') {
                                    yield ['type' => 'text_delta', 'text' => $text];
                                }
                            } elseif ($deltaType === 'input_json_delta') {
                                $jsonBuffers[$idx] = ($jsonBuffers[$idx] ?? '') . ($delta->partialJSON ?? '');
                            } elseif ($deltaType === 'citations_delta') {
                                $citation = $delta->citation ?? null;
                                if ($citation !== null) {
                                    $normalized = is_object($citation) ? json_decode((string)json_encode($citation), true) : $citation;
                                    if (isset($blocks[$idx])) {
                                        $blocks[$idx]['citations'][] = $normalized;
                                    }
                                }
                            } elseif ($deltaType === 'thinking_delta') {
                                $text = $delta->thinking ?? '';
                                if (isset($blocks[$idx])) {
                                    $blocks[$idx]['thinking'] = ($blocks[$idx]['thinking'] ?? '') . $text;
                                }
                                if ($text !== '') {
                                    yield ['type' => 'thinking_delta', 'text' => $text];
                                }
                            } elseif ($deltaType === 'signature_delta') {
                                if (isset($blocks[$idx])) {
                                    $blocks[$idx]['signature'] = $delta->signature ?? '';
                                }
                            }
                            break;

                        case 'content_block_stop':
                            $idx = $event->index;
                            if (isset($blocks[$idx]) && $blocks[$idx]['type'] === 'tool_use') {
                                $json = $jsonBuffers[$idx] ?? '';
                                $blocks[$idx]['input'] = $json !== '' ? (json_decode($json, true) ?? []) : [];
                            } elseif (isset($blocks[$idx]) && $blocks[$idx]['type'] === 'thinking') {
                                yield [
                                    'type' => 'thinking_stop',
                                    'duration_ms' => (int)round((microtime(true) - (float)$blocks[$idx]['started']) * 1000.0),
                                ];
                            }
                            break;

                        case 'message_delta':
                            $stopReason = $event->delta->stopReason ?? null;
                            if ($stopReason === 'refusal') {
                                $stopDetails = $event->delta->stopDetails ?? null;
                            }
                            if (isset($event->usage)) {
                                $totalOutput += $event->usage->outputTokens ?? 0;
                            }
                            break;

                        case 'message_stop':
                        default:
                            // No-op.
                            break;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error('AIquila SDK: chatWithToolsStream stream failed', $this->buildErrorLogContext($e));
                yield ['type' => 'error', 'error' => $this->streamErrorMessage($e), 'usage' => [
                    'input_tokens' => $totalInput,
                    'output_tokens' => $totalOutput,
                    'cache_creation_tokens' => $totalCacheCreate ?: null,
                    'cache_read_tokens' => $totalCacheRead ?: null,
                    'service_tier' => $serviceTier,
                    'speed' => $speed,
                ]];
                return;
            }

            if ($stopReason === 'refusal') {
                // Everything streamed in this turn is incomplete; the event
                // tells the consumer to discard it rather than keep it.
                $category = $stopDetails->category ?? null;
                $this->logger->info('AIquila SDK: stream refused', ['category' => $category]);
                $refusal = new RefusalException($category, $stopDetails->explanation ?? null);
                yield ['type' => 'error', 'error' => $refusal->getMessage(), 'error_type' => 'refused', 'refusal_category' => $category, 'usage' => [
                    'input_tokens' => $totalInput,
                    'output_tokens' => $totalOutput,
                    'cache_creation_tokens' => $totalCacheCreate ?: null,
                    'cache_read_tokens' => $totalCacheRead ?: null,
                    'service_tier' => $serviceTier,
                    'speed' => $speed,
                ]];
                return;
            }

            ksort($blocks);
            $blocks = FallbackHandoff::afterHandoff($blocks);

            // Collect any per-text-block citations seen during this iteration.
            foreach ($blocks as $b) {
                if (($b['type'] ?? null) === 'text' && !empty($b['citations'])) {
                    $allCitations = array_merge($allCitations, $b['citations']);
                }
            }

            $toolUseBlocks = array_values(array_filter($blocks, fn($b) => ($b['type'] ?? null) === 'tool_use'));

            if ($toolUseBlocks === [] || $stopReason === 'end_turn') {
                yield [
                    'type' => 'done',
                    'usage' => [
                        'input_tokens' => $totalInput,
                        'output_tokens' => $totalOutput,
                        'cache_creation_tokens' => $totalCacheCreate ?: null,
                        'cache_read_tokens' => $totalCacheRead ?: null,
                        'service_tier' => $serviceTier,
                        'speed' => $speed,
                    ],
                    'citations' => $allCitations,
                    'tool_trace' => array_slice($messages, $traceStart),
                ];
                return;
            }

            // Build assistant message reflecting the full streamed turn,
            // thinking blocks included (see chatWithTools()).
            $assistantContent = [];
            foreach ($blocks as $b) {
                if (($b['type'] ?? null) === 'text') {
                    $assistantContent[] = ['type' => 'text', 'text' => $b['text'] ?? ''];
                } elseif (($b['type'] ?? null) === 'thinking') {
                    $assistantContent[] = ['type' => 'thinking', 'thinking' => $b['thinking'], 'signature' => $b['signature']];
                } elseif (($b['type'] ?? null) === 'redacted_thinking') {
                    $assistantContent[] = ['type' => 'redacted_thinking', 'data' => $b['data']];
                } elseif (($b['type'] ?? null) === 'fallback') {
                    $assistantContent[] = $b;
                } elseif (($b['type'] ?? null) === 'tool_use') {
                    $assistantContent[] = [
                        'type' => 'tool_use',
                        'id' => $b['id'],
                        'name' => $b['name'],
                        'input' => $b['input'] ?? [],
                    ];
                    yield [
                        'type' => 'tool_use',
                        'id' => $b['id'],
                        'name' => $b['name'],
                        'input' => $b['input'] ?? [],
                    ];
                }
            }
            $messages[] = ['role' => 'assistant', 'content' => $assistantContent];

            // Execute tools and feed results back into the next iteration.
            $toolResults = [];
            foreach ($toolUseBlocks as $b) {
                $input = is_array($b['input'] ?? null) ? $b['input'] : [];
                $result = $toolExecutor($b['name'], $input);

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

                $tr = [
                    'type' => 'tool_result',
                    'tool_use_id' => $b['id'],
                    'content' => $resultContent,
                ];
                if (!empty($result['isError'])) {
                    $tr['is_error'] = true;
                }
                $toolResults[] = $tr;

                yield [
                    'type' => 'tool_result',
                    'tool_use_id' => $b['id'],
                    'output' => $resultContent,
                    'is_error' => !empty($result['isError']),
                ];
            }

            $messages[] = ['role' => 'user', 'content' => $toolResults];
        }

        $this->logger->warning('AIquila SDK: chatWithToolsStream reached max iterations', [
            'maxIterations' => $maxIterations,
        ]);
        yield [
            'type' => 'error',
            'error' => 'Max tool-use iterations reached',
            'usage' => [
                'input_tokens' => $totalInput,
                'output_tokens' => $totalOutput,
                'cache_creation_tokens' => $totalCacheCreate ?: null,
                'cache_read_tokens' => $totalCacheRead ?: null,
                'service_tier' => $serviceTier,
                'speed' => $speed,
            ],
        ];
    }

    /**
     * Dispatch a beta streaming create call with mcp_servers attached. Overridable for testing.
     *
     * @param list<array<string, mixed>> $mcpServers
     */
    /**
     * @param list<array<string, mixed>> $mcpServers Server descriptors per BetaRequestMCPServerURLDefinition
     *
     * @psalm-suppress ArgumentTypeCoercion the descriptors are built to the SDK's
     *                 BetaRequestMCPServerURLDefinition shape, which psalm cannot
     *                 verify through the generic array docblock
     */
    protected function callBetaCreateStreamWithMcp(Client $client, array $params, array $mcpServers): BaseStream {
        // Already on the beta endpoint, so service_tier and speed are ordinary
        // named arguments here rather than extra body params.
        $fast = ($params['speed'] ?? null) === 'fast';
        $fallbacks = $params['fallbacks'] ?? null;
        $betas = $this->nativeMcpBetas($params);
        // The beta OutputConfig takes the task budget as a named field.
        $outputConfig = $params['outputConfig'] ?? null;
        if (isset($params['task_budget'])) {
            $outputConfig = (is_array($outputConfig) ? $outputConfig : []) + [
                'taskBudget' => ['type' => 'tokens', 'total' => (int)$params['task_budget']],
            ];
        }

        return $client->beta->messages->createStream(
            maxTokens: $params['max_tokens'],
            messages: $params['messages'],
            model: $params['model'],
            cacheControl: $params['cache_control'] ?? null,
            fallbacks: $fallbacks,
            mcpServers: $mcpServers,
            outputConfig: $outputConfig,
            serviceTier: $params['service_tier'] ?? null,
            speed: $fast ? 'fast' : null,
            stopSequences: $params['stop_sequences'] ?? null,
            system: $params['system'] ?? null,
            thinking: $params['thinking'] ?? null,
            tools: $params['tools'] ?? null,
            metadata: $this->betaMetadataParam($params),
            betas: $betas,
        );
    }

    /**
     * The beta flags of a native-connector request.
     *
     * `mcp-client-2026-09-15` includes everything `mcp-client-2025-11-20`
     * does and goes in its place where the platform takes it, never both.
     * A toolset added mid-conversation is a `tool_addition` by value, which
     * needs `inline-tools-2026-09-15` on this and every later request that
     * replays it.
     *
     * @return list<AnthropicBeta>
     */
    protected function nativeMcpBetas(array $params): array {
        $betas = [$this->hasFeature(self::FEATURE_MCP_CLIENT_2026_09_15)
            ? AnthropicBeta::MCP_CLIENT_2026_09_15
            : AnthropicBeta::MCP_CLIENT_2025_11_20];
        if (ToolChanges::needsInlineTools($params)) {
            $betas[] = AnthropicBeta::INLINE_TOOLS_2026_09_15;
        } elseif (ToolChanges::inRequest($params)) {
            $betas[] = AnthropicBeta::MID_CONVERSATION_TOOL_CHANGES_2026_07_01;
        }
        if (($params['speed'] ?? null) === 'fast') {
            $betas[] = AnthropicBeta::FAST_MODE_2026_02_01;
        }
        // Fallback has to be configured on every request path, this one too.
        if (($params['fallbacks'] ?? null) !== null) {
            $betas[] = AnthropicBeta::SERVER_SIDE_FALLBACK_2026_07_01;
        }
        if (isset($params['task_budget'])) {
            $betas[] = AnthropicBeta::TASK_BUDGETS_2026_03_13;
        }
        return $betas;
    }

    /**
     * Native MCP connector path. Hands the conversation to Anthropic's beta
     * messages endpoint with `mcp_servers` set; Anthropic calls each server
     * directly over HTTPS and returns mcp_tool_use / mcp_tool_result blocks
     * inline, so no PHP-side agentic loop is required.
     *
     * Yields the same event shape as chatWithToolsStream() so controllers can
     * persist/render either path interchangeably:
     *
     *   ['type' => 'text_delta',  'text' => string]
     *   ['type' => 'tool_use',    'id' => string, 'name' => string, 'input' => array, 'server' => string]
     *   ['type' => 'tool_result', 'tool_use_id' => string, 'output' => string, 'is_error' => bool]
     *   ['type' => 'done',        'usage' => [...], 'citations' => [...]]
     *   ['type' => 'error',       'error' => string, 'usage' => [...]]
     *
     * A response that asks a server for its tools starts with an
     * `mcp_tool_listing` block. It is skipped: the history goes back as text
     * (ToolTrace::flatten), never as the assistant message the block belongs
     * to, so each request lists the tools afresh.
     *
     * `$options['mcp_toolsets']` is the `tools` a conversation declared
     * first (McpToolsetChanges); without it, each server gets a toolset.
     *
     * @param list<array<string, mixed>> $mcpServers Server descriptors per BetaRequestMCPServerURLDefinition
     */
    public function chatWithNativeMcp(
        array    $messages,
        array    $mcpServers,
        ?string  $system = null,
        ?string  $userId = null,
        array    $options = []
    ): \Generator {
        if (!$this->supportsNativeMcp()) {
            yield ['type' => 'error', 'error' => $this->getLabel() . ' does not support the native MCP connector.', 'usage' => null];
            return;
        }
        try {
            $client = $this->getFullClient($userId);
        } catch (\Throwable $e) {
            yield ['type' => 'error', 'error' => $e->getMessage(), 'usage' => null];
            return;
        }

        if ($mcpServers === []) {
            yield ['type' => 'error', 'error' => 'Native MCP connector enabled but no reachable HTTPS MCP servers are configured.', 'usage' => null];
            return;
        }

        if ($system !== null) {
            $options['system'] = $system;
        }
        // The servers advertise their own tools. Each server in mcp_servers
        // is referenced by exactly one mcp_toolset, or the API refuses the
        // request; a conversation passes the toolsets it declared first
        // (McpToolsetChanges), anything else gets one per server. The system
        // prompt's breakpoint already covers them, so they take no slot.
        $options['tools'] = $options['mcp_toolsets']
            ?? McpToolsetChanges::toolsets(array_map(static fn (array $s): string => (string)($s['name'] ?? ''), $mcpServers));
        $options['cache_tools'] = false;
        unset($options['mcp_toolsets']);
        // Multi-turn: let the API keep a breakpoint on the growing tail.
        $options['auto_cache'] = true;
        // Anthropic runs the MCP loop server-side: still one agentic loop.
        $options['agentic_loop'] = true;

        $params = $this->buildRequestParams($messages, $userId, $options);

        try {
            $stream = $this->withSystemRoleFallback(
                $params,
                fn (array $p): BaseStream => $this->callBetaCreateStreamWithMcp($client, $p, $mcpServers),
            );
        } catch (\Throwable $e) {
            $this->logger->error('AIquila SDK: chatWithNativeMcp open failed', $this->buildErrorLogContext($e));
            yield ['type' => 'error', 'error' => $this->streamErrorMessage($e), 'usage' => null];
            return;
        }

        $totalInput = 0;
        $totalOutput = 0;
        $totalCacheCreate = 0;
        $totalCacheRead = 0;
        // Which tier and speed served the calls: both change the price (UsageCost).
        $serviceTier = null;
        $speed = null;
        $allCitations = [];
        $refused = false;
        $refusalDetails = null;

        // Per-block accumulators, keyed by content-block index.
        /** @var array<int, array<string, mixed>> $blocks */
        $blocks = [];
        /** @var array<int, string> $jsonBuffers */
        $jsonBuffers = [];

        try {
            foreach ($stream as $event) {
                $type = $event->type ?? null;
                switch ($type) {
                    case 'message_start':
                        if (isset($event->message->usage)) {
                            $totalInput += $event->message->usage->inputTokens ?? 0;
                            $totalCacheCreate += $event->message->usage->cacheCreationInputTokens ?? 0;
                            $totalCacheRead += $event->message->usage->cacheReadInputTokens ?? 0;
                            $serviceTier = $event->message->usage->serviceTier ?? $serviceTier;
                            $speed = $event->message->usage->speed ?? $speed;
                        }
                        break;

                    case 'content_block_start':
                        $idx = $event->index;
                        $cb = $event->contentBlock;
                        $cbType = $cb->type ?? null;
                        if ($cbType === 'text') {
                            $blocks[$idx] = ['type' => 'text', 'text' => '', 'citations' => []];
                        } elseif ($cbType === 'mcp_tool_use') {
                            $blocks[$idx] = [
                                'type' => 'mcp_tool_use',
                                'id' => $cb->id ?? '',
                                'name' => $cb->name ?? '',
                                'server' => $cb->serverName ?? '',
                                'input' => null,
                            ];
                            $jsonBuffers[$idx] = '';
                        } elseif ($cbType === 'mcp_tool_result') {
                            // Anthropic returns the full result inline in content_block_start
                            // (no streaming deltas), so we can yield immediately.
                            $output = $this->stringifyMcpResultContent($cb->content ?? null);
                            yield [
                                'type' => 'tool_result',
                                'tool_use_id' => $cb->toolUseID ?? '',
                                'output' => $output,
                                'is_error' => (bool)($cb->isError ?? false),
                            ];
                            $blocks[$idx] = ['type' => 'mcp_tool_result'];
                        } elseif ($cbType === 'thinking') {
                            $blocks[$idx] = ['type' => 'thinking', 'started' => microtime(true)];
                            yield ['type' => 'thinking_start'];
                        } else {
                            $blocks[$idx] = ['type' => $cbType ?? 'unknown'];
                        }
                        break;

                    case 'content_block_delta':
                        $idx = $event->index;
                        $delta = $event->delta;
                        $deltaType = $delta->type ?? null;
                        if ($deltaType === 'text_delta') {
                            $text = $delta->text ?? '';
                            if (isset($blocks[$idx])) {
                                $blocks[$idx]['text'] = ($blocks[$idx]['text'] ?? '') . $text;
                            }
                            if ($text !== '') {
                                yield ['type' => 'text_delta', 'text' => $text];
                            }
                        } elseif ($deltaType === 'input_json_delta') {
                            $jsonBuffers[$idx] = ($jsonBuffers[$idx] ?? '') . ($delta->partialJSON ?? '');
                        } elseif ($deltaType === 'citations_delta') {
                            $citation = $delta->citation ?? null;
                            if ($citation !== null) {
                                $normalized = is_object($citation) ? json_decode((string)json_encode($citation), true) : $citation;
                                if (isset($blocks[$idx])) {
                                    $blocks[$idx]['citations'][] = $normalized;
                                }
                            }
                        } elseif ($deltaType === 'thinking_delta') {
                            $text = $delta->thinking ?? '';
                            if ($text !== '') {
                                yield ['type' => 'thinking_delta', 'text' => $text];
                            }
                        }
                        break;

                    case 'content_block_stop':
                        $idx = $event->index;
                        if (isset($blocks[$idx]) && ($blocks[$idx]['type'] ?? null) === 'mcp_tool_use') {
                            $json = $jsonBuffers[$idx] ?? '';
                            $blocks[$idx]['input'] = $json !== '' ? (json_decode($json, true) ?? []) : [];
                            yield [
                                'type' => 'tool_use',
                                'id' => $blocks[$idx]['id'],
                                'name' => $blocks[$idx]['name'],
                                'input' => $blocks[$idx]['input'],
                                'server' => $blocks[$idx]['server'] ?? '',
                            ];
                        } elseif (isset($blocks[$idx]) && ($blocks[$idx]['type'] ?? null) === 'thinking') {
                            yield [
                                'type' => 'thinking_stop',
                                'duration_ms' => (int)round((microtime(true) - (float)$blocks[$idx]['started']) * 1000.0),
                            ];
                        }
                        break;

                    case 'message_delta':
                        if (($event->delta->stopReason ?? null) === 'refusal') {
                            $refusalDetails = $event->delta->stopDetails ?? null;
                            $refused = true;
                        }
                        if (isset($event->usage)) {
                            $totalOutput += $event->usage->outputTokens ?? 0;
                        }
                        break;

                    case 'message_stop':
                    default:
                        break;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('AIquila SDK: chatWithNativeMcp stream failed', $this->buildErrorLogContext($e));
            yield ['type' => 'error', 'error' => $this->streamErrorMessage($e), 'usage' => [
                'input_tokens' => $totalInput,
                'output_tokens' => $totalOutput,
                'cache_creation_tokens' => $totalCacheCreate ?: null,
                'cache_read_tokens' => $totalCacheRead ?: null,
                'service_tier' => $serviceTier,
                'speed' => $speed,
            ]];
            return;
        }

        if ($refused) {
            // As in chatWithToolsStream(): the partial turn is incomplete.
            $category = $refusalDetails->category ?? null;
            $this->logger->info('AIquila SDK: stream refused', ['category' => $category]);
            $refusal = new RefusalException($category, $refusalDetails->explanation ?? null);
            yield ['type' => 'error', 'error' => $refusal->getMessage(), 'error_type' => 'refused', 'refusal_category' => $category, 'usage' => [
                'input_tokens' => $totalInput,
                'output_tokens' => $totalOutput,
                'cache_creation_tokens' => $totalCacheCreate ?: null,
                'cache_read_tokens' => $totalCacheRead ?: null,
                'service_tier' => $serviceTier,
                'speed' => $speed,
            ]];
            return;
        }

        foreach ($blocks as $b) {
            if (($b['type'] ?? null) === 'text' && !empty($b['citations'])) {
                $allCitations = array_merge($allCitations, $b['citations']);
            }
        }

        yield [
            'type' => 'done',
            'usage' => [
                'input_tokens' => $totalInput,
                'output_tokens' => $totalOutput,
                'cache_creation_tokens' => $totalCacheCreate ?: null,
                'cache_read_tokens' => $totalCacheRead ?: null,
                'service_tier' => $serviceTier,
                'speed' => $speed,
            ],
            'citations' => $allCitations,
        ];
    }

    /**
     * Flatten an mcp_tool_result content payload (string or array of text blocks)
     * into a single string suitable for yielding to clients and persisting in
     * the conversation log.
     *
     * @param mixed $content
     */
    private function stringifyMcpResultContent($content): string {
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            $out = '';
            foreach ($content as $part) {
                if (is_object($part)) {
                    if (($part->type ?? null) === 'text') {
                        $out .= $part->text ?? '';
                    }
                } elseif (is_array($part)) {
                    if (($part['type'] ?? null) === 'text') {
                        $out .= $part['text'] ?? '';
                    }
                }
            }
            return $out !== '' ? $out : (string)json_encode($content);
        }
        if (is_object($content)) {
            return json_encode($content) ?: '';
        }
        return '';
    }

    /**
     * Non-streaming convenience: drive chatWithNativeMcp() to completion and
     * return a flat result array compatible with the legacy chat()/chatWithTools()
     * shape (response/model/usage/citations).
     *
     * @param list<array<string, mixed>> $mcpServers
     */
    public function chatWithNativeMcpCollect(
        array $messages,
        array $mcpServers,
        ?string $system = null,
        ?string $userId = null,
        array $options = []
    ): array {
        $text = '';
        $citations = [];
        $usage = ['input_tokens' => 0, 'output_tokens' => 0];
        $error = null;
        $refused = false;
        $refusalCategory = null;

        foreach ($this->chatWithNativeMcp($messages, $mcpServers, $system, $userId, $options) as $event) {
            switch ($event['type'] ?? null) {
                case 'text_delta':
                    $text .= $event['text'] ?? '';
                    break;
                case 'done':
                    $usage = $event['usage'] ?? $usage;
                    $citations = $event['citations'] ?? [];
                    break;
                case 'error':
                    $error = $event['error'] ?? 'Unknown error';
                    if (isset($event['usage']) && is_array($event['usage'])) {
                        $usage = $event['usage'];
                    }
                    if (($event['error_type'] ?? null) === 'refused') {
                        $refused = true;
                        $refusalCategory = $event['refusal_category'] ?? null;
                    }
                    break;
            }
        }

        // A refusal's partial text is incomplete: never returned as an answer.
        if ($refused) {
            return ['error' => (string)$error, 'error_type' => 'refused', 'refusal_category' => $refusalCategory, 'model' => $this->resolveRequestModel($userId, $options), 'usage' => $usage];
        }
        if ($error !== null && $text === '') {
            return ['error' => $error, 'model' => $this->resolveRequestModel($userId, $options), 'usage' => $usage];
        }

        return [
            'response' => $text,
            'model' => $this->resolveRequestModel($userId, $options),
            'usage' => $usage,
            'citations' => $citations,
        ];
    }
}
