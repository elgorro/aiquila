<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Controller;

use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\ConversationMapper;
use OCA\AIquila\Db\Message as MessageEntity;
use OCA\AIquila\Db\MessageFile;
use OCA\AIquila\Db\MessageFileMapper;
use OCA\AIquila\Db\MessageMapper;
use OCA\AIquila\Db\ProjectMapper;
use OCA\AIquila\Service\TeamService;
use OCA\AIquila\Db\ProjectPathMapper;
use OCA\AIquila\Http\SSEResponse;
use OCA\AIquila\Service\ClaudeModels;
use OCA\AIquila\Service\ClaudeSDKService;
use OCA\AIquila\Service\FileService;
use OCA\AIquila\Service\FilesService;
use OCA\AIquila\Service\ImageOptimizer;
use OCA\AIquila\Service\InstructionsService;
use OCA\AIquila\Service\McpClientService;
use OCA\AIquila\Service\McpToolsetChanges;
use OCA\AIquila\Service\NativeMcpService;
use OCA\AIquila\Service\Provider\AbstractOpenAiCompatibleProvider;
use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\LLMProviderInterface;
use OCA\AIquila\Service\Provider\NoPermittedProviderException;
use OCA\AIquila\Service\Provider\ThinkingProfileInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCA\AIquila\BackgroundJob\IndexConversationJob;
use OCA\AIquila\Service\ContextChatService;
use OCA\AIquila\Service\RuntimeContextService;
use OCA\AIquila\Service\ToolChanges;
use OCA\AIquila\Service\ToolTrace;
use OCA\AIquila\Service\UsageStatService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ConversationController extends Controller {
    use RequiresUserIdTrait;
    use ErrorResponseTrait;

    /** Plans of one turn's tools against a tool state other turns keep replacing, before it gives up on the state. */
    private const TOOL_STATE_ATTEMPTS = 3;
    /** Files read from one attached folder; the rest are only listed. */
    private const FOLDER_MAX_FILES = 20;
    /** Bytes read from one attached folder, summed over its files. */
    private const FOLDER_MAX_BYTES = 10 * 1024 * 1024;

    private ConversationMapper $conversationMapper;
    private MessageMapper $messageMapper;
    private MessageFileMapper $messageFileMapper;
    private ProjectMapper $projectMapper;
    private ProjectPathMapper $projectPathMapper;
    private LLMProviderFactory $providerFactory;
    private FileService $fileService;
    private FilesService $filesService;
    private ImageOptimizer $imageOptimizer;
    private McpClientService $mcpClient;
    private NativeMcpService $nativeMcp;
    private IJobList $jobList;
    private ContextChatService $contextChat;
    private RuntimeContextService $runtimeContext;
    private InstructionsService $instructions;
    private UsageStatService $usageStats;
    private ?string $userId;
    private LoggerInterface $logger;

    public function __construct(
        string $appName,
        IRequest $request,
        ConversationMapper $conversationMapper,
        MessageMapper $messageMapper,
        MessageFileMapper $messageFileMapper,
        ProjectMapper $projectMapper,
        ProjectPathMapper $projectPathMapper,
        LLMProviderFactory $providerFactory,
        FileService $fileService,
        FilesService $filesService,
        ImageOptimizer $imageOptimizer,
        McpClientService $mcpClient,
        NativeMcpService $nativeMcp,
        IJobList $jobList,
        ContextChatService $contextChat,
        RuntimeContextService $runtimeContext,
        InstructionsService $instructions,
        UsageStatService $usageStats,
        ?string $userId,
        LoggerInterface $logger,
        private ?TeamService $teams = null,
    ) {
        parent::__construct($appName, $request);
        $this->logger = $logger;
        $this->conversationMapper = $conversationMapper;
        $this->messageMapper = $messageMapper;
        $this->messageFileMapper = $messageFileMapper;
        $this->projectMapper = $projectMapper;
        $this->projectPathMapper = $projectPathMapper;
        $this->providerFactory = $providerFactory;
        $this->fileService = $fileService;
        $this->filesService = $filesService;
        $this->imageOptimizer = $imageOptimizer;
        $this->mcpClient = $mcpClient;
        $this->nativeMcp = $nativeMcp;
        $this->jobList = $jobList;
        $this->contextChat = $contextChat;
        $this->runtimeContext = $runtimeContext;
        $this->instructions = $instructions;
        $this->usageStats = $usageStats;
        $this->userId = $userId;
    }

    /**
     * The system prompt for a turn in $conversation, layered by
     * InstructionsService: instance instructions, the user's default, then the
     * project's prompt and paths. A deleted project just drops its layers.
     */
    private function buildSystemPrompt(Conversation $conversation): ?string {
        $userId = $this->requireUserId();
        $project = null;
        $paths = [];
        $projectId = $conversation->getProjectId();
        if ($projectId !== null) {
            try {
                $project = $this->projectMapper->findAccessible($projectId, $userId, $this->teams?->teamIdsFor($userId) ?? []);
                $paths = $this->projectPathMapper->findByProject($project->getId());
            } catch (DoesNotExistException $e) {
                $project = null;
            }
        }
        return $this->instructions->forChat($userId, $project, $paths);
    }

    /**
     * Title an untitled conversation after its first prompt. The stored row
     * decides, not this request's copy: a rename made while the reply was
     * being written is kept.
     */
    private function autoTitle(Conversation $conversation, string $prompt): void {
        if ($conversation->getTitle() !== null && $conversation->getTitle() !== '') {
            return;
        }
        $title = mb_substr($prompt, 0, 50);
        if (mb_strlen($prompt) > 50) {
            $title .= '…';
        }
        if ($this->conversationMapper->setTitleIfUntitled($conversation->getId(), $title)) {
            $conversation->setTitle($title);
        }
    }

    /**
     * Queue a best-effort Context Chat re-index for a conversation, off the
     * request path. No-op downstream when Context Chat is not installed.
     */
    private function queueContextChatIndex(int $conversationId): void {
        $this->jobList->add(IndexConversationJob::class, ['id' => $conversationId]);
    }

    /**
     * List all conversations for the current user
     *
     * 200: List of conversations
     *
     * @return JSONResponse<Http::STATUS_OK, list<array{id: int, userId: string, title: ?string, model: string, provider: ?string, createdAt: int, updatedAt: int, projectId: ?int, effort: ?string, thinking: ?bool, thinkingBudget: ?int, speedFast: ?bool}>, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function index(): JSONResponse {
        $conversations = $this->conversationMapper->findAllByUser($this->requireUserId());
        return new JSONResponse(array_map(
            fn(Conversation $c) => $c->jsonSerialize(),
            $conversations
        ));
    }

    /**
     * Create a new conversation
     *
     * Provider and model are snapshotted so the conversation keeps answering
     * from where it started even after the user changes their default. Omit
     * both to follow the user's setting (`provider` stays null).
     *
     * @param string|null $provider Provider to pin (null/'' follows the user's setting)
     * @param string|null $model Model to pin (null/'' uses the provider's default)
     *
     * 200: The created conversation
     * 400: Unknown provider
     * 403: The provider is not permitted for this user
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, userId: string, title: ?string, model: string, provider: ?string, createdAt: int, updatedAt: int, projectId: ?int, effort: ?string, thinking: ?bool, thinkingBudget: ?int, speedFast: ?bool}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function create(?string $provider = null, ?string $model = null): JSONResponse {
        // Validate before anything else: getProviderById() falls back to
        // Anthropic for an unknown id, which is right for a stale config value
        // but would let an arbitrary request string reach persistence unnoticed.
        if ($provider !== null && $provider !== '' && !$this->providerFactory->isKnownProviderId($provider)) {
            return $this->clientError(400, 'Unknown provider: ' . $provider);
        }
        // Pinning is a provider-selecting path like any other, so it is subject
        // to the same access rules as the settings pages.
        if ($provider !== null && $provider !== '' && !$this->providerFactory->isAllowedForUser($provider, $this->userId)) {
            return $this->forbiddenProvider($provider);
        }

        $now = time();
        $pinned = ($provider !== null && $provider !== '') ? $provider : null;
        try {
            $service = $pinned !== null
                ? $this->providerFactory->getProviderById($pinned)
                : $this->providerFactory->getProvider($this->userId);
        } catch (NoPermittedProviderException $e) {
            return $this->noProviderAvailable();
        }

        $conversation = new Conversation();
        $conversation->setUserId($this->requireUserId());
        $conversation->setProvider($pinned);
        $conversation->setModel(($model !== null && $model !== '') ? $model : $service->getModel($this->userId));
        $conversation->setCreatedAt($now);
        $conversation->setUpdatedAt($now);

        $conversation = $this->conversationMapper->insert($conversation);
        return new JSONResponse($conversation->jsonSerialize());
    }

    /**
     * Pin a provider and/or model on an existing conversation
     *
     * Passing an empty provider unpins it, so the conversation follows the
     * user's setting again. Changing the provider re-snapshots the model to
     * that provider's default unless one is given explicitly — otherwise the
     * conversation would carry a model id the new provider does not serve.
     *
     * @param int $id Conversation ID
     * @param string|null $provider Provider to pin ('' unpins, null keeps unchanged)
     * @param string|null $model Model to pin (null keeps unchanged)
     *
     * 200: Updated conversation
     * 400: Unknown provider
     * 403: The provider is not permitted for this user
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, userId: string, title: ?string, model: string, provider: ?string, createdAt: int, updatedAt: int, projectId: ?int, effort: ?string, thinking: ?bool, thinkingBudget: ?int, speedFast: ?bool}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function setModel(int $id, ?string $provider = null, ?string $model = null): JSONResponse {
        if (!$this->providerFactory->hasPermittedProvider($this->userId)) {
            return $this->noProviderAvailable();
        }
        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        if ($provider !== null) {
            if ($provider !== '' && !$this->providerFactory->isKnownProviderId($provider)) {
                return $this->clientError(400, 'Unknown provider: ' . $provider);
            }
            if ($provider !== '' && !$this->providerFactory->isAllowedForUser($provider, $this->userId)) {
                return $this->forbiddenProvider($provider);
            }
            $conversation->setProvider($provider === '' ? null : $provider);

            if ($model === null || $model === '') {
                $model = $this->resolveProvider($conversation)->getModel($this->userId);
            }

            // The pinned effort belongs to the old provider's vocabulary.
            if (!$this->resolveProvider($conversation)->getCapabilities()['effort']) {
                $conversation->setEffort(null);
            }

            // Likewise the budget, which is meaningless without thinking.
            if (!$this->resolveProvider($conversation)->getCapabilities()['thinking']) {
                $conversation->setThinkingBudget(null);
            }

            // And the on/off override, which only a thinking profile reads.
            if (!($this->resolveProvider($conversation) instanceof ThinkingProfileInterface)) {
                $conversation->setThinking(null);
            }
        }

        if ($model !== null && $model !== '') {
            $conversation->setModel($model);

            // A pinned effort the new model rejects would fall back silently on
            // every request; drop it so the conversation shows the real value.
            $effort = $conversation->getEffort();
            if ($effort !== null
                && !in_array($effort, $this->resolveProvider($conversation)->getAllowedEfforts($model), true)) {
                $conversation->setEffort(null);
            }
        }

        $conversation->setUpdatedAt(time());
        $this->conversationMapper->update($conversation);

        return new JSONResponse($conversation->jsonSerialize());
    }

    /**
     * Effective thinking and effort for the next message in a conversation
     *
     * Resolves the conversation's overrides, the user's and the instance
     * defaults, and the rules of the model that would answer — some models
     * always think, others cap the effort when thinking is off.
     *
     * @param int $id Conversation ID
     *
     * 200: Effective state. `state` is adaptive, budget, off or none (the provider has no thinking)
     * 403: No provider is permitted for this user
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{model: string, mode: string, state: string, alwaysOn: bool, effort: ?string, budget: ?int, adjustments: list<string>}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function thinking(int $id): JSONResponse {
        if (!$this->providerFactory->hasPermittedProvider($this->userId)) {
            return $this->noProviderAvailable();
        }
        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        $provider = $this->resolveProvider($conversation);
        if (!($provider instanceof ThinkingProfileInterface)) {
            // Report what is stored, so the API never claims "auto" over an
            // override; `state: none` says the provider will not act on it.
            $stored = $conversation->getThinking();
            return new JSONResponse([
                'model' => $provider->getModel($this->userId),
                'mode' => $stored === null ? 'auto' : ($stored ? 'on' : 'off'),
                'state' => 'none',
                'alwaysOn' => false,
                'effort' => $conversation->getEffort(),
                'budget' => null,
                'adjustments' => [],
            ]);
        }

        $state = $provider->describeThinking($this->userId, $this->conversationOptions($conversation));
        return new JSONResponse([
            'model' => $state['model'],
            'mode' => $state['mode'],
            'state' => $state['state'],
            'alwaysOn' => $state['always_on'],
            'effort' => $state['effort'],
            'budget' => $state['budget'],
            'adjustments' => $state['adjustments'],
        ]);
    }

    /**
     * Get a conversation with its messages and files
     *
     * @param int $id Conversation ID
     *
     * 200: Conversation with messages
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, userId: string, title: ?string, model: string, provider: ?string, createdAt: int, updatedAt: int, projectId: ?int, effort: ?string, thinking: ?bool, thinkingBudget: ?int, speedFast: ?bool, messages: list<array{id: int, conversationId: int, role: string, content: string, inputTokens: ?int, outputTokens: ?int, cacheCreationTokens: ?int, cacheReadTokens: ?int, latencyMs: ?int, citations: ?array<string, mixed>, documents: ?array<string, mixed>, thinkingSummary: ?string, createdAt: int, files: list<array{id: int, messageId: int, filePath: string, fileName: string, mimeType: ?string, createdAt: int}>}>}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function show(int $id): JSONResponse {
        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        $messages = $this->messageMapper->findByConversation($id);
        $messagesData = [];
        foreach ($messages as $msg) {
            $msgData = $msg->jsonSerialize();
            $msgData['files'] = array_map(
                fn(MessageFile $f) => $f->jsonSerialize(),
                $this->messageFileMapper->findByMessage($msg->getId())
            );
            $messagesData[] = $msgData;
        }

        $data = $conversation->jsonSerialize();
        $data['messages'] = $messagesData;
        return new JSONResponse($data);
    }

    /**
     * Update a conversation (title, project link, effort, thinking and/or fast-mode override)
     *
     * @param int $id Conversation ID
     * @param string $title New title
     * @param int|null $projectId Project ID to link (null to clear)
     * @param string|null $effort Effort override (low…max; empty string clears)
     * @param string|null $thinking Adaptive-thinking override ('on'/'off'; empty string clears)
     * @param string|null $thinkingBudget Explicit thinking budget in tokens (empty string clears)
     * @param string|null $speedFast Fast-mode override ('on'/'off'; empty string clears)
     *
     * 200: Updated conversation
     * 400: Invalid effort, thinking, thinkingBudget or speedFast value
     * 403: No provider is permitted for this user
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, userId: string, title: ?string, model: string, provider: ?string, createdAt: int, updatedAt: int, projectId: ?int, effort: ?string, thinking: ?bool, thinkingBudget: ?int, speedFast: ?bool}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, allowed: list<string>}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function update(int $id, string $title = '', ?int $projectId = null, ?string $effort = null, ?string $thinking = null, ?string $thinkingBudget = null, ?string $speedFast = null): JSONResponse {
        if (!$this->providerFactory->hasPermittedProvider($this->userId)) {
            return $this->noProviderAvailable();
        }
        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        if ($title !== '') {
            $conversation->setTitle($title);
        }

        // Allow explicitly setting or clearing project association
        $requestParams = $this->request->getParams();
        if (array_key_exists('projectId', $requestParams)) {
            $conversation->setProjectId($projectId);
        }

        if ($effort !== null && $effort !== '') {
            // Effort vocabularies differ per provider (Anthropic's low…max,
            // Mistral's none/high), so validate against the provider that owns
            // the conversation — checking a Mistral conversation against
            // Anthropic's table produced nonsense advice.
            $provider = $this->resolveProvider($conversation);
            if (!$provider->getCapabilities()['effort']) {
                return new JSONResponse([
                    'error' => $provider->getLabel() . ' does not support effort levels',
                    'errorId' => '',
                    'allowed' => [],
                ], 400);
            }

            $model = $conversation->getModel();
            $allowed = $provider->getAllowedEfforts($model);
            if (!in_array($effort, $allowed, true)) {
                return new JSONResponse([
                    'error' => $allowed === []
                        ? 'Model ' . $model . ' does not support effort'
                        : 'Invalid effort for ' . $model . '. Allowed: ' . implode(', ', $allowed),
                    'errorId' => '',
                    'allowed' => $allowed,
                ], 400);
            }
            $conversation->setEffort($effort);
        } elseif ($effort === '') {
            $conversation->setEffort(null);
        }

        if ($thinking !== null) {
            if (!in_array($thinking, ['on', 'off', 'auto', ''], true)) {
                return $this->clientError(400, 'Thinking must be "on", "off", "auto" or empty');
            }
            $provider = $this->resolveProvider($conversation);
            if (in_array($thinking, ['on', 'off'], true) && !($provider instanceof ThinkingProfileInterface)) {
                // Only a thinking profile reads the override; storing it on any
                // other provider would be a success that does nothing.
                return new JSONResponse([
                    'error' => $provider->getLabel() . ' does not support thinking',
                    'errorId' => '',
                    'allowed' => [],
                ], 400);
            }
            if ($thinking === 'off') {
                // Some models cannot stop thinking at all. Saying so beats
                // storing an "off" that every request would quietly ignore.
                $model = $provider->describeThinking($this->userId, $this->conversationOptions($conversation))['model'];
                if (!$provider->getThinkingProfile($model)['can_disable']) {
                    return $this->clientError(400, $model . ' always thinks, so thinking cannot be turned off. Lower the effort with /effort instead.');
                }
            }
            // "auto" and blank both hand the decision back to the defaults.
            $conversation->setThinking(in_array($thinking, ['', 'auto'], true) ? null : $thinking === 'on');
        }

        if ($thinkingBudget !== null && $thinkingBudget !== '') {
            // Like effort, an Anthropic concept — do not validate a Hetzner or
            // Ollama conversation against it.
            $provider = $this->resolveProvider($conversation);
            if (!$provider->getCapabilities()['thinking']) {
                return new JSONResponse([
                    'error' => $provider->getLabel() . ' does not support a thinking budget',
                    'errorId' => '',
                    'allowed' => [],
                ], 400);
            }

            if (!ctype_digit($thinkingBudget)) {
                return $this->clientError(400, 'Thinking budget must be a whole number of tokens');
            }

            // The API caps thinking and response text against the same
            // max_tokens, so the budget has to stay strictly below it.
            $budget = (int)$thinkingBudget;
            $ceiling = $provider->getMaxTokens($this->userId);
            if ($budget < ClaudeSDKService::MIN_THINKING_BUDGET || $budget >= $ceiling) {
                return $this->clientError(400, sprintf(
                    'Thinking budget must be between %d and %d tokens',
                    ClaudeSDKService::MIN_THINKING_BUDGET,
                    $ceiling - 1,
                ));
            }
            $conversation->setThinkingBudget($budget);
        } elseif ($thinkingBudget === '') {
            $conversation->setThinkingBudget(null);
        }

        if ($speedFast !== null) {
            if (!in_array($speedFast, ['on', 'off', ''], true)) {
                return $this->clientError(400, 'Fast mode must be "on", "off" or empty');
            }
            if ($speedFast === 'on') {
                // Fast mode is an Anthropic feature, and only on part of their
                // line-up. Refuse the provider first, then the model, so the
                // message names whichever one is actually in the way.
                $provider = $this->resolveProvider($conversation);
                if (!$provider->getCapabilities()['fast_mode']) {
                    return new JSONResponse([
                        'error' => $provider->getLabel() . ' does not support fast mode',
                        'errorId' => '',
                        'allowed' => [],
                    ], 400);
                }

                $model = $conversation->getModel();
                $resolved = ClaudeModels::resolveModel($model);
                $supported = $provider instanceof ClaudeSDKService
                    ? $provider->supportsFastMode($resolved)
                    : ClaudeModels::supportsFastMode($resolved);
                if (!$supported) {
                    return $this->clientError(400, 'Model ' . $model . ' does not support fast mode on ' . $provider->getLabel());
                }
            }
            $conversation->setSpeedFast($speedFast === '' ? null : $speedFast === 'on');
        }

        $conversation->setUpdatedAt(time());
        $this->conversationMapper->update($conversation);

        return new JSONResponse($conversation->jsonSerialize());
    }

    /**
     * Delete a conversation and all its messages and files
     *
     * @param int $id Conversation ID
     *
     * 200: Deletion confirmed
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{deleted: true}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function destroy(int $id): JSONResponse {
        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        // Delete files for each message
        $messages = $this->messageMapper->findByConversation($id);
        foreach ($messages as $msg) {
            $this->messageFileMapper->deleteByMessage($msg->getId());
        }
        $this->messageMapper->deleteByConversation($id);
        $this->conversationMapper->delete($conversation);

        // Drop the conversation from Context Chat (no-op when not installed).
        $this->contextChat->removeConversation($id);

        return new JSONResponse(['deleted' => true]);
    }

    /**
     * Send a message in a conversation and get Claude's response
     *
     * Returns the whole turn as one JSON response. The web UI sends turns
     * through the streaming variant (POST /api/conversations/{id}/messages/stream,
     * server-sent events) and falls back to this endpoint when a stream cannot
     * be opened, e.g. behind a reverse proxy that buffers text/event-stream.
     * This endpoint is supported and suits scripts and API clients that want
     * a single response rather than an event stream.
     *
     * @param int $id Conversation ID
     * @param string $prompt The user's message
     * @param list<string> $files Optional file paths to attach
     *
     * 200: User message and assistant response
     * 400: No prompt provided
     * 403: No provider is permitted for this user
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{userMessage: array<string, mixed>, assistantMessage: array<string, mixed>, conversation: array<string, mixed>}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    // Each call bills an LLM request. These are the endpoints the chat UI
    // actually uses — ChatController's limits never covered them.
    #[UserRateLimit(limit: 30, period: 60)]
    #[AnonRateLimit(limit: 30, period: 60)]
    #[OpenAPI]
    public function message(int $id, string $prompt = '', array $files = []): JSONResponse {
        if (!$this->providerFactory->hasPermittedProvider($this->userId)) {
            return $this->noProviderAvailable();
        }
        if (!$prompt && empty($files)) {
            return $this->clientError(400, 'No prompt provided');
        }

        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        $now = time();

        // 1. Create and persist user message
        $userMsg = new MessageEntity();
        $userMsg->setConversationId($id);
        $userMsg->setRole('user');
        $userMsg->setContent($prompt);
        $userMsg->setCreatedAt($now);
        $userMsg = $this->messageMapper->insert($userMsg);

        // 2. Persist attached files
        $fileEntities = [];
        foreach ($files as $filePath) {
            try {
                $info = $this->fileService->getInfo($filePath, $this->requireUserId());
            } catch (\Exception $e) {
                // Store with basic info if lookup fails
                $info = ['name' => basename($filePath), 'mimeType' => 'application/octet-stream'];
            }
            $mf = new MessageFile();
            $mf->setMessageId($userMsg->getId());
            $mf->setFilePath($filePath);
            $mf->setFileName($info['name'] ?? basename($filePath));
            $mf->setMimeType($info['mimeType'] ?? null);
            $mf->setCreatedAt($now);
            $mf = $this->messageFileMapper->insert($mf);
            $fileEntities[] = $mf;
        }

        // Today's date and the user's time zone, as a system row after the
        // user's message — only when it changed since the last one.
        $this->runtimeContext->recordIfChanged($id, $this->requireUserId(), $now);

        // 3-4. Build messages from the full history, re-attaching every file
        //      sent in this conversation so follow-ups keep their context.
        ['messages' => $claudeMessages, 'documents' => $documentsIndex] = $this->buildHistory($id, $this->usesFilesApi($conversation), $this->replaysReasoning($conversation));

        // 5. System prompt: instance, user and project layers.
        $systemPrompt = $this->buildSystemPrompt($conversation);

        // 6. Call Claude (with MCP tools if available). If the call fails because
        //    a cached Anthropic file_id was evicted server-side, drop the row,
        //    rebuild content blocks (re-uploading), and retry once.
        $startMs = (int)(microtime(true) * 1000.0);
        $options = $this->conversationOptions($conversation);
        $result = $this->callClaude($claudeMessages, $systemPrompt, $options, $conversation);
        //    The stale id may belong to a file from any earlier turn, so the
        //    whole history is rebuilt.
        if (
            isset($result['error'])
            && ($staleId = $this->filesService->extractStaleFileIdFromError(new \RuntimeException((string)$result['error']))) !== null
            && $this->filesService->evictByFileId($staleId)
        ) {
            ['messages' => $claudeMessages, 'documents' => $documentsIndex] = $this->buildHistory($id, $this->usesFilesApi($conversation), $this->replaysReasoning($conversation));
            $result = $this->callClaude($claudeMessages, $systemPrompt, $options, $conversation);
        }
        $latencyMs = (int)(microtime(true) * 1000.0) - $startMs;
        $this->usageStats->record(
            $this->userId,
            $this->resolveProvider($conversation),
            $result + (isset($options['model']) ? ['model' => $options['model']] : []),
            UsageStatService::TYPE_CHAT,
            $id,
        );

        if (isset($result['error'])) {
            // Persist error as assistant message so user sees it in history
            $assistantMsg = new MessageEntity();
            $assistantMsg->setConversationId($id);
            $assistantMsg->setRole('assistant');
            $assistantMsg->setContent('Error: ' . $result['error']);
            $assistantMsg->setLatencyMs($latencyMs);
            $assistantMsg->setCreatedAt(time());
            $assistantMsg = $this->messageMapper->insert($assistantMsg);

            $conversation->setUpdatedAt(time());
            $this->conversationMapper->update($conversation);

            return new JSONResponse([
                'userMessage' => $this->serializeMessage($userMsg, $fileEntities),
                'assistantMessage' => $assistantMsg->jsonSerialize(),
                'conversation' => $conversation->jsonSerialize(),
            ]);
        }

        // 7. Persist assistant response
        $assistantMsg = new MessageEntity();
        $assistantMsg->setConversationId($id);
        $assistantMsg->setRole('assistant');
        $assistantMsg->setContent($result['response']);
        $assistantMsg->setToolTrace(ToolTrace::encode($result['tool_trace'] ?? []));
        $assistantMsg->setReasoningContent(self::reasoningOf($result));
        $assistantMsg->setInputTokens($result['usage']['input_tokens'] ?? null);
        $assistantMsg->setOutputTokens($result['usage']['output_tokens'] ?? null);
        $assistantMsg->setCacheCreationTokens($result['usage']['cache_creation_tokens'] ?? null);
        $assistantMsg->setCacheReadTokens($result['usage']['cache_read_tokens'] ?? null);
        $assistantMsg->setLatencyMs($latencyMs);
        if (!empty($result['citations'])) {
            $assistantMsg->setCitations(json_encode($result['citations']) ?: null);
            if (!empty($documentsIndex)) {
                $assistantMsg->setDocuments(json_encode($documentsIndex) ?: null);
            }
        }
        $assistantMsg->setCreatedAt(time());
        $assistantMsg = $this->messageMapper->insert($assistantMsg);

        $conversation->setUpdatedAt(time());
        $this->conversationMapper->update($conversation);

        // 7. Auto-title: generate from first user message if no title yet
        $this->autoTitle($conversation, $prompt);

        $this->queueContextChatIndex($id);

        return new JSONResponse([
            'userMessage' => $this->serializeMessage($userMsg, $fileEntities),
            'assistantMessage' => $assistantMsg->jsonSerialize(),
            'conversation' => $conversation->jsonSerialize(),
        ]);
    }

    /**
     * Streaming variant of message(): sends the same conversation turn but
     * returns an SSE stream so the assistant text reaches the UI as it is
     * generated. Event types yielded over the stream:
     *
     *   user_message   — once at the start: persisted user message + files
     *   text_delta     — assistant text chunk
     *   tool_use       — finalized tool invocation (name + input)
     *   tool_result    — locally-executed tool output
     *   done           — terminal: usage totals + accumulated citations
     *   persisted      — final: persisted assistant message + conversation
     *   error          — terminal on failure (still followed by persisted
     *                    so the user sees what was streamed before the
     *                    error in their conversation history)
     *
     * Same precondition rules and error handling as message().
     *
     * @NoCSRFRequired
     */
    #[NoAdminRequired]
    // Each call bills an LLM request. These are the endpoints the chat UI
    // actually uses — ChatController's limits never covered them.
    #[UserRateLimit(limit: 30, period: 60)]
    #[AnonRateLimit(limit: 30, period: 60)]
    #[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
    public function messageStream(int $id, string $prompt = '', array $files = []): Response {
        if (!$prompt && empty($files)) {
            return $this->clientError(400, 'No prompt provided');
        }
        if (!$this->providerFactory->hasPermittedProvider($this->userId)) {
            return $this->noProviderAvailable();
        }
        try {
            $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }
        return new SSEResponse($this->streamConversationReply($id, $prompt, $files));
    }

    /**
     * The generator that drives messageStream(). Persists the user message
     * up front, runs chatWithToolsStream(), accumulates text/citations as
     * events flow through, and persists the assistant message on stream
     * completion (or on error, with whatever text streamed before failure).
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function streamConversationReply(int $id, string $prompt, array $files): \Generator {
        $now = time();

        try {
            $conversation = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            yield ['type' => 'error', 'error' => 'Conversation not found'];
            return;
        }

        // 1. Persist user message + files (mirrors message()).
        $userMsg = new MessageEntity();
        $userMsg->setConversationId($id);
        $userMsg->setRole('user');
        $userMsg->setContent($prompt);
        $userMsg->setCreatedAt($now);
        $userMsg = $this->messageMapper->insert($userMsg);

        $fileEntities = [];
        foreach ($files as $filePath) {
            try {
                $info = $this->fileService->getInfo($filePath, $this->requireUserId());
            } catch (\Exception $e) {
                $info = ['name' => basename($filePath), 'mimeType' => 'application/octet-stream'];
            }
            $mf = new MessageFile();
            $mf->setMessageId($userMsg->getId());
            $mf->setFilePath($filePath);
            $mf->setFileName($info['name'] ?? basename($filePath));
            $mf->setMimeType($info['mimeType'] ?? null);
            $mf->setCreatedAt($now);
            $mf = $this->messageFileMapper->insert($mf);
            $fileEntities[] = $mf;
        }

        yield ['type' => 'user_message', 'userMessage' => $this->serializeMessage($userMsg, $fileEntities)];

        $this->runtimeContext->recordIfChanged($id, $this->requireUserId(), $now);

        // 2. Build messages + system prompt (mirrors message()).
        ['messages' => $claudeMessages, 'documents' => $documentsIndex] = $this->buildHistory($id, $this->usesFilesApi($conversation), $this->replaysReasoning($conversation));

        $systemPrompt = $this->buildSystemPrompt($conversation);

        // 3. Pick the path: native MCP connector (Anthropic calls servers directly)
        //    or local agentic loop (PHP dispatches tools per turn). Native is
        //    only used when the active provider supports it AND the flag is on
        //    AND we can offer at least one HTTPS-reachable server descriptor;
        //    otherwise we fall back to the provider-agnostic local loop.
        $provider = $this->resolveProvider($conversation);
        $useNativeMcp = false;
        $nativeMcpServers = [];
        if ($provider->supportsNativeMcp() && $this->nativeMcp->isEnabledForUser($this->userId)) {
            $nativeMcpServers = $provider->getId() === 'mistral'
                ? $this->nativeMcp->buildMistralConnectorTools()
                : $this->nativeMcp->buildServerDefinitions();
            if (!empty($nativeMcpServers)) {
                $useNativeMcp = true;
            }
        }

        $tools = [];
        // Replaced below unless the native connector handles the tools instead;
        // keeping it callable spares every caller a null check.
        $toolExecutor = static fn(string $_name, array $_input): array => [];
        if (!$useNativeMcp) {
            try {
                $allTools = $this->mcpClient->getAllTools();
            } catch (\Throwable $e) {
                $allTools = ['tools' => [], 'mapping' => []];
            }
            $tools = $allTools['tools'] ?? [];
            $mapping = $allTools['mapping'] ?? [];
            $mcpClient = $this->mcpClient;
            $toolExecutor = function (string $name, array $input) use ($mcpClient, $mapping): array {
                return $mcpClient->executeTool($name, $input, $mapping);
            };
        }

        // 4. Drive the streaming generator, accumulating final state.
        $accumulatedText = '';
        $accumulatedThinking = '';
        $finalCitations = [];
        $finalToolTrace = [];
        $finalReasoning = null;
        $finalUsage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_tokens' => null, 'cache_read_tokens' => null];
        $errorMessage = null;
        $startMs = (int)(microtime(true) * 1000.0);
        $options = $this->conversationOptions($conversation);

        if (!$useNativeMcp) {
            ['tools' => $tools, 'messages' => $claudeMessages] = $this->toolsForTurn($conversation, $provider, $tools, $claudeMessages, $options);
        } else {
            ['options' => $options, 'messages' => $claudeMessages] = $this->toolsetsForTurn($conversation, $provider, $nativeMcpServers, $claudeMessages, $options);
        }
        // A request without our tools cannot carry tool_use blocks.
        if ($useNativeMcp || $tools === []) {
            $claudeMessages = ToolTrace::flatten($claudeMessages);
        }

        $eventStream = $useNativeMcp
            ? $provider->chatWithNativeMcp(
                $claudeMessages,
                $nativeMcpServers,
                $systemPrompt,
                $this->userId,
                $options,
            )
            : $provider->chatWithToolsStream(
                $claudeMessages,
                $tools,
                $toolExecutor,
                $systemPrompt,
                $this->userId,
                $options,
            );

        // A provider reports a failed turn as an `error` event, but it can also
        // throw outright — a transport error mid-generation, a malformed
        // upstream frame. Both have to end the same way: whatever streamed so
        // far is persisted below and the client still gets `error` followed by
        // `persisted`, rather than a stream that simply stops.
        try {
            foreach ($eventStream as $event) {
                switch ($event['type'] ?? null) {
                    case 'text_delta':
                        $accumulatedText .= $event['text'] ?? '';
                        break;
                    case 'thinking_delta':
                        $accumulatedThinking .= $event['text'] ?? '';
                        break;
                    case 'done':
                        $finalCitations = $event['citations'] ?? [];
                        $finalUsage = $event['usage'] ?? $finalUsage;
                        // Stored with the answer, not sent to the browser.
                        $finalToolTrace = $event['tool_trace'] ?? [];
                        $finalReasoning = self::reasoningOf($event);
                        unset($event['tool_trace'], $event['reasoning_content']);
                        break;
                    case 'error':
                        $errorMessage = $event['error'] ?? 'Stream error';
                        if (isset($event['usage']) && is_array($event['usage'])) {
                            $finalUsage = $event['usage'];
                        }
                        // A refusal's partial output is incomplete and must
                        // not be kept as if it were an answer.
                        if (($event['error_type'] ?? null) === 'refused') {
                            $accumulatedText = '';
                            $accumulatedThinking = '';
                        }
                        break;
                }
                yield $event;
            }
        } catch (\Throwable $e) {
            $this->logger->error('AIquila: conversation stream failed', [
                'conversationId' => $id,
                'exception' => $e,
            ]);
            $errorMessage = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
            yield ['type' => 'error', 'error' => $errorMessage];
        }

        $latencyMs = (int)(microtime(true) * 1000.0) - $startMs;

        // 5. Persist assistant message — even on error, so partial output is preserved.
        $assistantContent = $accumulatedText !== ''
            ? $accumulatedText
            : ($errorMessage !== null ? 'Error: ' . $errorMessage : '');
        if ($errorMessage !== null && $accumulatedText !== '') {
            $assistantContent .= "\n\n_(stream interrupted: " . $errorMessage . ')_';
        }

        $assistantMsg = new MessageEntity();
        $assistantMsg->setConversationId($id);
        $assistantMsg->setRole('assistant');
        $assistantMsg->setContent($assistantContent);
        $this->usageStats->record(
            $this->userId,
            $provider,
            ['usage' => $finalUsage] + (isset($options['model']) ? ['model' => $options['model']] : []),
            UsageStatService::TYPE_CHAT,
            $id,
        );
        $assistantMsg->setInputTokens($finalUsage['input_tokens'] ?? null);
        $assistantMsg->setOutputTokens($finalUsage['output_tokens'] ?? null);
        $assistantMsg->setCacheCreationTokens($finalUsage['cache_creation_tokens'] ?? null);
        $assistantMsg->setCacheReadTokens($finalUsage['cache_read_tokens'] ?? null);
        $assistantMsg->setLatencyMs($latencyMs);
        if ($accumulatedThinking !== '') {
            $assistantMsg->setThinkingSummary($accumulatedThinking);
        }
        if ($errorMessage === null) {
            $assistantMsg->setToolTrace(ToolTrace::encode($finalToolTrace));
            $assistantMsg->setReasoningContent($finalReasoning);
        }
        if (!empty($finalCitations)) {
            $assistantMsg->setCitations(json_encode($finalCitations) ?: null);
            if (!empty($documentsIndex)) {
                $assistantMsg->setDocuments(json_encode($documentsIndex) ?: null);
            }
        }
        $assistantMsg->setCreatedAt(time());
        $assistantMsg = $this->messageMapper->insert($assistantMsg);

        $conversation->setUpdatedAt(time());
        $this->conversationMapper->update($conversation);

        // 6. Auto-title (mirrors message()).
        $this->autoTitle($conversation, $prompt);

        $this->queueContextChatIndex($id);

        yield [
            'type' => 'persisted',
            'assistantMessage' => $assistantMsg->jsonSerialize(),
            'conversation' => $conversation->jsonSerialize(),
        ];
    }

    /**
     * Duplicate a conversation with all its messages and files
     *
     * @param int $id Conversation ID
     *
     * 200: The duplicated conversation
     * 404: Conversation not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, userId: string, title: ?string, model: string, provider: ?string, createdAt: int, updatedAt: int, projectId: ?int, effort: ?string, thinking: ?bool, thinkingBudget: ?int, speedFast: ?bool}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function duplicate(int $id): JSONResponse {
        try {
            $original = $this->conversationMapper->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException $e) {
            return $this->clientError(404, 'Conversation not found');
        }

        $now = time();

        // Clone conversation
        $newConv = new Conversation();
        $newConv->setUserId($this->requireUserId());
        $newConv->setTitle(($original->getTitle() ?? '') . ' (copy)');
        $newConv->setModel($original->getModel());
        // The copy must answer like the original: carry the pinned provider and
        // the per-conversation overrides, not just the model. A pin the user is
        // no longer permitted to use is dropped rather than copied forward, so
        // the copy follows their current setting instead of carrying a denied
        // provider into a brand-new conversation.
        $originalProvider = $original->getProvider();
        $newConv->setProvider(
            $originalProvider !== null && $this->providerFactory->isAllowedForUser($originalProvider, $this->userId)
                ? $originalProvider
                : null,
        );
        $newConv->setEffort($original->getEffort());
        $newConv->setThinking($original->getThinking());
        $newConv->setThinkingBudget($original->getThinkingBudget());
        $newConv->setSpeedFast($original->getSpeedFast());
        $newConv->setProjectId($original->getProjectId());
        $newConv->setCreatedAt($now);
        $newConv->setUpdatedAt($now);
        $newConv = $this->conversationMapper->insert($newConv);

        // Clone messages and their files, context notes included, so the copy
        // renders the same requests as the original.
        $messages = $this->messageMapper->findByConversation($id, true);
        foreach ($messages as $msg) {
            $newMsg = new MessageEntity();
            $newMsg->setConversationId($newConv->getId());
            $newMsg->setRole($msg->getRole());
            $newMsg->setContent($msg->getContent());
            $newMsg->setInputTokens($msg->getInputTokens());
            $newMsg->setOutputTokens($msg->getOutputTokens());
            $newMsg->setCacheCreationTokens($msg->getCacheCreationTokens());
            $newMsg->setCacheReadTokens($msg->getCacheReadTokens());
            $newMsg->setLatencyMs($msg->getLatencyMs());
            $newMsg->setCitations($msg->getCitations());
            $newMsg->setDocuments($msg->getDocuments());
            $newMsg->setToolTrace($msg->getToolTrace());
            $newMsg->setReasoningContent($msg->getReasoningContent());
            $newMsg->setCreatedAt($msg->getCreatedAt());
            $newMsg = $this->messageMapper->insert($newMsg);

            $files = $this->messageFileMapper->findByMessage($msg->getId());
            foreach ($files as $file) {
                $newFile = new MessageFile();
                $newFile->setMessageId($newMsg->getId());
                $newFile->setFilePath($file->getFilePath());
                $newFile->setFileName($file->getFileName());
                $newFile->setMimeType($file->getMimeType());
                $newFile->setCreatedAt($file->getCreatedAt());
                $this->messageFileMapper->insert($newFile);
            }
        }

        $this->queueContextChatIndex($newConv->getId());

        return new JSONResponse($newConv->jsonSerialize());
    }

    /**
     * Search messages across all conversations
     *
     * @param string $query Search query
     * @param int $limit Max results
     * @param int $cursor Pagination cursor (message ID)
     *
     * 200: Matching messages
     *
     * @return JSONResponse<Http::STATUS_OK, list<array<string, mixed>>, array{}>
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function search(string $query = '', int $limit = 20, int $cursor = 0): JSONResponse {
        if (trim($query) === '') {
            return new JSONResponse([]);
        }

        $messages = $this->messageMapper->search($this->requireUserId(), $query, $limit, $cursor);
        $result = [];
        foreach ($messages as $msg) {
            $data = $msg->jsonSerialize();
            try {
                $conv = $this->conversationMapper->findByIdAndUser($msg->getConversationId(), $this->requireUserId());
                $data['conversationTitle'] = $conv->getTitle();
            } catch (DoesNotExistException $e) {
                $data['conversationTitle'] = null;
            }
            $result[] = $data;
        }

        return new JSONResponse($result);
    }

    /**
     * Build the provider message list for a conversation from its stored history.
     *
     * Files attached to any earlier user message are re-attached to that
     * message on every turn, so a follow-up question still sees the document
     * it refers to. Files are re-read from Nextcloud each time; unchanged
     * images and PDFs resolve to the cached Anthropic file_id, and a file
     * that has since been deleted becomes a "could not be read" note.
     *
     * @return array{messages: list<array{role: string, content: string|list<array<string, mixed>>, reasoning_content?: string}>, documents: list<array{index:int,path:string,title:string,mimeType:string,fileId?:string}>}
     */
    private function buildHistory(int $conversationId, bool $useFilesApi = true, bool $withReasoning = false): array {
        $messages = [];
        $documents = [];
        foreach ($this->messageMapper->findByConversation($conversationId, true) as $msg) {
            $content = $msg->getContent();
            if ($msg->getRole() === 'user') {
                $paths = array_map(
                    fn(MessageFile $f) => $f->getFilePath(),
                    $this->messageFileMapper->findByMessage($msg->getId())
                );
                if ($paths !== []) {
                    $built = $this->buildFileContentBlocks($paths, count($documents), $useFilesApi);
                    $documents = array_merge($documents, $built['documents']);
                    if ($built['blocks'] !== []) {
                        $content = array_merge($built['blocks'], [['type' => 'text', 'text' => $content]]);
                    }
                }
            }
            // A turn's tool changes go back in place, as blocks.
            if ($msg->getRole() === 'system' && $msg->getToolTrace() !== null) {
                $content = array_merge(
                    $content === '' ? [] : [['type' => 'text', 'text' => $content]],
                    ToolChanges::decodeBlocks($msg->getToolTrace()),
                );
            }
            // The tool calls behind an answer go back in ahead of it, so the
            // model sees what its tools returned and need not call them again.
            if ($msg->getRole() === 'assistant') {
                array_push($messages, ...ToolTrace::decode($msg->getToolTrace(), $withReasoning));
            }
            $entry = ['role' => $msg->getRole(), 'content' => $content];
            $reasoning = $msg->getReasoningContent();
            if ($withReasoning && $msg->getRole() === 'assistant' && $reasoning !== null && $reasoning !== '') {
                $entry['reasoning_content'] = $reasoning;
            }
            $messages[] = $entry;
        }
        return ['messages' => $messages, 'documents' => $documents];
    }

    /**
     * Build Anthropic content blocks for the given Nextcloud file paths.
     *
     * Images become vision blocks (optimized), PDFs document blocks, and
     * anything else a text block. Returns the blocks alongside a documents
     * index — one entry per `type:document` block in the order Anthropic sees
     * them. The documents index is what citation `document_index` values
     * resolve against, so the frontend can map a citation back to a Nextcloud
     * file path and open it.
     *
     * @param string[] $files
     * @param int $indexOffset Documents already placed earlier in the same
     *                         request; `document_index` counts across all of them
     * @return array{blocks: array<int, array<string, mixed>>, documents: array<int, array{index:int,path:string,title:string,mimeType:string,fileId?:string}>}
     */
    private function buildFileContentBlocks(array $files, int $indexOffset = 0, bool $useFilesApi = true): array {
        $blocks = [];
        $documents = [];
        foreach ($files as $filePath) {
            try {
                $info = $this->fileService->getInfo($filePath, $this->requireUserId());
                if (($info['type'] ?? 'file') === 'folder') {
                    $built = $this->buildFolderContentBlocks($filePath, $indexOffset + count($documents), $useFilesApi);
                    $blocks = array_merge($blocks, $built['blocks']);
                    $documents = array_merge($documents, $built['documents']);
                    continue;
                }
                $fileData = $this->fileService->getContent($filePath, $this->requireUserId());
                $mimeType = $fileData['mimeType'];

                if (str_starts_with($mimeType, 'image/') && $this->imageOptimizer->isSupported($mimeType)) {
                    $optimized = $this->imageOptimizer->optimize(
                        base64_decode($fileData['content']),
                        $mimeType
                    );
                    $imageBlock = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'base64',
                            'media_type' => $optimized['mimeType'],
                            'data' => $optimized['data'],
                        ],
                    ];
                    $rawBytes = base64_decode($optimized['data']);
                    $fileId = $this->userId !== null && $useFilesApi
                        ? $this->filesService->getOrUploadFileId($rawBytes, $fileData['name'], $optimized['mimeType'], $this->userId)
                        : null;
                    if ($fileId !== null) {
                        $imageBlock['source'] = ['type' => 'file', 'file_id' => $fileId];
                    }
                    $blocks[] = $imageBlock;
                } elseif ($mimeType === 'application/pdf') {
                    $docBlock = [
                        'type' => 'document',
                        'source' => [
                            'type' => 'base64',
                            'media_type' => 'application/pdf',
                            'data' => $fileData['content'],
                        ],
                        'title' => $fileData['name'],
                        'citations' => ['enabled' => true],
                    ];
                    $rawBytes = base64_decode($fileData['content']);
                    $fileId = $this->userId !== null && $useFilesApi
                        ? $this->filesService->getOrUploadFileId($rawBytes, $fileData['name'], 'application/pdf', $this->userId)
                        : null;
                    if ($fileId !== null) {
                        $docBlock['source'] = ['type' => 'file', 'file_id' => $fileId];
                    }
                    $entry = [
                        'index' => $indexOffset + count($documents),
                        'path' => $filePath,
                        'title' => $fileData['name'],
                        'mimeType' => 'application/pdf',
                    ];
                    if ($fileId !== null) {
                        $entry['fileId'] = $fileId;
                    }
                    $documents[] = $entry;
                    $blocks[] = $docBlock;
                } else {
                    $blocks[] = [
                        'type' => 'text',
                        'text' => "--- File: {$fileData['name']} ({$mimeType}, {$fileData['size']} bytes) ---\n{$fileData['content']}",
                    ];
                }
            } catch (\Exception $e) {
                // This text is sent to the LLM provider, so an exception message
                // here would ship server paths off-instance. Log it, tell the
                // model only that the file was unreadable.
                $this->logger->warning(
                    'Could not attach file to conversation',
                    ['exception' => $e, 'file' => basename($filePath)],
                );
                $blocks[] = [
                    'type' => 'text',
                    'text' => "--- File: " . basename($filePath) . " (could not be read) ---",
                ];
            }
        }
        return ['blocks' => $blocks, 'documents' => $documents];
    }

    /**
     * Content blocks for an attached folder: a listing of everything directly
     * in it, then the files at its top level, read like single attachments.
     * Subfolders are listed, not entered. Files past FOLDER_MAX_FILES or the
     * FOLDER_MAX_BYTES budget are listed but not read, and the listing says so.
     *
     * @param int $indexOffset Documents already placed earlier in the request
     * @return array{blocks: array<int, array<string, mixed>>, documents: array<int, array{index:int,path:string,title:string,mimeType:string,fileId?:string}>}
     */
    private function buildFolderContentBlocks(string $folderPath, int $indexOffset, bool $useFilesApi): array {
        $listing = $this->fileService->listDirectory($folderPath, $this->requireUserId());
        $items = $listing['items'];
        usort($items, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        $base = rtrim($folderPath, '/');
        $read = [];
        $bytes = 0;
        $lines = [];
        foreach ($items as $item) {
            if ($item['type'] === 'folder') {
                $lines[] = "- {$item['name']}/ (folder)";
                continue;
            }
            $attach = count($read) < self::FOLDER_MAX_FILES && $bytes + $item['size'] <= self::FOLDER_MAX_BYTES;
            if ($attach) {
                $read[] = $base . '/' . $item['name'];
                $bytes += $item['size'];
            }
            $lines[] = "- {$item['name']} ({$item['mimeType']}, {$item['size']} bytes)" . ($attach ? '' : ' [not read: folder limit reached]');
        }

        $name = basename($base) !== '' ? basename($base) : '/';
        $header = "--- Folder: {$name} ({$base}, " . count($items) . ' items) ---';
        $text = $items === []
            ? $header . "\n(empty)"
            : $header . "\n" . implode("\n", $lines);

        $built = $this->buildFileContentBlocks($read, $indexOffset, $useFilesApi);
        return [
            'blocks' => array_merge([['type' => 'text', 'text' => $text]], $built['blocks']),
            'documents' => $built['documents'],
        ];
    }

    /**
     * @return JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     */
    private function forbiddenProvider(string $providerId): JSONResponse {
        return $this->clientError(
            Http::STATUS_FORBIDDEN,
            'You are not permitted to use this provider: ' . $providerId,
        );
    }

    /**
     * @return JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     */
    private function noProviderAvailable(): JSONResponse {
        return $this->clientError(
            Http::STATUS_FORBIDDEN,
            NoPermittedProviderException::USER_MESSAGE,
        );
    }

    /**
     * Whether attachments for this conversation may go to the Files API. A
     * provider that is denied here fails later with its own error, so this
     * only has to avoid an upload nothing can use.
     */
    private function usesFilesApi(Conversation $conversation): bool {
        try {
            return FilesService::acceptsFileIds($this->resolveProvider($conversation));
        } catch (NoPermittedProviderException $e) {
            return false;
        }
    }

    /**
     * The provider that should serve a conversation.
     *
     * A pinned provider wins; null falls back to the user's current setting,
     * which is what every pre-existing conversation does. getProviderForUser()
     * degrades rather than fails: a pin that later stops being registered — or
     * that the admin has since blocked for this user — falls back to the user's
     * current provider instead of continuing to be honoured.
     *
     * @throws NoPermittedProviderException when every provider is blocked
     */
    /**
     * Whether the conversation's provider wants earlier assistant turns'
     * `reasoning_content` back (DeepSeek, with tools). Other providers never
     * see the key.
     */
    private function replaysReasoning(Conversation $conversation): bool {
        $provider = $this->resolveProvider($conversation);
        return $provider instanceof AbstractOpenAiCompatibleProvider && $provider->passesBackReasoning();
    }

    /**
     * The final answer's `reasoning_content` from a provider result or a
     * `done` event, for storage; null when there is none.
     *
     * @param array<array-key, mixed> $result
     */
    private static function reasoningOf(array $result): ?string {
        $reasoning = $result['reasoning_content'] ?? null;
        return is_string($reasoning) && $reasoning !== '' ? $reasoning : null;
    }

    private function resolveProvider(Conversation $conversation): LLMProviderInterface {
        return $this->providerFactory->getProviderForUser($this->userId, $conversation->getProvider());
    }

    /**
     * Per-conversation request options (effort / thinking / fast-mode overrides).
     * Unset overrides are omitted so provider-side defaults apply.
     */
    private function conversationOptions(Conversation $conversation): array {
        $options = [];
        // Only a pinned conversation overrides the model. An unpinned one
        // follows the user's setting for both provider and model, so passing
        // its snapshotted model would send e.g. a Claude model id to whichever
        // provider the user switched to.
        if ($conversation->getProvider() !== null && $conversation->getModel() !== '') {
            $options['model'] = $conversation->getModel();
        }
        if ($conversation->getEffort() !== null) {
            $options['effort'] = $conversation->getEffort();
        }
        if ($conversation->getThinking() !== null) {
            $options['thinking'] = $conversation->getThinking();
        }
        if ($conversation->getThinkingBudget() !== null) {
            $options['thinking_budget'] = $conversation->getThinkingBudget();
        }
        if ($conversation->getSpeedFast() !== null) {
            $options['speed'] = $conversation->getSpeedFast();
        }
        // The chat shows what the model thought, so ask for readable summaries
        // where the model would otherwise return empty thinking text.
        $options['thinking_display'] = true;
        return $options;
    }

    /**
     * Call the conversation's LLM provider with MCP tool support if available
     */
    private function callClaude(array $messages, ?string $systemPrompt = null, array $options = [], ?Conversation $conversation = null): array {
        $provider = $conversation !== null
            ? $this->resolveProvider($conversation)
            : $this->providerFactory->getProvider($this->userId);

        if ($provider->supportsNativeMcp() && $this->nativeMcp->isEnabledForUser($this->userId)) {
            $mcpServers = $provider->getId() === 'mistral'
                ? $this->nativeMcp->buildMistralConnectorTools()
                : $this->nativeMcp->buildServerDefinitions();
            if (!empty($mcpServers)) {
                ['options' => $options, 'messages' => $messages] = $this->toolsetsForTurn($conversation, $provider, $mcpServers, $messages, $options);
                // The connector's tools are Anthropic's, not ours: replay ours as text.
                return $provider->chatWithNativeMcpCollect(
                    ToolTrace::flatten($messages),
                    $mcpServers,
                    $systemPrompt,
                    $this->userId,
                    $options,
                );
            }
        }

        try {
            $allTools = $this->mcpClient->getAllTools();
        } catch (\Throwable $e) {
            $allTools = ['tools' => [], 'mapping' => []];
        }

        if (!empty($allTools['tools'])) {
            $mapping = $allTools['mapping'];
            $mcpClient = $this->mcpClient;
            ['tools' => $turnTools, 'messages' => $messages] = $this->toolsForTurn($conversation, $provider, $allTools['tools'], $messages, $options);
            return $provider->chatWithTools(
                $messages,
                $turnTools,
                function (string $name, array $input) use ($mcpClient, $mapping): array {
                    return $mcpClient->executeTool($name, $input, $mapping);
                },
                $systemPrompt,
                $this->userId,
                $options,
            );
        }

        // No tools defined on this request, so earlier tool calls go as text.
        ['messages' => $messages] = $this->toolsForTurn($conversation, $provider, [], $messages, $options);
        return $provider->chat(ToolTrace::flatten($messages), $systemPrompt, $this->userId, $options);
    }

    /**
     * The tools to send this turn, and $messages ready for them.
     *
     * Where the model and platform take mid-conversation tool changes, the
     * conversation keeps the tools it declared first and appends changes
     * (see ToolChanges): a change is stored as a system row right after the
     * user's message and added to $messages, so this and later turns carry
     * it in place. Elsewhere $tools goes out as is, and any change blocks in
     * the history are described as text.
     *
     * @param list<array<string, mixed>> $tools the tools available now
     * @return array{tools: list<array<string, mixed>>, messages: array}
     */
    private function toolsForTurn(?Conversation $conversation, LLMProviderInterface $provider, array $tools, array $messages, array $options): array {
        if ($conversation === null) {
            return ['tools' => $tools, 'messages' => ToolChanges::describeAll($messages)];
        }
        $supported = $tools !== []
            && $provider instanceof ClaudeSDKService
            && $provider->supportsMidConversationToolChanges($this->userId, $options);
        $byValue = $supported && $provider instanceof ClaudeSDKService && $provider->supportsInlineTools($this->userId, $options);

        $plan = !$supported ? null : static function (?string $stored) use ($tools, $byValue): array {
            $state = ToolChanges::decodeState($stored);
            $plan = ToolChanges::plan($state, $tools, $byValue);
            return [
                'state' => ToolChanges::encodeState($plan['state']),
                'blocks' => $plan['blocks'],
                // A state this planner cannot read (the native connector's)
                // has change rows of its own: they become text.
                'reset' => $plan['reset'] || ($stored !== null && $state === null),
                'send' => $plan['tools'],
            ];
        };
        $turn = $this->planToolChanges($conversation, $plan, $messages);
        return ['tools' => $turn['send'] ?? $tools, 'messages' => $turn['messages']];
    }

    /**
     * The native connector's counterpart of toolsForTurn(): the options and
     * $messages for a turn that hands $servers to the provider as
     * `mcp_servers`.
     *
     * Where the platform and model take it, the conversation keeps the
     * toolsets it declared first and offers a server enabled later by a
     * `tool_addition` (see McpToolsetChanges), stored and replayed like the
     * local loop's changes. Elsewhere each server gets a toolset, and any
     * change blocks in the history are described as text.
     *
     * @param list<array<string, mixed>> $servers this turn's `mcp_servers`
     * @return array{options: array, messages: array}
     */
    private function toolsetsForTurn(?Conversation $conversation, LLMProviderInterface $provider, array $servers, array $messages, array $options): array {
        if ($conversation === null) {
            return ['options' => $options, 'messages' => ToolChanges::describeAll($messages)];
        }
        $names = array_map(static fn (array $s): string => (string)($s['name'] ?? ''), $servers);
        $supported = $provider instanceof ClaudeSDKService
            && $provider->supportsMcpToolsetChanges($this->userId, $options);

        $plan = !$supported ? null : static function (?string $stored) use ($names): array {
            $state = McpToolsetChanges::decodeState($stored);
            $plan = McpToolsetChanges::plan($state, $names);
            return [
                'state' => McpToolsetChanges::encodeState($plan['state']),
                'blocks' => $plan['blocks'],
                // The local loop's state: its change rows become text.
                'reset' => $plan['reset'] || ($stored !== null && $state === null),
                'send' => $plan['toolsets'],
            ];
        };
        $turn = $this->planToolChanges($conversation, $plan, $messages);
        if ($turn['send'] !== null) {
            $options['mcp_toolsets'] = $turn['send'];
        }
        return ['options' => $options, 'messages' => $turn['messages']];
    }

    /**
     * Run one turn's tool-change plan against the conversation's stored
     * state, and store what it decides: the new state, and its change blocks
     * as a system row right after the user's message, added to $messages so
     * this and later turns carry them in place.
     *
     * Another turn of the same conversation may write the state between
     * this one's read and write. Each write is a compare-and-swap, so the
     * loser reads the winner's state and plans again.
     *
     * $plan maps the stored state to the next one, its change blocks, whether
     * it started over, and what to `send` as `tools`. It is null where the
     * feature is unavailable: a stored state ends, and every change block in
     * the history is described as text. `send` comes back null then, and
     * when other turns kept winning.
     *
     * @param (callable(?string): array{state: string, blocks: list<array<string, mixed>>, reset: bool, send: list<array<string, mixed>>})|null $plan
     * @return array{send: list<array<string, mixed>>|null, messages: array}
     */
    private function planToolChanges(Conversation $conversation, ?callable $plan, array $messages): array {
        for ($attempt = 1; $attempt <= self::TOOL_STATE_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                $this->conversationMapper->reloadToolState($conversation);
            }
            $stored = $conversation->getToolState();

            if ($plan === null) {
                if ($stored !== null) {
                    if (!$this->conversationMapper->swapToolState($conversation, null)) {
                        continue;
                    }
                    $this->retireToolChanges($conversation);
                }
                return ['send' => null, 'messages' => ToolChanges::describeAll($messages)];
            }

            $planned = $plan($stored);
            if (!$this->conversationMapper->swapToolState($conversation, $planned['state'])) {
                continue;
            }
            if ($planned['reset']) {
                // The tools changed in a way that cannot be appended, or the
                // by-value definitions reached their cap: the declared list
                // starts over and this request rebuilds the cache once. Earlier
                // changes become text.
                $this->logger->info('AIquila: conversation tools changed, starting their state over', ['conversationId' => $conversation->getId()]);
                $this->retireToolChanges($conversation);
                $messages = ToolChanges::describeAll($messages);
            }

            if ($planned['blocks'] !== []) {
                $row = new MessageEntity();
                $row->setConversationId($conversation->getId());
                $row->setRole('system');
                $row->setContent('');
                $row->setToolTrace(ToolChanges::encodeBlocks($planned['blocks']));
                $row->setCreatedAt(time());
                $this->messageMapper->insert($row);
                $messages[] = ['role' => 'system', 'content' => $planned['blocks']];
            }
            return ['send' => $planned['send'], 'messages' => $messages];
        }

        // Other turns kept winning. This turn leaves the state to them and
        // goes out as if there were none: always correct, just uncached.
        $this->logger->info('AIquila: conversation tool state kept changing, sending this turn without it', ['conversationId' => $conversation->getId()]);
        return ['send' => null, 'messages' => ToolChanges::describeAll($messages)];
    }

    /**
     * Turn a conversation's stored change rows into text, once, so later
     * turns replay what happened without blocks that refer to a declared
     * list that no longer exists. Called once the state has been ended or
     * restarted; the rows are not the state, so no swap guards them.
     */
    private function retireToolChanges(Conversation $conversation): void {
        foreach ($this->messageMapper->findByConversation($conversation->getId(), true) as $msg) {
            if ($msg->getRole() !== 'system' || $msg->getToolTrace() === null) {
                continue;
            }
            $texts = array_map(ToolChanges::describe(...), ToolChanges::decodeBlocks($msg->getToolTrace()));
            $msg->setContent(trim($msg->getContent() . "\n" . implode("\n", $texts)));
            $msg->setToolTrace(null);
            $this->messageMapper->update($msg);
        }
    }

    /**
     * Serialize a message entity with its file entities
     */
    private function serializeMessage(MessageEntity $msg, array $files): array {
        $data = $msg->jsonSerialize();
        $data['files'] = array_map(fn(MessageFile $f) => $f->jsonSerialize(), $files);
        return $data;
    }
}
