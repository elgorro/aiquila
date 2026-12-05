<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\AIquila\Controller;

use OCA\AIquila\Service\BatchRunNotifications;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\InstructionsService;
use OCA\AIquila\Service\NativeMcpService;
use OCA\AIquila\Service\SearchSettings;
use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\NoPermittedProviderException;
use OCA\AIquila\Service\Provider\ProviderSettingsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\AIquila\Service\AppSettings;

class SettingsController extends Controller {
    use ErrorResponseTrait;
    use RequiresUserIdTrait;

    private AppSettings $config;
    private ?string $userId;
    private LLMProviderFactory $providerFactory;
    private CredentialService $credentials;
    private NativeMcpService $nativeMcp;
    private ProviderSettingsService $providerSettings;
    private LoggerInterface $logger;
    private SearchSettings $searchSettings;
    private InstructionsService $instructions;

    public function __construct(
        string $appName,
        IRequest $request,
        AppSettings $config,
        ?string $userId,
        LLMProviderFactory $providerFactory,
        CredentialService $credentials,
        NativeMcpService $nativeMcp,
        ProviderSettingsService $providerSettings,
        LoggerInterface $logger,
        SearchSettings $searchSettings,
        InstructionsService $instructions
    ) {
        parent::__construct($appName, $request);
        $this->config = $config;
        $this->logger = $logger;
        $this->userId = $userId;
        $this->providerFactory = $providerFactory;
        $this->credentials = $credentials;
        $this->nativeMcp = $nativeMcp;
        $this->providerSettings = $providerSettings;
        $this->searchSettings = $searchSettings;
        $this->instructions = $instructions;
    }

    /** Config key holding a user's preferred model for a provider. */
    private function userModelKey(string $providerId): string {
        return $providerId === 'anthropic' ? 'user_model' : 'user_model_' . $providerId;
    }

    /**
     * Every provider is blocked for this user.
     *
     * Fails closed with a message the UI can show verbatim, rather than
     * describing a provider the admin has denied.
     *
     * @return JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     */
    private function noProviderAvailable(): JSONResponse {
        return $this->clientError(
            Http::STATUS_FORBIDDEN,
            NoPermittedProviderException::USER_MESSAGE,
        );
    }

    /**
     * Get current user settings and available Claude models
     *
     * 200: User settings and available models
     * 403: No provider is permitted for this user
     *
     * @return JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_OK, array{provider: string, userProvider: string, providers: list<array{id: string, label: string, configured: bool, hasUserKey: bool, userModel: string, availableModels: list<string>}>, hasUserKey: bool, userModel: string, availableModels: list<string>, defaultSystemPrompt: string, instanceInstructions: string, maxPromptLength: int, defaultVerbose: bool, taskSuccessNotifications: bool, taskFailureNotifications: bool, nativeMcpUserOverride: string, nativeMcpAdminDefault: bool, nativeMcpEffective: bool}, array{}>
     *
     * @NoAdminRequired
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function get(): JSONResponse {
        try {
            $activeProviderId = $this->providerFactory->getActiveProviderId($this->userId);
        } catch (NoPermittedProviderException $e) {
            return $this->noProviderAvailable();
        }
        $userProvider     = $this->config->getUserValue($this->requireUserId(), $this->appName, 'user_provider', '');

        // Per-provider metadata: label, whether a personal key exists, the user's
        // preferred model, and the available model list (cached live listing,
        // with the static registry as fallback).
        // Only providers this user is permitted to use — the picker must not
        // offer one the server would then refuse.
        $providers = [];
        /** @var array<string, list<string>> $models model lists, keyed by provider id, reused below */
        $models = [];
        foreach ($this->providerFactory->getProviderIdsForUser($this->userId) as $id) {
            $provider = $this->providerFactory->getProviderById($id);
            $models[$id] = $this->providerSettings->listModels($provider, $this->userId);
            $providers[] = [
                'id'              => $id,
                'label'          => $provider->getLabel(),
                'configured'     => $provider->isConfigured($this->userId),
                'hasUserKey'     => $this->credentials->hasApiKey($this->userId, $id),
                'userModel'      => $this->config->getUserValue($this->requireUserId(), $this->appName, $this->userModelKey($id), ''),
                'availableModels' => $models[$id],
            ];
        }

        // Backward-compatible flat fields reflect the active provider.
        $active = $this->providerFactory->getProviderById($activeProviderId);
        $hasUserKey      = $this->credentials->hasApiKey($this->userId, $activeProviderId);
        $userModel       = $this->config->getUserValue($this->requireUserId(), $this->appName, $this->userModelKey($activeProviderId), '');
        // The loop above already resolved every permitted provider's list; the
        // active one is always among them, so reuse it rather than paying for a
        // second lookup.
        $availableModels = $models[$activeProviderId] ?? $this->providerSettings->listModels($active, $this->userId);

        $defaultSystemPrompt = $this->config->getUserValue($this->requireUserId(), $this->appName, 'default_system_prompt', '');
        $defaultVerbose = $this->config->getUserValue($this->requireUserId(), $this->appName, 'default_verbose', '0') === '1';

        // Notifications for tasks other apps scheduled. Success is opt-in;
        // failure defaults on because it points at AIquila's own configuration.
        $taskSuccessNotifications = $this->config->getUserValue($this->requireUserId(), $this->appName, 'task_success_notifications', '0') === '1';
        $taskFailureNotifications = $this->config->getUserValue($this->requireUserId(), $this->appName, 'task_failure_notifications', '1') === '1';
        // Runs the user started from Files: on by default, since nothing else
        // tells them that a run they may have waited a day for has ended.
        $batchRunNotifications = $this->config->getUserValue($this->requireUserId(), $this->appName, BatchRunNotifications::SETTING, '1') === '1';

        // Native MCP connector toggle. User value is '1', '0', or '' (inherit admin).
        $userNativeMcp = $this->config->getUserValue($this->requireUserId(), $this->appName, 'native_mcp_enabled', '');
        $adminNativeMcp = $this->config->getAppValue($this->appName, 'native_mcp_enabled', '0') === '1';

        return new JSONResponse([
            'provider'            => $activeProviderId,
            'userProvider'        => $userProvider,
            'providers'           => $providers,
            'hasUserKey'          => $hasUserKey,
            'userModel'           => $userModel,
            'availableModels'     => $availableModels,
            'defaultSystemPrompt' => $defaultSystemPrompt,
            // Shown read-only above the user's own instructions, so they know
            // what is already in front of every chat.
            'instanceInstructions' => $this->instructions->instanceLayer(InstructionsService::SCOPE_CHAT) ?? '',
            'maxPromptLength'     => InstructionsService::MAX_LENGTH,
            'defaultVerbose'      => $defaultVerbose,
            'taskSuccessNotifications' => $taskSuccessNotifications,
            'taskFailureNotifications' => $taskFailureNotifications,
            'batchRunNotifications' => $batchRunNotifications,
            'nativeMcpUserOverride' => $userNativeMcp,         // '', '1', or '0'
            'nativeMcpAdminDefault' => $adminNativeMcp,
            'nativeMcpEffective'    => $this->nativeMcp->isEnabledForUser($this->userId),
        ]);
    }

    /**
     * Save user-level API key
     *
     * @param string $api_key Personal API key for the scoped provider (leave empty to clear)
     * @param string|null $model Preferred model ID for the scoped provider ('' clears the override, null keeps it unchanged)
     * @param string|null $provider Active provider override ('' clears, e.g. 'anthropic'/'mistral', null keeps unchanged). Also scopes api_key/model in this call.
     * @param string|null $default_system_prompt Default instructions added to every chat after the instance instructions ('' clears, null keeps unchanged)
     * @param string|null $default_verbose Enable verbose mode by default ('1' or null to keep unchanged)
     * @param string|null $task_success_notifications Notify when an AI task completes ('1'/'0', null to keep unchanged)
     * @param string|null $task_failure_notifications Notify when an AI task fails ('1'/'0', null to keep unchanged)
     * @param string|null $native_mcp_enabled User override for native-MCP ('1' opt in, '0' opt out, '' clears override, null keeps unchanged)
     * @param string|null $batch_run_notifications Notify when a run started from Files ends ('1'/'0', null to keep unchanged)
     *
     * 200: Settings saved successfully
     * 400: Unknown provider, or the default instructions are too long
     * 403: The provider is not permitted for this user
     *
     * @return JSONResponse<Http::STATUS_OK, array{status: string}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{error: string, errorId: string}, array{}>
     *
     * @NoAdminRequired
     */
    #[NoAdminRequired]
    #[OpenAPI]
    public function save(
        ?string $api_key = null,
        ?string $model = null,
        ?string $provider = null,
        ?string $default_system_prompt = null,
        ?string $default_verbose = null,
        ?string $task_success_notifications = null,
        ?string $task_failure_notifications = null,
        ?string $native_mcp_enabled = null,
        ?string $batch_run_notifications = null
    ): JSONResponse {
        // Validate before anything is written, so a rejected call changes nothing.
        $tooLong = InstructionsService::tooLong($default_system_prompt, InstructionsService::MAX_LENGTH, 'Default instructions');
        if ($tooLong !== null) {
            return $this->clientError(Http::STATUS_BAD_REQUEST, $tooLong);
        }

        // Provider override: '' clears (inherit admin default), non-empty sets it.
        // A named provider must be one the user is actually permitted to use —
        // this endpoint also scopes the API key and model below, so an
        // unvalidated id would let a blocked provider be configured and selected.
        if ($provider !== null && $provider !== '') {
            if (!$this->providerFactory->isKnownProviderId($provider)) {
                return $this->clientError(Http::STATUS_BAD_REQUEST, 'Unknown provider: ' . $provider);
            }
            if (!$this->providerFactory->isAllowedForUser($provider, $this->userId)) {
                return $this->clientError(
                    Http::STATUS_FORBIDDEN,
                    'You are not permitted to use this provider.',
                );
            }
        }

        if ($provider !== null) {
            if ($provider === '') {
                $this->config->deleteUserValue($this->requireUserId(), $this->appName, 'user_provider');
            } else {
                $this->config->setUserValue($this->requireUserId(), $this->appName, 'user_provider', $provider);
            }
        }

        // api_key and model are scoped to the provider being edited (the one named
        // in this call, falling back to the now-active provider).
        try {
            $scopeProvider = ($provider !== null && $provider !== '')
                ? $provider
                : $this->providerFactory->getActiveProviderId($this->userId);
        } catch (NoPermittedProviderException $e) {
            return $this->noProviderAvailable();
        }

        // null = leave the key untouched (e.g. when only switching provider/model);
        // '' = explicitly clear; non-empty = set.
        if ($api_key !== null) {
            if ($api_key !== '') {
                $this->credentials->setApiKey($this->userId, $api_key, $scopeProvider);
            } else {
                $this->credentials->deleteApiKey($this->userId, $scopeProvider);
            }
        }

        // null leaves the preference alone. It used to default to '', so any
        // caller that saved an unrelated setting silently wiped the user's
        // model choice — which the split settings pages hit constantly.
        if ($model !== null) {
            $modelKey = $this->userModelKey($scopeProvider);
            if ($model !== '') {
                $this->config->setUserValue($this->requireUserId(), $this->appName, $modelKey, $model);
            } else {
                $this->config->deleteUserValue($this->requireUserId(), $this->appName, $modelKey);
            }
        }

        if ($default_system_prompt !== null) {
            if (trim($default_system_prompt) !== '') {
                $this->config->setUserValue($this->requireUserId(), $this->appName, 'default_system_prompt', $default_system_prompt);
            } else {
                $this->config->deleteUserValue($this->requireUserId(), $this->appName, 'default_system_prompt');
            }
        }

        if ($default_verbose !== null) {
            $this->config->setUserValue($this->requireUserId(), $this->appName, 'default_verbose', $default_verbose === '1' ? '1' : '0');
        }

        if ($task_success_notifications !== null) {
            $this->config->setUserValue($this->requireUserId(), $this->appName, 'task_success_notifications', $task_success_notifications === '1' ? '1' : '0');
        }

        if ($task_failure_notifications !== null) {
            $this->config->setUserValue($this->requireUserId(), $this->appName, 'task_failure_notifications', $task_failure_notifications === '1' ? '1' : '0');
        }

        if ($batch_run_notifications !== null) {
            $this->config->setUserValue($this->requireUserId(), $this->appName, BatchRunNotifications::SETTING, $batch_run_notifications === '1' ? '1' : '0');
        }

        if ($native_mcp_enabled !== null) {
            // '' clears the override (inherit admin); '1' / '0' explicitly opt in/out.
            if ($native_mcp_enabled === '') {
                $this->config->deleteUserValue($this->requireUserId(), $this->appName, 'native_mcp_enabled');
            } else {
                $this->config->setUserValue($this->requireUserId(), $this->appName, 'native_mcp_enabled', $native_mcp_enabled === '1' ? '1' : '0');
            }
        }

        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * Save admin-level API key
     *
     * Provider-specific settings (model, tokens, timeout, keys) go through
     * ProviderSettingsController instead — they mean different things per
     * provider, so they live on the provider's own schema.
     *
     * @param string $api_key API key for the instance, scoped to $provider (default 'anthropic')
     * @param string|null $provider Instance default provider ('anthropic'/'mistral', null keeps unchanged). Also scopes api_key in this call.
     * @param string|null $native_mcp_enabled Instance default for native-MCP ('1' enabled, '0' disabled, null keeps unchanged)
     * @param string|null $native_mcp_extra_url Optional extra MCP server URL (trimmed; null keeps unchanged)
     * @param string|null $native_mcp_extra_token Bearer token for the extra MCP server ('' clears, null keeps unchanged)
     * @param string|null $mistral_connector_ids Comma/space-separated Mistral connector IDs for the native-MCP path (trimmed; null keeps unchanged)
     * @param string|null $search_enabled Expose AIquila conversations to unified search ('1' enabled, '0' disabled, null keeps unchanged)
     * @param string|null $auto_cache Top-level automatic prompt caching ('1' enabled, '0' disabled, null keeps unchanged)
     * @param string|null $files_api Upload attachments to the Anthropic Files API ('1' enabled, '0' disabled, null keeps unchanged)
     * @param string|null $server_fallback Retry a request Claude's safety classifiers decline on Anthropic's recommended fallback model ('1' enabled, '0' disabled, null keeps unchanged)
     *
     * 200: Admin settings saved successfully
     *
     * @return JSONResponse<Http::STATUS_OK, array{status: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function saveAdmin(
        string $api_key = '',
        ?string $provider = null,
        ?string $native_mcp_enabled = null,
        ?string $native_mcp_extra_url = null,
        ?string $native_mcp_extra_token = null,
        ?string $mistral_connector_ids = null,
        ?string $search_enabled = null,
        ?string $auto_cache = null,
        ?string $files_api = null,
        ?string $server_fallback = null
    ): JSONResponse {
        if ($provider !== null && $provider !== '') {
            $this->config->setAppValue($this->appName, 'provider', $provider);
        }

        if (!empty($api_key)) {
            $scopeProvider = ($provider !== null && $provider !== '') ? $provider : 'anthropic';
            $this->credentials->setApiKey(null, $api_key, $scopeProvider);
        }

        if ($native_mcp_enabled !== null) {
            $this->config->setAppValue($this->appName, 'native_mcp_enabled', $native_mcp_enabled === '1' ? '1' : '0');
        }
        if ($native_mcp_extra_url !== null) {
            $this->config->setAppValue($this->appName, 'native_mcp_extra_url', trim($native_mcp_extra_url));
        }
        if ($native_mcp_extra_token !== null) {
            // Store via credential manager so it's encrypted at rest like the API key.
            if ($native_mcp_extra_token === '') {
                $this->credentials->deleteNativeMcpExtraToken();
            } else {
                $this->credentials->setNativeMcpExtraToken($native_mcp_extra_token);
            }
        }
        if ($mistral_connector_ids !== null) {
            $this->config->setAppValue($this->appName, 'mistral_connector_ids', trim($mistral_connector_ids));
        }
        if ($search_enabled !== null) {
            $this->searchSettings->setEnabled($search_enabled === '1');
        }
        if ($auto_cache !== null) {
            $this->config->setAppValue($this->appName, 'auto_cache', $auto_cache === '1' ? '1' : '0');
        }
        if ($files_api !== null) {
            $this->config->setAppValue($this->appName, 'files_api', $files_api === '1' ? '1' : '0');
        }
        if ($server_fallback !== null) {
            $this->config->setAppValue($this->appName, 'server_fallback', $server_fallback === '1' ? '1' : '0');
        }

        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * Get admin native-MCP config + per-server reachability snapshot
     *
     * 200: Admin native MCP settings
     *
     * @return JSONResponse<Http::STATUS_OK, array{enabled: bool, extraUrl: string, hasExtraToken: bool, mistralConnectorIds: string, servers: list<array{id: int|null, name: string, url: string, scheme_ok: bool, http_status: int|null, reachable: bool, message: string}>}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function nativeMcpStatus(): JSONResponse {
        $enabled = $this->config->getAppValue($this->appName, 'native_mcp_enabled', '0') === '1';
        $extraUrl = $this->config->getAppValue($this->appName, 'native_mcp_extra_url', '');
        $hasExtraToken = $this->credentials->hasNativeMcpExtraToken();
        $mistralConnectorIds = $this->config->getAppValue($this->appName, 'mistral_connector_ids', '');

        $servers = $this->nativeMcp->probeAll();

        return new JSONResponse([
            'enabled' => $enabled,
            'extraUrl' => $extraUrl,
            'hasExtraToken' => $hasExtraToken,
            'mistralConnectorIds' => $mistralConnectorIds,
            'servers' => $servers,
        ]);
    }

}
