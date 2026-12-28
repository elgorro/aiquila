<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Controller;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheck;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\McpClientService;
use OCA\AIquila\Service\McpServerState;
use OCA\AIquila\Service\McpSignInException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

class McpServerController extends Controller {
    use ErrorResponseTrait;
    private McpServerMapper $mapper;
    private McpClientService $mcpClient;
    private CredentialService $credentials;
    private LoggerInterface $logger;
    private IURLGenerator $urlGenerator;

    public function __construct(
        string $appName,
        IRequest $request,
        McpServerMapper $mapper,
        McpClientService $mcpClient,
        CredentialService $credentials,
        LoggerInterface $logger,
        IURLGenerator $urlGenerator,
        private readonly McpServerCheckMapper $checks,
    ) {
        parent::__construct($appName, $request);
        $this->mapper = $mapper;
        $this->mcpClient = $mcpClient;
        $this->credentials = $credentials;
        $this->logger = $logger;
        $this->urlGenerator = $urlGenerator;
    }

    /**
     * List all configured MCP servers
     *
     * 200: List of MCP servers with masked auth tokens
     *
     * @return JSONResponse<Http::STATUS_OK, list<array{id: int, display_name: string, url: string, auth_type: string, is_enabled: bool, last_status: string|null, last_error: string|null, tool_count: int|null, last_connected_at: int|null, status_since: int|null, last_checked_at: int|null}>, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function index(): JSONResponse {
        $servers = $this->mapper->findAll();
        $checks = $this->checks->findAllByServer();
        $result = array_map(fn(McpServer $s) => $this->serializeServer($s, $checks[$s->getId()] ?? null), $servers);
        return new JSONResponse($result);
    }

    /**
     * Add a new MCP server
     *
     * @param string $displayName Human-readable server name
     * @param string $url MCP server endpoint URL
     * @param string $authType Authentication type (none, bearer or oauth2)
     * @param string $authToken Bearer token for authentication
     * @param string $registrationToken RFC 7591 initial access token for gated OAuth client registration
     * @param string $staticClientId Client ID registered with the authorization server beforehand; used instead of dynamic registration
     * @param string $staticClientSecret Secret of that client, for a confidential client
     *
     * 200: Created MCP server
     * 400: Validation error
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, display_name: string, url: string, auth_type: string, is_enabled: bool}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function create(
        string $displayName = '',
        string $url = '',
        string $authType = 'none',
        string $authToken = '',
        string $registrationToken = '',
        string $staticClientId = '',
        string $staticClientSecret = ''
    ): JSONResponse {
        if (empty($displayName) || empty($url)) {
            return $this->clientError(400, 'Display name and URL are required');
        }

        if (!in_array($authType, ['none', 'bearer', 'oauth2'], true)) {
            return $this->clientError(400, 'Invalid auth type. Must be "none", "bearer", or "oauth2"');
        }

        $now = time();
        $server = new McpServer();
        $server->setDisplayName($displayName);
        $server->setUrl($url);
        $server->setAuthType($authType);
        $server->setAuthToken($authType === 'bearer' ? $this->credentials->encryptToken($authToken) : null);
        $server->setOauthRegistrationToken(
            $authType === 'oauth2' && $registrationToken !== ''
                ? $this->credentials->encryptToken($registrationToken)
                : null
        );
        $staticClientId = trim($staticClientId);
        if ($authType === 'oauth2' && $staticClientId !== '') {
            $server->setOauthStaticClientId($staticClientId);
            $server->setOauthStaticClientSecret(
                $staticClientSecret !== '' ? $this->credentials->encryptToken($staticClientSecret) : null
            );
        }
        $server->setIsEnabled(true);
        $server->setCreatedAt($now);
        $server->setUpdatedAt($now);

        $server = $this->mapper->insert($server);
        return new JSONResponse($this->serializeServer($server));
    }

    /**
     * Update an existing MCP server
     *
     * @param int $id Server ID
     * @param string $displayName Updated server name
     * @param string $url Updated endpoint URL
     * @param string $authType Updated auth type (none, bearer or oauth2)
     * @param string $authToken Updated bearer token
     * @param string|null $registrationToken Updated registration token; null leaves it unchanged, an empty string clears it
     * @param string|null $staticClientId Updated pre-registered client ID; null leaves it unchanged, an empty string clears it
     * @param string|null $staticClientSecret Updated secret of the pre-registered client; null leaves it unchanged, an empty string clears it
     * @param bool $isEnabled Whether the server is enabled
     *
     * 200: Updated MCP server
     * 404: Server not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{id: int, display_name: string, url: string, auth_type: string, is_enabled: bool}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function update(
        int $id,
        string $displayName = '',
        string $url = '',
        string $authType = '',
        string $authToken = '',
        ?string $registrationToken = null,
        ?string $staticClientId = null,
        ?string $staticClientSecret = null,
        ?bool $isEnabled = null
    ): JSONResponse {
        try {
            $server = $this->mapper->findById($id);
        } catch (\Throwable $e) {
            return $this->clientError(404, 'Server not found');
        }

        // The grant as it stands, for revoking it at its own authorization
        // server once a change below drops it.
        $before = clone $server;
        $grantDropped = false;

        if (!empty($displayName)) {
            $server->setDisplayName($displayName);
        }
        if (!empty($url) && $url !== $server->getUrl()) {
            $server->setUrl($url);
            // Rediscover the authorization server on the next flow. A client
            // bound to a different issuer is then not reused.
            $server->setOauthMetadata(null);
            $server->setOauthResourceMetadata(null);
            $server->setOauthScope(null);
            // A token's audience is the resource it was requested for (RFC
            // 8707 §2), and MCP clients MUST NOT send a token to a server it
            // was not issued for. A new URL is a new resource: drop the grant
            // and sign in again.
            McpClientService::clearOAuthGrant($server);
            $grantDropped = true;
        }
        if (!empty($authType) && in_array($authType, ['none', 'bearer', 'oauth2'], true)) {
            $oldAuthType = $server->getAuthType();
            $server->setAuthType($authType);
            if ($authType === 'none') {
                $server->setAuthToken(null);
            }
            // Clear OAuth fields when switching away from oauth2
            if ($oldAuthType === 'oauth2' && $authType !== 'oauth2') {
                $this->mcpClient->clearOAuthFields($server);
                $grantDropped = true;
            }
            // Clear bearer token when switching to oauth2
            if ($authType === 'oauth2') {
                $server->setAuthToken(null);
            }
        }
        if (!empty($authToken) && $server->getAuthType() === 'bearer') {
            $server->setAuthToken($this->credentials->encryptToken($authToken));
        }
        // Unlike the other fields, null (not '') means "unchanged" here, so an
        // admin can also clear a stored registration token by submitting ''.
        if ($registrationToken !== null) {
            $stored = $this->credentials->decryptToken($server->getOauthRegistrationToken()) ?? '';
            if ($stored !== $registrationToken) {
                $server->setOauthRegistrationToken(
                    $registrationToken === '' ? null : $this->credentials->encryptToken($registrationToken)
                );
                // The existing client_id was registered under the old token (or
                // under none): drop it plus the tokens it earned so the next
                // Authorize re-registers against the gated endpoint.
                McpClientService::clearOAuthGrant($server);
                $grantDropped = true;
            }
        }
        if ($server->getAuthType() === 'oauth2'
            && $this->applyStaticClient($server, $staticClientId, $staticClientSecret)) {
            $grantDropped = true;
        }
        if ($isEnabled !== null) {
            $server->setIsEnabled($isEnabled);
        }
        if ($grantDropped
            || $server->getAuthType() !== $before->getAuthType()
            || $server->getAuthToken() !== $before->getAuthToken()
            || $server->getIsEnabled() !== $before->getIsEnabled()) {
            McpServerState::reset($server);
            $this->checks->forget($id);
        }
        $server->setUpdatedAt(time());

        if ($grantDropped && $this->holdsGrant($before)) {
            $this->mcpClient->revokeOAuthTokens($before);
        }

        $this->mapper->update($server);
        return new JSONResponse($this->serializeServer($server, $this->checks->findByServer($id)));
    }

    /**
     * Delete an MCP server
     *
     * @param int $id Server ID
     *
     * 200: Server deleted
     * 404: Server not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{status: string}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function destroy(int $id): JSONResponse {
        try {
            $server = $this->mapper->findById($id);
        } catch (\Throwable $e) {
            return $this->clientError(404, 'Server not found');
        }

        // Best effort: a failed revocation is logged and the delete proceeds.
        if ($this->holdsGrant($server)) {
            $this->mcpClient->revokeOAuthTokens($server);
        }
        $this->mapper->delete($server);
        $this->checks->forget($id);
        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * Test connection to an MCP server
     *
     * @param int $id Server ID
     *
     * 200: Test result with success status and tool count
     * 404: Server not found
     *
     * @return JSONResponse<Http::STATUS_OK, array{success: bool, message: string, tool_count: int}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function test(int $id): JSONResponse {
        try {
            $server = $this->mapper->findById($id);
        } catch (\Throwable $e) {
            return $this->clientError(404, 'Server not found');
        }

        $result = $this->mcpClient->testConnection($server);
        return new JSONResponse($result);
    }

    /**
     * List tools from a specific MCP server
     *
     * @param int $id Server ID
     *
     * 200: List of tools from the server
     * 404: Server not found
     * 500: Listing the tools failed
     *
     * @return JSONResponse<Http::STATUS_OK, list<array{name: string, description: string}>, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function tools(int $id): JSONResponse {
        try {
            $server = $this->mapper->findById($id);
        } catch (\Throwable $e) {
            return $this->clientError(404, 'Server not found');
        }

        try {
            $tools = $this->mcpClient->listTools($server);
            return new JSONResponse($tools);
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 500, 'Failed to list tools on the MCP server', 'McpServerController::listTools');
        }
    }

    /**
     * Initiate the OAuth 2.1 PKCE flow for an MCP server
     *
     * @param int $id Server ID
     *
     * 200: Authorize URL to send the browser to
     * 404: Server not found
     * 500: Starting the authorization flow failed
     *
     * @return JSONResponse<Http::STATUS_OK, array{authorize_url: string}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function authorize(int $id): JSONResponse {
        try {
            $server = $this->mapper->findById($id);
        } catch (\Throwable $e) {
            return $this->clientError(404, 'Server not found');
        }

        try {
            $authorizeUrl = $this->mcpClient->initiateOAuth($server);
            return new JSONResponse(['authorize_url' => $authorizeUrl]);
        } catch (\Throwable $e) {
            $message = $e instanceof McpSignInException ? $e->publicMessage : 'Could not start the OAuth flow';
            return $this->errorResponse($e, 500, $message, 'McpServerController::initiateOAuth');
        }
    }

    /**
     * OAuth callback endpoint — receives the authorization code
     * and returns the browser to the settings page
     *
     * The redirect URI registered by dynamic client registration.
     *
     * @param int $id Server ID
     * @param string $code Authorization code from the OAuth provider
     * @param string $state CSRF state parameter
     * @param string|null $iss Issuer of the authorization response (RFC 9207), null when absent
     * @param string $error Error code of an error response (RFC 6749 §4.1.2.1)
     */
    #[NoCSRFRequired]
    // Browser-redirect target carrying attacker-influenced code/state, so it is
    // the most exposed endpoint in the app. Limit by IP and throttle guessing.
    #[AnonRateLimit(limit: 10, period: 60)]
    #[BruteForceProtection(action: 'aiquilaMcpOauthCallback')]
    #[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
    public function oauthCallback(int $id, string $code = '', string $state = '', ?string $iss = null, string $error = ''): RedirectResponse {
        return $this->finishOAuth(fn() => $this->mapper->findById($id), $code, $state, $iss, $error);
    }

    /**
     * OAuth callback endpoint shared by all servers
     *
     * The redirect URI of a pre-registered client and of the client metadata
     * document. The server is the one whose flow is waiting for `state`.
     *
     * @param string $code Authorization code from the OAuth provider
     * @param string $state CSRF state parameter
     * @param string|null $iss Issuer of the authorization response (RFC 9207), null when absent
     * @param string $error Error code of an error response (RFC 6749 §4.1.2.1)
     */
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 10, period: 60)]
    #[BruteForceProtection(action: 'aiquilaMcpOauthCallback')]
    #[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
    public function oauthCallbackShared(string $code = '', string $state = '', ?string $iss = null, string $error = ''): RedirectResponse {
        return $this->finishOAuth(function () use ($state) {
            if ($state === '') {
                throw new \RuntimeException('OAuth callback without state');
            }
            return $this->mapper->findByOauthState($state);
        }, $code, $state, $iss, $error);
    }

    /**
     * Client ID Metadata Document of this instance's MCP client
     *
     * Its URL is the client_id AIquila presents to authorization servers that
     * support Client ID Metadata Documents; they fetch it to learn the client's
     * name and redirect URI.
     *
     * 200: Client metadata (draft-ietf-oauth-client-id-metadata-document)
     *
     * @return JSONResponse<Http::STATUS_OK, array{client_id: string, client_name: string, client_uri: string, redirect_uris: list<string>, grant_types: list<string>, response_types: list<string>, token_endpoint_auth_method: string, token_endpoint_auth_methods_supported: list<string>}, array{}>
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[OpenAPI]
    public function clientMetadata(): JSONResponse {
        /** @var array{client_id: string, client_name: string, client_uri: string, redirect_uris: list<string>, grant_types: list<string>, response_types: list<string>, token_endpoint_auth_method: string, token_endpoint_auth_methods_supported: list<string>} $document */
        $document = $this->mcpClient->getClientMetadataDocument();
        $response = new JSONResponse($document);
        // Authorization servers cache it per HTTP caching (draft §6.2).
        $response->addHeader('Cache-Control', 'public, max-age=3600');
        return $response;
    }

    /**
     * @param callable(): McpServer $findServer
     */
    private function finishOAuth(callable $findServer, string $code, string $state, ?string $iss, string $error): RedirectResponse {
        try {
            $server = $findServer();
            $this->mcpClient->completeOAuth($server, $code, $state, $iss, $error);
            return $this->settingsRedirect(['mcpOauth' => 'ok']);
        } catch (\Throwable $e) {
            // The admin sees only a correlation id: Guzzle/cURL failures embed
            // request URLs, CA bundle paths and config paths, and `error` is
            // the other site's text. The detail stays in the log.
            $errorId = $this->newErrorId();
            $this->logger->error(
                'McpServerController::oauthCallback failed [' . $errorId . ']',
                ['exception' => $e, 'errorId' => $errorId],
            );
            $response = $this->settingsRedirect(['mcpOauth' => 'failed', 'mcpOauthRef' => $errorId]);
            // BruteForceProtection only counts an attempt when the response is
            // throttled, so a failed exchange must mark itself explicitly. A wrong
            // or replayed state lands here, which is what makes guessing expensive.
            $response->throttle(['action' => 'aiquilaMcpOauthCallback']);
            return $response;
        }
    }

    /**
     * Back to the MCP servers tab, which shows the result and drops the
     * parameters again (McpServerList.vue).
     *
     * @param array<string, string> $result
     */
    private function settingsRedirect(array $result): RedirectResponse {
        $url = $this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'aiquila'] + $result);
        return new RedirectResponse($url . '#mcp');
    }

    /**
     * Apply a change to the pre-registered client. null leaves a value
     * unchanged, '' clears it. A different client invalidates the active
     * client and the tokens issued to it.
     *
     * @return bool Whether the grant was dropped
     */
    private function applyStaticClient(McpServer $server, ?string $clientId, ?string $secret): bool {
        $changed = false;
        if ($clientId !== null) {
            $clientId = trim($clientId);
            if (($server->getOauthStaticClientId() ?? '') !== $clientId) {
                $server->setOauthStaticClientId($clientId === '' ? null : $clientId);
                $changed = true;
            }
            if ($clientId === '' && $server->getOauthStaticClientSecret() !== null) {
                $server->setOauthStaticClientSecret(null);
            }
        }
        if ($secret !== null && $server->getOauthStaticClientId() !== null) {
            $stored = $this->credentials->decryptToken($server->getOauthStaticClientSecret()) ?? '';
            if ($stored !== $secret) {
                $server->setOauthStaticClientSecret($secret === '' ? null : $this->credentials->encryptToken($secret));
                $changed = true;
            }
        }
        if ($changed) {
            McpClientService::clearOAuthGrant($server);
        }
        return $changed;
    }

    /** Whether an OAuth server holds tokens that could be revoked. */
    private function holdsGrant(McpServer $server): bool {
        return $server->getAuthType() === 'oauth2'
            && ($server->getOauthRefreshToken() !== null || $server->getOauthAccessToken() !== null);
    }

    /**
     * Serialize an McpServer entity for API response, masking the auth token.
     */
    private function serializeServer(McpServer $server, ?McpServerCheck $check = null): array {
        $token = $server->getAuthToken();
        $maskedToken = $token ? '****' : null;

        // Determine OAuth status
        $oauthStatus = null;
        if ($server->getAuthType() === 'oauth2') {
            if ($server->getOauthAccessToken()) {
                $oauthStatus = $this->mcpClient->isTokenExpired($server) ? 'expired' : 'authenticated';
            } else {
                $oauthStatus = 'not_authenticated';
            }
        }

        return [
            'id' => $server->getId(),
            'display_name' => $server->getDisplayName(),
            'url' => $server->getUrl(),
            'auth_type' => $server->getAuthType(),
            'auth_token_masked' => $maskedToken,
            'registration_token_masked' => $server->getOauthRegistrationToken() ? '****' : null,
            'static_client_id' => $server->getOauthStaticClientId(),
            'static_client_secret_masked' => $server->getOauthStaticClientSecret() ? '****' : null,
            'oauth_client_type' => $this->oauthClientType($server),
            // The redirect URI to register for a pre-registered client.
            'oauth_redirect_uri' => $server->getAuthType() === 'oauth2' ? $this->mcpClient->getSharedCallbackUrl() : null,
            'is_enabled' => $server->getIsEnabled(),
            'last_status' => $server->getLastStatus(),
            'last_error' => $server->getLastError(),
            'tool_count' => $server->getToolCount(),
            'last_connected_at' => $server->getLastConnectedAt(),
            'status_since' => $check?->getStatusSince(),
            'last_checked_at' => $check?->getLastCheckedAt(),
            'created_at' => $server->getCreatedAt(),
            'updated_at' => $server->getUpdatedAt(),
            'oauth_status' => $oauthStatus,
        ];
    }

    /**
     * How the active OAuth client was obtained: `static` (pre-registered),
     * `cimd` (client metadata document) or `dcr` (dynamic registration).
     */
    private function oauthClientType(McpServer $server): ?string {
        $clientId = $server->getOauthClientId();
        if ($server->getAuthType() !== 'oauth2' || $clientId === null || $clientId === '') {
            return null;
        }
        if ($clientId === $server->getOauthStaticClientId()) {
            return 'static';
        }
        return $clientId === $this->mcpClient->getClientMetadataUrl() ? 'cimd' : 'dcr';
    }
}
