<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class McpClientService {
    private McpServerMapper $mapper;
    private LoggerInterface $logger;
    private CredentialService $credentials;
    private IURLGenerator $urlGenerator;
    private HttpClientInterface $httpClient;
    private ILockingProvider $locking;
    private IAppManager $appManager;
    private McpEndpointGuard $endpointGuard;

    /**
     * The modern revision this client speaks (MCP 2026-07-28, Lifecycle ›
     * Backward Compatibility: "modern" is 2026-07-28 and later). It has no
     * handshake and no session: every request carries its version in
     * `_meta`, and `server/discover` tells a modern server from a legacy one.
     */
    public const MODERN_PROTOCOL_VERSION = '2026-07-28';
    /**
     * Legacy (handshake) revisions this client implements, newest first. The
     * first is offered in `initialize` (MCP lifecycle, "Version Negotiation":
     * the latest the client supports). 2025-11-25 is not listed: it lets a
     * server close an SSE stream mid-request and expects the client to
     * resume it with `Last-Event-ID`, which this client does not do.
     */
    private const SUPPORTED_PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26'];
    /** The revision a server assumes when the header is missing. */
    private const LEGACY_PROTOCOL_VERSION = '2025-03-26';
    /** MCP 2026-07-28 error codes (Overview › Error Codes). */
    private const ERROR_HEADER_MISMATCH = -32020;
    private const ERROR_UNSUPPORTED_PROTOCOL_VERSION = -32022;
    /** Methods that may answer `resultType: "input_required"` (MRTR). */
    private const INPUT_REQUIRED_METHODS = ['tools/call', 'prompts/get', 'resources/read'];
    /** Retries of an `input_required` result that asks for no input, only for its `requestState` back. */
    private const MAX_INPUT_REQUIRED_RETRIES = 3;
    public const ERA_MODERN = 'modern';
    public const ERA_LEGACY = 'legacy';
    private const CLIENT_NAME = 'aiquila-nextcloud';

    /** Per-server callback, registered by dynamic client registration. */
    public const CALLBACK_ROUTE = 'aiquila.mcp_server.oauthCallback';
    /** One callback for every server, for clients whose redirect URIs are fixed up front. */
    public const SHARED_CALLBACK_ROUTE = 'aiquila.mcp_server.oauthCallbackShared';
    /** The Client ID Metadata Document this instance publishes. */
    public const CLIENT_METADATA_ROUTE = 'aiquila.mcp_server.clientMetadata';

    /** @var array<int, string> Session IDs keyed by server ID */
    private array $sessions = [];

    /** @var array<int, bool> Track which servers have been initialized */
    private array $initialized = [];

    /** @var array<int, string> Protocol version in use, keyed by server ID */
    private array $protocolVersions = [];

    /**
     * @var array<int, string> ERA_MODERN or ERA_LEGACY keyed by server ID,
     *                         once server/discover has told them apart
     */
    private array $eras = [];

    public function __construct(
        McpServerMapper $mapper,
        LoggerInterface $logger,
        CredentialService $credentials,
        IURLGenerator $urlGenerator,
        ILockingProvider $locking,
        IAppManager $appManager,
        McpEndpointGuard $endpointGuard,
        private readonly McpServerCheckMapper $checks,
    ) {
        $this->mapper = $mapper;
        $this->logger = $logger;
        $this->credentials = $credentials;
        $this->urlGenerator = $urlGenerator;
        $this->locking = $locking;
        $this->appManager = $appManager;
        $this->endpointGuard = $endpointGuard;
        $this->httpClient = HttpClient::create(['timeout' => 30]);
    }

    /**
     * Assemble a JSON-RPC 2.0 request body.
     *
     * `params` is optional in JSON-RPC and MUST be an object when present. An
     * empty PHP array encodes to `[]`, not `{}`, which the MCP SDK's schema
     * rejects with -32700 "Invalid JSON-RPC message" — so the key is omitted
     * entirely for parameterless methods such as `tools/list`.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function buildRequestBody(string $method, array $params, int $id): array {
        $body = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
        ];
        if ($params !== []) {
            $body['params'] = $params;
        }
        return $body;
    }

    /**
     * Build the HTTP headers shared by every POST to an MCP server: content
     * negotiation, auth (refreshing an expired OAuth token first) and, on
     * the legacy leg, the session ID once `initialize` has returned one.
     *
     * @return array<string, string>
     */
    private function buildHeaders(McpServer $server): array {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ];

        if ($server->getAuthType() === 'oauth2' && $server->getOauthAccessToken()) {
            if ($this->isTokenExpired($server)) {
                $this->refreshOAuthToken($server);
            }
            $headers['Authorization'] = 'Bearer ' . $this->credentials->decryptToken($server->getOauthAccessToken());
        } elseif ($server->getAuthType() === 'bearer' && $server->getAuthToken()) {
            $headers['Authorization'] = 'Bearer ' . $this->credentials->decryptToken($server->getAuthToken());
        }

        $serverId = $server->getId();
        if (isset($this->sessions[$serverId])) {
            $headers['Mcp-Session-Id'] = $this->sessions[$serverId];
        }
        // MCP 2025-06-18+ transports, "Protocol Version Header": MUST be sent
        // on every request after initialize. A 2025-03-26 server never asks.
        $version = $this->protocolVersions[$serverId] ?? null;
        if ($version !== null && $version !== self::LEGACY_PROTOCOL_VERSION) {
            $headers['MCP-Protocol-Version'] = $version;
        }

        return $headers;
    }

    /**
     * The `_meta` envelope MCP 2026-07-28 requires on every request
     * (Overview › Request Metadata): the protocol version and the client's
     * capabilities, which are REQUIRED, and its clientInfo, which a client
     * SHOULD send. This client declares no capabilities: it handles no
     * elicitation, sampling or roots requests.
     *
     * @return array<string, mixed>
     */
    private function requestMeta(): array {
        return [
            'io.modelcontextprotocol/protocolVersion' => self::MODERN_PROTOCOL_VERSION,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            'io.modelcontextprotocol/clientInfo' => $this->clientInfo(),
        ];
    }

    /**
     * The request headers MCP 2026-07-28 Streamable HTTP requires on each
     * POST (Standard Request Headers): `MCP-Protocol-Version`, equal to the
     * `_meta` version; `Mcp-Method`; and `Mcp-Name` for `tools/call`,
     * `resources/read` and `prompts/get`.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, string>
     */
    private function modernHeaders(string $method, array $params): array {
        $headers = [
            'MCP-Protocol-Version' => self::MODERN_PROTOCOL_VERSION,
            'Mcp-Method' => $method,
        ];
        $name = McpRequestHeaders::name($method, $params);
        if ($name !== null) {
            $headers['Mcp-Name'] = $name;
        }
        return $headers;
    }

    /** True when requests to the server go out in the 2026-07-28 framing. */
    private function isModern(McpServer $server, string $method): bool {
        return $method === 'server/discover'
            || ($this->eras[$server->getId()] ?? null) === self::ERA_MODERN;
    }

    /**
     * POST a JSON-RPC message, recovering once from a rejected OAuth token.
     *
     * A 401 means the server no longer accepts the access token (RFC 6750
     * §3.1 `invalid_token`), whatever its stored expiry says: it may have
     * been revoked, or the server's clock may disagree with ours. MCP
     * 2026-07-28 "Error Handling" treats it as "authorization required", so
     * the token is refreshed and the message sent once more. A second 401
     * ends the grant, and the admin is asked to sign in again. A 403
     * (`insufficient_scope`) is a scope problem, not an invalid token, and
     * is returned as is.
     */
    /**
     * @param array<string, string> $extraHeaders Headers mirrored from the body (2026-07-28)
     */
    private function post(McpServer $server, array $body, array $extraHeaders = []): ResponseInterface {
        $response = $this->endpointGuard->request($this->httpClient, 'POST', $server->getUrl(), [
            'headers' => $extraHeaders + $this->buildHeaders($server),
            'json' => $body,
        ]);
        if ($response->getStatusCode() !== 401
            || $server->getAuthType() !== 'oauth2'
            || !$server->getOauthAccessToken()) {
            return $response;
        }

        $this->refreshOAuthToken($server, true);
        $response = $this->endpointGuard->request($this->httpClient, 'POST', $server->getUrl(), [
            'headers' => $extraHeaders + $this->buildHeaders($server),
            'json' => $body,
        ]);
        if ($response->getStatusCode() === 401) {
            $this->markAuthExpired($server);
            throw new McpAuthException('HTTP 401: the MCP server rejected a freshly refreshed access token. Sign in again.');
        }
        return $response;
    }

    /**
     * Send a JSON-RPC 2.0 request to an MCP server.
     *
     * Legacy leg — MCP 2025-03-26 / 2025-06-18 transports, "Session
     * Management": a server that ended a session MUST answer requests
     * carrying its ID with 404, and the client MUST then start a new session
     * with an `initialize` sent without a session ID. The request is resent
     * once in the new session; a 404 to that retry, or to a request that
     * carried no session ID, is an ordinary error.
     *
     * Modern leg — MCP 2026-07-28: the `_meta` envelope goes into `params`
     * and the standard request headers onto the POST; no session ID is sent
     * or kept. A result's `resultType` is checked (Overview › Result
     * Responses): absent means `"complete"`, `"input_required"` is passed
     * back to the caller of a method that may return it, and anything else
     * is invalid.
     *
     * A JSON-RPC error object, whatever the HTTP status, is thrown as an
     * McpRpcException with its code.
     *
     * @param array<string, string> $extraHeaders More headers mirrored from the body (`Mcp-Param-*`)
     */
    private function jsonRpc(McpServer $server, string $method, array $params = [], bool $mayRestartSession = true, array $extraHeaders = []): array {
        $id = random_int(1, 999999);
        $modern = $this->isModern($server, $method);

        if ($modern) {
            $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
            $params['_meta'] = $meta + $this->requestMeta();
            $extraHeaders = $this->modernHeaders($method, $params) + $extraHeaders;
        }
        $body = $this->buildRequestBody($method, $params, $id);

        try {
            $hadSession = isset($this->sessions[$server->getId()]);
            $response = $this->post($server, $body, $extraHeaders);

            $statusCode = $response->getStatusCode();
            if (!$modern && $statusCode === 404 && $hadSession) {
                $this->forgetSession($server);
                if (!$mayRestartSession || $method === 'initialize') {
                    throw new \RuntimeException('HTTP 404: the MCP server ended the session again right after it was restarted');
                }
                $this->logger->info('MCP: server ended the session, starting a new one', [
                    'server' => $server->getDisplayName(),
                    'method' => $method,
                ]);
                $this->initialize($server);
                return $this->jsonRpc($server, $method, $params, false);
            }
            $responseHeaders = $response->getHeaders(false);

            // Capture session ID from response headers. It must be kept whether
            // the server answers as JSON or as an SSE stream. 2026-07-28 has
            // no sessions: an ID a server sends anyway is not echoed.
            $sessionHeaders = $responseHeaders['mcp-session-id'] ?? [];
            if (!$modern && !empty($sessionHeaders)) {
                $this->sessions[$server->getId()] = $sessionHeaders[0];
            }

            // Handle SSE responses — extract the final JSON-RPC result
            $contentType = $responseHeaders['content-type'][0] ?? '';
            if (str_contains($contentType, 'text/event-stream')) {
                $result = $this->parseSseResponse($response->getContent(false), $statusCode, $id);
            } else {
                $raw = $response->getContent(false);
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
                    throw McpRpcException::fromError($decoded['error'], $statusCode >= 400 ? $statusCode : null);
                }
                if ($statusCode >= 400) {
                    // The body need not be JSON (a proxy's or a router's 404 page).
                    throw new McpHttpException($statusCode, $raw);
                }
                if (!is_array($decoded)) {
                    throw new \RuntimeException('Invalid JSON in MCP response');
                }
                $result = is_array($decoded['result'] ?? null) ? $decoded['result'] : [];
            }

            if ($modern) {
                $this->checkResultType($method, $result);
            }
            return $result;
        } catch (McpRpcException $e) {
            if ($modern && $method !== 'server/discover' && $e->getRpcCode() === self::ERROR_UNSUPPORTED_PROTOCOL_VERSION) {
                // The server no longer speaks this revision: probe again next time.
                $this->forgetEra($server);
            }
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw $this->transportFailure($server, $e);
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('MCP request failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Tell the causes of a missing response apart. The HTTP client offers
     * only its message, and curl words a refused connection and a missing
     * route the same ("Could not connect to server"), so for that one the
     * port is tried once more to get the system's error number.
     */
    private function transportFailure(McpServer $server, TransportExceptionInterface $e): McpTransportException {
        $message = $e->getMessage();
        return new McpTransportException(match (true) {
            preg_match('/could not resolve|getaddrinfo/i', $message) === 1 => McpTransportException::DNS,
            preg_match('/\bSSL\b|\bTLS\b|certificate/i', $message) === 1 => McpTransportException::TLS,
            stripos($message, 'connection refused') !== false => McpTransportException::REFUSED,
            preg_match("/(?:could not|couldn't) connect to server/i", $message) === 1
                && $this->refusesConnections($server->getUrl()) => McpTransportException::REFUSED,
            default => McpTransportException::OTHER,
        }, $e);
    }

    /** Whether the host of the URL the admin configured actively refuses connections on its port. */
    private function refusesConnections(string $url): bool {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return false;
        }
        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        $errno = 0;
        $error = '';
        $socket = @fsockopen($parts['host'], $port, $errno, $error, 2);
        if ($socket !== false) {
            fclose($socket);
            return false;
        }
        // ECONNREFUSED on Linux, and on macOS and the BSDs.
        return in_array($errno, [111, 61], true);
    }

    /**
     * MCP 2026-07-28, Overview › Result Responses: clients MUST treat an
     * absent `resultType` as `"complete"` and MUST consider one they do not
     * recognize invalid. `"input_required"` (MRTR) is only allowed on
     * `tools/call`, `prompts/get` and `resources/read`.
     *
     * @param array<array-key, mixed> $result
     */
    private function checkResultType(string $method, array $result): void {
        $type = $result['resultType'] ?? 'complete';
        if ($type === 'complete') {
            return;
        }
        if ($type === 'input_required' && in_array($method, self::INPUT_REQUIRED_METHODS, true)) {
            return;
        }
        throw new \RuntimeException(sprintf(
            'Invalid MCP result for %s: resultType %s',
            $method,
            is_string($type) ? '"' . $type . '"' : '(not a string)',
        ));
    }

    /**
     * Send a JSON-RPC 2.0 notification to an MCP server.
     *
     * Notifications have no request ID and therefore do not return a JSON-RPC
     * result. A successful HTTP response is sufficient; any 4xx/5xx response
     * is surfaced as an MCP error.
     */
    private function jsonRpcNotification(McpServer $server, string $method, array $params = []): void {
        $body = [
            'jsonrpc' => '2.0',
            'method' => $method,
        ];
        if ($params !== []) {
            $body['params'] = $params;
        }

        try {
            $hadSession = isset($this->sessions[$server->getId()]);
            $response = $this->post($server, $body);

            $statusCode = $response->getStatusCode();
            if ($statusCode === 404 && $hadSession) {
                // The only notification sent is `notifications/initialized`,
                // right after `initialize`: a 404 there means the new session
                // is gone already. Fail rather than loop.
                $this->forgetSession($server);
                throw new \RuntimeException('HTTP 404: the MCP server ended the session during initialization');
            }

            // A notification has no JSON-RPC response body to parse. Accept any
            // successful HTTP response, including 202/204 with an empty body.
            if ($statusCode >= 400) {
                throw new McpHttpException($statusCode, $response->getContent(false));
            }
        } catch (TransportExceptionInterface $e) {
            throw $this->transportFailure($server, $e);
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('MCP notification failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Extract the response to request $id from an SSE stream.
     *
     * MCP Streamable HTTP lets the server send requests and notifications on
     * the stream before the response, so the response is the message whose
     * `id` matches, not the last one. Events are parsed per the WHATWG HTML
     * "Interpreting an event stream" rules (see parseSseEvents()).
     */
    private function parseSseResponse(string $content, int $statusCode, int $id): array {
        $sawData = false;
        foreach (self::parseSseEvents($content) as $data) {
            $sawData = true;
            $decoded = json_decode($data, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('Invalid JSON in SSE data');
            }
            // A JSON-RPC batch (MCP 2025-03-26) arrives as a list.
            $messages = array_is_list($decoded) ? $decoded : [$decoded];
            foreach ($messages as $message) {
                if (!is_array($message)
                    || isset($message['method'])
                    || !array_key_exists('id', $message)
                    || $message['id'] !== $id) {
                    // A server request or notification, or another response.
                    continue;
                }
                if (isset($message['error'])) {
                    throw McpRpcException::fromError(is_array($message['error']) ? $message['error'] : []);
                }
                $result = $message['result'] ?? null;
                return is_array($result) ? $result : [];
            }
        }

        if (!$sawData) {
            throw new \RuntimeException("No data in SSE response (HTTP $statusCode)");
        }
        throw new \RuntimeException("No response to request $id in SSE stream (HTTP $statusCode)");
    }

    /**
     * Split an event stream into the data of its `message` events.
     *
     * WHATWG HTML §9.2.6 "Interpreting an event stream": lines end in CRLF,
     * LF or CR; a leading BOM is dropped; a blank line dispatches the event;
     * lines starting with `:` are comments; one space after the field's
     * colon is removed, and is optional; several `data` lines join with LF,
     * and the final LF is dropped. An event without data, or with a type
     * other than `message`, is not dispatched. Data still pending at the end
     * of the stream is discarded.
     *
     * @return list<string>
     */
    public static function parseSseEvents(string $content): array {
        if (str_starts_with($content, "\u{FEFF}")) {
            $content = substr($content, 3);
        }
        $events = [];
        $data = '';
        $type = '';
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if ($line === '') {
                if ($data !== '' && ($type === '' || $type === 'message')) {
                    $events[] = substr($data, 0, -1);
                }
                $data = '';
                $type = '';
                continue;
            }
            if ($line[0] === ':') {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                $field = $line;
                $value = '';
            } else {
                $field = substr($line, 0, $colon);
                $value = substr($line, $colon + 1);
                if (str_starts_with($value, ' ')) {
                    $value = substr($value, 1);
                }
            }
            if ($field === 'data') {
                $data .= $value . "\n";
            } elseif ($field === 'event') {
                $type = $value;
            }
        }
        return $events;
    }

    /**
     * Drop everything the client holds for a server's session: its ID, the
     * initialized flag and the negotiated protocol version.
     */
    private function forgetSession(McpServer $server): void {
        $serverId = $server->getId();
        unset($this->sessions[$serverId], $this->initialized[$serverId], $this->protocolVersions[$serverId]);
    }

    /** Forget which revision the server speaks, so the next request probes again. */
    private function forgetEra(McpServer $server): void {
        $this->forgetSession($server);
        unset($this->eras[$server->getId()]);
    }

    /**
     * The era the server was found to speak, ERA_MODERN or ERA_LEGACY, or
     * null before the first request to it.
     */
    public function getEra(McpServer $server): ?string {
        return $this->eras[$server->getId()] ?? null;
    }

    /** The protocol revision requests to the server use, or null before the first one. */
    public function getProtocolVersion(McpServer $server): ?string {
        return $this->protocolVersions[$server->getId()] ?? null;
    }

    /**
     * Find out which protocol revision the server speaks, once per server
     * and process, and get ready to send it requests.
     *
     * MCP 2026-07-28, Lifecycle › Backward Compatibility and Streamable
     * HTTP: a dual-era client attempts a modern request and falls back to
     * `initialize` when the answer is not a recognized modern one. The probe
     * is `server/discover` (Discovery): a `DiscoverResult` whose
     * `supportedVersions` lists 2026-07-28 makes the server modern. Any
     * other answer — an error of any code, a non-JSON-RPC body, a result
     * without that version — falls back to the legacy handshake, which
     * reports its own error when the server speaks no revision in common.
     * Only an `UnsupportedProtocolVersion` error (-32022) listing nothing
     * this client speaks ends the attempt: `initialize` could only fail too.
     * A rejected refreshed token ends it as well, and so does a refused
     * connection, an unknown host or a failed TLS handshake; they say nothing
     * about the revision.
     *
     * The result is kept for the life of the process (the spec's SHOULD
     * cache per origin; persisting it is a MAY).
     */
    public function connect(McpServer $server): void {
        $serverId = $server->getId();
        $era = $this->eras[$serverId] ?? null;
        if ($era === self::ERA_MODERN) {
            return;
        }
        if ($era === self::ERA_LEGACY) {
            $this->initialize($server);
            return;
        }

        if ($this->discover($server)) {
            $this->eras[$serverId] = self::ERA_MODERN;
            $this->protocolVersions[$serverId] = self::MODERN_PROTOCOL_VERSION;
            $this->logger->debug('MCP: server speaks the modern protocol', [
                'server' => $server->getDisplayName(),
                'protocol' => self::MODERN_PROTOCOL_VERSION,
            ]);
            return;
        }
        $this->initialize($server);
        $this->eras[$serverId] = self::ERA_LEGACY;
    }

    /**
     * Send `server/discover` and report whether the server supports
     * MODERN_PROTOCOL_VERSION.
     */
    private function discover(McpServer $server): bool {
        try {
            $result = $this->jsonRpc($server, 'server/discover');
        } catch (McpAuthException $e) {
            throw $e;
        } catch (McpTransportException $e) {
            if ($e->isDefinite()) {
                throw $e;
            }
            $this->logger->debug('MCP: server/discover got no answer, falling back to initialize', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return false;
        } catch (McpRpcException $e) {
            $this->refuseUnsupportedVersions($server, $e);
            $this->logger->debug('MCP: server/discover failed, falling back to initialize', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return false;
        } catch (\RuntimeException $e) {
            $this->logger->debug('MCP: server/discover failed, falling back to initialize', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return false;
        }
        $versions = $result['supportedVersions'] ?? null;
        return is_array($versions) && in_array(self::MODERN_PROTOCOL_VERSION, $versions, true);
    }

    /**
     * MCP 2026-07-28, Lifecycle: an `UnsupportedProtocolVersion` error
     * carries the server's versions in `data.supported`, and the client
     * SHOULD pick one of them or surface an error. With none in common the
     * error is surfaced; a legacy version in common is reached through
     * `initialize`.
     */
    private function refuseUnsupportedVersions(McpServer $server, McpRpcException $e): void {
        if ($e->getRpcCode() !== self::ERROR_UNSUPPORTED_PROTOCOL_VERSION) {
            return;
        }
        $data = $e->getRpcData();
        $supported = is_array($data) && is_array($data['supported'] ?? null)
            ? array_values(array_filter($data['supported'], 'is_string'))
            : [];
        $ours = [self::MODERN_PROTOCOL_VERSION, ...self::SUPPORTED_PROTOCOL_VERSIONS];
        if ($supported === [] || array_intersect($supported, $ours) !== []) {
            return;
        }
        throw new \RuntimeException(sprintf(
            'MCP server "%s" supports protocol versions %s; this client supports %s',
            $server->getDisplayName(),
            implode(', ', $supported),
            implode(', ', $ours),
        ), 0, $e);
    }

    /**
     * Initialize the MCP session handshake (legacy revisions only).
     */
    public function initialize(McpServer $server): void {
        $serverId = $server->getId();
        if (isset($this->initialized[$serverId])) {
            return;
        }

        $result = $this->jsonRpc($server, 'initialize', $this->initializeParams());

        // MCP lifecycle, "Version Negotiation": the server answers with the
        // version it chose. If the client does not support it, it SHOULD
        // disconnect.
        $version = $result['protocolVersion'] ?? null;
        if (!is_string($version) || !in_array($version, self::SUPPORTED_PROTOCOL_VERSIONS, true)) {
            unset($this->sessions[$serverId]);
            throw new \RuntimeException(sprintf(
                'MCP server "%s" negotiated protocol version %s; this client supports %s',
                $server->getDisplayName(),
                is_string($version) ? $version : '(none)',
                implode(', ', [self::MODERN_PROTOCOL_VERSION, ...self::SUPPORTED_PROTOCOL_VERSIONS]),
            ));
        }
        $this->protocolVersions[$serverId] = $version;

        // MCP requires the client to acknowledge the initialize response before
        // sending normal requests such as tools/list or tools/call.
        $this->jsonRpcNotification($server, 'notifications/initialized');

        $this->initialized[$serverId] = true;

        $this->logger->debug('MCP: initialized session with server', [
            'server' => $server->getDisplayName(),
            'protocol' => $version,
        ]);
    }

    /** @return array<string, mixed> */
    private function initializeParams(): array {
        return [
            'protocolVersion' => self::SUPPORTED_PROTOCOL_VERSIONS[0],
            'capabilities' => new \stdClass(),
            'clientInfo' => $this->clientInfo(),
        ];
    }

    /** @return array{name: string, version: string} */
    private function clientInfo(): array {
        return [
            'name' => self::CLIENT_NAME,
            'version' => $this->appManager->getAppVersion(Application::APP_ID),
        ];
    }

    /** Most `tools/list` pages read from one server, so one that never ends cannot hang a request. */
    public const MAX_TOOL_PAGES = 50;

    /**
     * List the tools of a single MCP server, and record what the attempt says
     * about its state.
     *
     * @return array Tool definitions
     * @throws \RuntimeException when a page fails, or the server keeps paging
     */
    public function listTools(McpServer $server): array {
        try {
            $tools = $this->readTools($server);
        } catch (\Throwable $e) {
            $this->recordState($server, McpServerState::fromError($e), $e->getMessage(), null);
            throw $e;
        }
        $count = count($tools);
        // A server may list its tools to anyone and still refuse to run them
        // without a token (MCP_LAZY_AUTH on AIquila's own server).
        if ($server->getAuthType() === 'oauth2' && !$server->getOauthAccessToken()) {
            $this->recordState($server, McpServerState::AUTH_REQUIRED, self::NOT_SIGNED_IN, $count);
        } elseif ($count === 0) {
            $this->recordState($server, McpServerState::DEGRADED, 'The server answers but offers no tools.', 0);
        } else {
            $this->recordState($server, McpServerState::OK, null, $count);
        }
        return $tools;
    }

    /**
     * List tools from a single MCP server, every page of them.
     *
     * MCP Pagination (2025-06-18 and 2026-07-28): the page size is the
     * server's, and `nextCursor` is present while more results exist. Cursors
     * are opaque; only whether one was sent counts, and an empty string is a
     * cursor too (2026-07-28). A failed later page (-32602 for an invalid
     * cursor) fails the whole list instead of leaving it short.
     *
     * On the modern leg a tool whose `x-mcp-header` annotations break the
     * constraints is left out, as Tools › x-mcp-header requires, with a
     * warning naming the tool and the reason.
     *
     * @return array Tool definitions
     * @throws \RuntimeException when a page fails, or the server keeps paging
     */
    private function readTools(McpServer $server): array {
        $this->connect($server);
        $modern = $this->getEra($server) === self::ERA_MODERN;
        $tools = [];
        $cursor = null;
        $seen = [];
        for ($page = 1; $page <= self::MAX_TOOL_PAGES; $page++) {
            try {
                $result = $this->jsonRpc($server, 'tools/list', $cursor === null ? [] : ['cursor' => $cursor]);
            } catch (\RuntimeException $e) {
                if ($page === 1) {
                    throw $e;
                }
                throw new \RuntimeException("tools/list page $page: " . $e->getMessage(), 0, $e);
            }
            foreach (is_array($result['tools'] ?? null) ? $result['tools'] : [] as $tool) {
                if ($modern && is_array($tool)) {
                    $reason = McpRequestHeaders::invalidReason($tool['inputSchema'] ?? null);
                    if ($reason !== null) {
                        $this->logger->warning('MCP: ignoring a tool with an invalid x-mcp-header', [
                            'server' => $server->getDisplayName(),
                            'tool' => is_string($tool['name'] ?? null) ? $tool['name'] : null,
                            'reason' => $reason,
                        ]);
                        continue;
                    }
                }
                $tools[] = $tool;
            }
            $next = $result['nextCursor'] ?? null;
            if (!is_string($next)) {
                return $tools;
            }
            if (isset($seen[$next])) {
                throw new \RuntimeException('tools/list: the server sent the same cursor twice');
            }
            $seen[$next] = true;
            $cursor = $next;
        }
        throw new \RuntimeException('tools/list: the server sent more than ' . self::MAX_TOOL_PAGES . ' pages');
    }

    /**
     * Call a tool on an MCP server.
     *
     * MCP `CallToolRequest.params.arguments` is an object, so an argument-less
     * call goes out as `{}`, not `[]`. With the tool's $inputSchema, nested
     * objects that decoding turned into `[]` are restored too (see JsonShape).
     *
     * On the modern leg (MCP 2026-07-28):
     *  - parameters annotated with `x-mcp-header` are mirrored into
     *    `Mcp-Param-*` headers (Streamable HTTP › Custom Headers from Tool
     *    Parameters);
     *  - a `HeaderMismatch` (-32020) makes the client fetch `tools/list` for
     *    the tool's current `inputSchema` and send the call once more, as the
     *    spec says it SHOULD;
     *  - an `input_required` result (MRTR) that asks for input cannot be
     *    answered, since this client declares no elicitation, sampling or
     *    roots capability, and is returned as a tool error. One that only
     *    hands back `requestState` is retried with it a few times.
     *
     * @param array<array-key, mixed> $args
     * @param array<array-key, mixed>|null $inputSchema the tool's `inputSchema` from `tools/list`
     */
    public function callTool(McpServer $server, string $name, array $args, ?array $inputSchema = null): array {
        $this->connect($server);

        try {
            if ($this->getEra($server) === self::ERA_MODERN) {
                return $this->callToolModern($server, $name, $args, $inputSchema);
            }
            return $this->jsonRpc($server, 'tools/call', [
                'name' => $name,
                'arguments' => JsonShape::arguments($args, $inputSchema),
            ]);
        } catch (\Throwable $e) {
            if (McpServerState::isServerFailure($e)) {
                $this->recordState($server, McpServerState::fromError($e), $e->getMessage(), null);
            }
            $this->logger->error('MCP: tool call failed', [
                'server' => $server->getDisplayName(),
                'tool' => $name,
                'error' => $e->getMessage(),
            ]);
            return self::toolError('Tool execution error: ' . $e->getMessage());
        }
    }

    /**
     * @param array<array-key, mixed> $args
     * @param array<array-key, mixed>|null $inputSchema
     * @return array<array-key, mixed>
     */
    private function callToolModern(McpServer $server, string $name, array $args, ?array $inputSchema): array {
        $arguments = JsonShape::arguments($args, $inputSchema);
        $params = ['name' => $name, 'arguments' => $arguments];
        try {
            $result = $this->jsonRpc($server, 'tools/call', $params, true, McpRequestHeaders::params($inputSchema, $arguments));
        } catch (McpRpcException $e) {
            if ($e->getRpcCode() !== self::ERROR_HEADER_MISMATCH) {
                throw $e;
            }
            $tool = null;
            foreach ($this->readTools($server) as $candidate) {
                if (is_array($candidate) && ($candidate['name'] ?? null) === $name) {
                    $tool = $candidate;
                    break;
                }
            }
            if ($tool === null) {
                throw $e;
            }
            $this->logger->info('MCP: header mismatch, retrying the tool call with the current schema', [
                'server' => $server->getDisplayName(),
                'tool' => $name,
            ]);
            $inputSchema = JsonShape::toolInputSchema($tool['inputSchema'] ?? null);
            $arguments = JsonShape::arguments($args, $inputSchema);
            $params = ['name' => $name, 'arguments' => $arguments];
            $result = $this->jsonRpc($server, 'tools/call', $params, true, McpRequestHeaders::params($inputSchema, $arguments));
        }

        // MRTR (2026-07-28, Patterns › Multi Round-Trip Requests): a retry
        // echoes requestState exactly and gets a new id (jsonRpc picks one);
        // inputRequests the client declared no capability for cannot be met.
        for ($retry = 0; ($result['resultType'] ?? 'complete') === 'input_required'; $retry++) {
            $state = $result['requestState'] ?? null;
            if (!empty($result['inputRequests']) || !is_string($state) || $retry >= self::MAX_INPUT_REQUIRED_RETRIES) {
                $this->logger->warning('MCP: the server asked for input this client cannot provide', [
                    'server' => $server->getDisplayName(),
                    'tool' => $name,
                ]);
                return self::toolError('The MCP server asked for user input during this tool call, which AIquila cannot provide.');
            }
            $result = $this->jsonRpc($server, 'tools/call', $params + ['requestState' => $state], true, McpRequestHeaders::params($inputSchema, $arguments));
        }
        return $result;
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: true} */
    private static function toolError(string $text): array {
        return [
            'content' => [
                ['type' => 'text', 'text' => $text],
            ],
            'isError' => true,
        ];
    }

    /**
     * Get all tools from all enabled servers, with collision handling.
     *
     * Returns:
     *   'tools' => Anthropic-format tool definitions
     *   'mapping' => ['toolName' => ['serverId' => int, 'originalName' => string, 'inputSchema' => array]]
     *
     * `tools/list` replies are decoded into PHP arrays, which loses empty JSON
     * objects; each `inputSchema` is normalized back (see JsonShape) before a
     * provider sends it on.
     */
    public function getAllTools(): array {
        $servers = $this->mapper->findAllEnabled();
        $tools = [];
        $mapping = [];
        $seenNames = [];

        foreach ($servers as $server) {
            try {
                $serverTools = $this->listTools($server);
            } catch (\Throwable $e) {
                $this->logger->warning('MCP: failed to list tools from server', [
                    'server' => $server->getDisplayName(),
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            $slug = $this->slugify($server->getDisplayName());

            foreach ($serverTools as $tool) {
                $originalName = $tool['name'];
                $toolName = $originalName;

                // Handle name collisions by prefixing with server slug
                if (isset($seenNames[$originalName])) {
                    $toolName = $slug . '__' . $originalName;
                }
                $seenNames[$originalName] = true;

                $inputSchema = JsonShape::toolInputSchema($tool['inputSchema'] ?? null);
                $tools[] = [
                    'name' => $toolName,
                    'description' => $tool['description'] ?? '',
                    'input_schema' => $inputSchema,
                ];
                $mapping[$toolName] = [
                    'serverId' => $server->getId(),
                    'originalName' => $originalName,
                    'inputSchema' => $inputSchema,
                ];
            }
        }

        return ['tools' => $tools, 'mapping' => $mapping];
    }

    /**
     * Execute a tool call, resolving the server from the mapping.
     */
    public function executeTool(string $toolName, array $args, array $mapping): array {
        if (!isset($mapping[$toolName])) {
            return [
                'content' => [
                    ['type' => 'text', 'text' => "Unknown tool: $toolName"],
                ],
                'isError' => true,
            ];
        }

        $info = $mapping[$toolName];
        try {
            $server = $this->mapper->findById($info['serverId']);
        } catch (\Throwable $e) {
            return [
                'content' => [
                    ['type' => 'text', 'text' => 'MCP server not found for tool: ' . $toolName],
                ],
                'isError' => true,
            ];
        }

        $inputSchema = $info['inputSchema'] ?? null;
        return $this->callTool($server, $info['originalName'], $args, is_array($inputSchema) ? $inputSchema : null);
    }

    /**
     * Test connection to an MCP server.
     */
    public function testConnection(McpServer $server): array {
        try {
            $count = count($this->listTools($server));
            if ($server->getLastStatus() === McpServerState::AUTH_REQUIRED) {
                return ['success' => false, 'message' => self::NOT_SIGNED_IN, 'tool_count' => $count];
            }
            return [
                'success' => true,
                'message' => "Connected successfully. Found $count tools.",
                'tool_count' => $count,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'tool_count' => 0,
            ];
        }
    }

    private const NOT_SIGNED_IN = 'Not signed in. The server lists its tools without a sign-in, but using them needs one.';

    /** Limit for one request of a probe, in seconds: it may run while a page waits for it. */
    private const PROBE_TIMEOUT = 10;

    /** An unchanged state is written again after this many seconds, not on every connection. */
    private const STATE_WRITE_INTERVAL = 60;

    /** testConnection() with a short time limit, for checks nobody asked for. */
    public function probe(McpServer $server): void {
        $client = $this->httpClient;
        $this->httpClient = $client->withOptions(['timeout' => self::PROBE_TIMEOUT, 'max_duration' => self::PROBE_TIMEOUT]);
        try {
            $this->testConnection($server);
        } finally {
            $this->httpClient = $client;
        }
    }

    /** @param int|null $toolCount null when the server did not answer with its tools */
    private function recordState(McpServer $server, string $state, ?string $error, ?int $toolCount): void {
        $now = time();
        if ($server->getLastStatus() === $state
            && ($toolCount === null || $server->getToolCount() === $toolCount)
            && ($server->getLastError() === null) === ($error === null)
            && ($this->checks->findByServer($server->getId())?->getLastCheckedAt() ?? 0) > $now - self::STATE_WRITE_INTERVAL) {
            return;
        }
        $changed = McpServerState::apply($server, $state, $error);
        if ($toolCount !== null) {
            $server->setToolCount($toolCount);
            $server->setLastConnectedAt($now);
        }

        try {
            $this->mapper->update($server);
            $this->checks->record($server->getId(), $changed, $now);
        } catch (\Throwable $e) {
            $this->logger->warning('MCP: failed to update server status', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function slugify(string $name): string {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? '';
        return trim($slug, '_');
    }

    /**
     * Discover the MCP server's authorization server and cache its metadata.
     *
     * MCP 2026-07-28 "Authorization Server Discovery":
     *  1. Protected Resource Metadata (RFC 9728) comes from the
     *     `resource_metadata` URL of the 401 challenge, or else from the
     *     well-known URIs, path-based first and then the root.
     *  2. The authorization server is one of its `authorization_servers`.
     *  3. That server's metadata is fetched from the RFC 8414 and OpenID
     *     Connect well-known URIs in the spec's order, and used only when its
     *     `issuer` is identical to the identifier the URL was built from
     *     (RFC 8414 §3.3).
     *
     * The authorization request's scope follows "Scope Selection Strategy":
     * the challenge's `scope`, else all of `scopes_supported`, else none.
     *
     * A server that publishes no Protected Resource Metadata is treated as
     * its own authorization server at its origin, as MCP revisions up to
     * 2025-03-26 described.
     *
     * Credentials belong to one authorization server ("Authorization Server
     * Binding"): when the issuer changes, the tokens from the old one are
     * dropped, and resolveClient() refuses or replaces a client bound to it.
     *
     * When discovery fails and the server named another address for itself,
     * the error says so. That address is only shown, never requested or saved.
     *
     * @return array<string, mixed> The authorization server metadata
     * @throws McpSignInException when no authorization server metadata is usable
     */
    public function discoverOAuth(McpServer $server): array {
        $redirectTarget = null;
        $otherResource = null;
        $challenge = $this->probeChallenge($server, $redirectTarget);
        $resourceMetadata = $this->fetchResourceMetadata($server, $challenge['resource_metadata'] ?? null, $otherResource);

        if ($resourceMetadata !== null) {
            $issuers = array_values(array_filter(
                (array)($resourceMetadata['authorization_servers'] ?? []),
                static fn ($v): bool => is_string($v) && $v !== ''
            ));
            if ($issuers === []) {
                throw new \RuntimeException(
                    'The MCP server\'s protected resource metadata lists no authorization_servers.'
                );
            }
        } else {
            $this->logger->info('MCP: no protected resource metadata, using the server origin as authorization server', [
                'server' => $server->getDisplayName(),
            ]);
            $issuers = [$this->originOf($server->getUrl())];
        }

        $metadata = null;
        $tried = [];
        // RFC 9728 §7.6 leaves the choice among several authorization
        // servers to the client: take the first whose metadata validates.
        foreach ($issuers as $issuer) {
            $metadata = $this->fetchAuthorizationServerMetadata($server, $issuer, $tried);
            if ($metadata !== null) {
                break;
            }
        }
        if ($metadata === null) {
            throw new McpSignInException(
                $this->discoveryFailure($server, $redirectTarget, $resourceMetadata === null ? $otherResource : null),
                'No valid authorization server metadata found. Tried: ' . implode(', ', $tried),
            );
        }

        $scope = $challenge['scope'] ?? null;
        if ($scope === null || $scope === '') {
            $supported = $resourceMetadata['scopes_supported'] ?? null;
            $scope = is_array($supported)
                ? implode(' ', array_filter($supported, static fn ($v): bool => is_string($v) && $v !== ''))
                : null;
        }

        $previous = $server->getOauthMetadata();
        $previousIssuer = $previous ? (json_decode($previous, true)['issuer'] ?? null) : null;
        if ($previousIssuer !== null && $previousIssuer !== $metadata['issuer']) {
            // MUST NOT assume tokens from one authorization server are
            // accepted by another.
            $server->setOauthAccessToken(null);
            $server->setOauthRefreshToken(null);
            $server->setOauthTokenExpiresAt(null);
        }

        $server->setOauthMetadata(json_encode($metadata) ?: null);
        $server->setOauthResourceMetadata($resourceMetadata !== null ? (json_encode($resourceMetadata) ?: null) : null);
        $server->setOauthScope($scope !== null && $scope !== '' ? $scope : null);
        $server->setUpdatedAt(time());
        $this->mapper->update($server);

        return $metadata;
    }

    /**
     * What to tell the admin when discovery found no authorization server.
     *
     * The redirect target comes first: it answered the URL the admin entered,
     * while a metadata document at the root may describe another MCP server on
     * the same host. An address equal to the entered one is no help.
     */
    private function discoveryFailure(McpServer $server, ?string $redirectTarget, ?string $otherResource): string {
        $entered = self::comparableUrl($server->getUrl());
        if ($redirectTarget !== null && self::comparableUrl($redirectTarget) !== $entered) {
            return 'The MCP server redirects to ' . $redirectTarget
                . '. If you trust it, enter that address as the server URL.';
        }
        $published = $otherResource !== null ? McpEndpointGuard::displayUrl($otherResource) : null;
        if ($published !== null && self::comparableUrl($published) !== $entered) {
            return 'The MCP server publishes itself as ' . $published
                . '. If you trust it, enter that address as the server URL.';
        }
        return 'No valid authorization server metadata found for this MCP server.';
    }

    /**
     * Send an unauthenticated MCP request and return the Bearer challenge's
     * parameters when the server answers 401 (MCP 2026-07-28: clients MUST
     * parse WWW-Authenticate on a 401). Any other outcome yields [] and
     * discovery falls back to the well-known URIs.
     *
     * @param string|null $redirectTarget Set to the address of a redirect that was not followed, for the error message
     * @param-out string|null $redirectTarget
     * @return array<string, string>
     */
    private function probeChallenge(McpServer $server, ?string &$redirectTarget): array {
        try {
            $response = $this->endpointGuard->request($this->httpClient, 'POST', $server->getUrl(), [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json, text/event-stream',
                ],
                'json' => $this->buildRequestBody('initialize', $this->initializeParams(), 1),
            ]);
            if ($response->getStatusCode() !== 401) {
                $response->cancel();
                return [];
            }
            $values = $response->getHeaders(false)['www-authenticate'] ?? [];
            return self::parseBearerChallenge($values) ?? [];
        } catch (UnsafeEndpointException $e) {
            $this->logger->warning('MCP: refused a redirect of the discovery probe', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return [];
        } catch (\Throwable $e) {
            if ($e instanceof McpRedirectException) {
                $redirectTarget = $e->target;
            }
            $this->logger->debug('MCP: discovery probe failed', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Pull the parameters of the first Bearer challenge out of WWW-Authenticate
     * field values (RFC 9110 §11.6.1, RFC 6750 §3). Parameter names are
     * case-insensitive and returned lower-cased; quoted-string values are
     * unescaped. A challenge carrying a token68 instead of parameters is
     * skipped.
     *
     * @param list<string> $values
     * @return array<string, string>|null Null when there is no Bearer challenge
     */
    public static function parseBearerChallenge(array $values): ?array {
        $tchar = '[!#$%&\'*+.^_`|~0-9A-Za-z-]';
        /** @var list<array{0: string, 1: array<string, string>}> $challenges */
        $challenges = [];
        $current = null;
        foreach ($values as $value) {
            $pos = 0;
            $len = strlen($value);
            while ($pos < $len) {
                if (!preg_match('/\G[\s,]*(' . $tchar . '+)\s*/A', $value, $m, 0, $pos)) {
                    break;
                }
                $pos += strlen($m[0]);
                $token = $m[1];
                if ($pos < $len && $value[$pos] === '=' && $current !== null
                    && preg_match('/\G=\s*("(?:[^"\\\\]|\\\\.)*"|' . $tchar . '*)/A', $value, $v, 0, $pos)) {
                    $pos += strlen($v[0]);
                    $raw = $v[1];
                    if ($raw !== '' && $raw[0] === '"') {
                        $raw = (string)preg_replace('/\\\\(.)/s', '$1', substr($raw, 1, -1));
                    }
                    $challenges[$current][1][strtolower($token)] = $raw;
                    continue;
                }
                // A token not followed by "=" starts a new challenge.
                $challenges[] = [strtolower($token), []];
                $current = count($challenges) - 1;
                // Skip a token68 credential (RFC 9110 §11.2).
                if (preg_match('/\G[A-Za-z0-9\-._~+\/]+=*(?=\s*(,|$))/A', $value, $t, 0, $pos)
                    && !preg_match('/\G' . $tchar . '+\s*=[^=]/A', $value, $ignored, 0, $pos)) {
                    $pos += strlen($t[0]);
                }
            }
        }
        foreach ($challenges as $challenge) {
            if ($challenge[0] === 'bearer') {
                return $challenge[1];
            }
        }
        return null;
    }

    /**
     * Fetch and validate the MCP server's Protected Resource Metadata.
     *
     * The challenge's `resource_metadata` URL is used when present; otherwise
     * (or when it yields nothing usable) the well-known URIs (RFC 9728 §3.1),
     * path-based first and then the root.
     *
     * RFC 9728 §3.3 requires `resource` to be identical to the resource
     * identifier: the URL requested for a challenge-supplied document, or the
     * URL the well-known suffix was inserted into. MCP 2026-07-28 also lets an
     * MCP server at a path publish its metadata at the root, so a root document
     * may name either the origin or the MCP endpoint. Scheme and host are
     * compared case-insensitively and a trailing slash is ignored, as the MCP
     * "Canonical Server URI" section asks.
     *
     * @param string|null $otherResource Set to the `resource` of the first document ignored for naming another one, for the error message
     * @param-out string|null $otherResource
     * @return array<string, mixed>|null
     */
    private function fetchResourceMetadata(McpServer $server, ?string $challengeUrl, ?string &$otherResource): ?array {
        $resource = $server->getUrl();
        $parts = parse_url($resource);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \RuntimeException('The MCP server URL is not an absolute URL: ' . $resource);
        }
        $origin = $this->originOf($resource);
        $path = rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        $candidates = [];
        if ($challengeUrl !== null && $challengeUrl !== '') {
            $candidates[] = [$challengeUrl, [$resource]];
        }
        if ($path !== '' || $query !== '') {
            $candidates[] = [$origin . '/.well-known/oauth-protected-resource' . $path . $query, [$resource]];
        }
        $candidates[] = [$origin . '/.well-known/oauth-protected-resource', [$origin, $resource]];

        foreach ($candidates as [$url, $expected]) {
            $document = $this->fetchJson($server, $url);
            if ($document === null) {
                continue;
            }
            $actual = $document['resource'] ?? null;
            $matches = is_string($actual) && in_array(
                self::comparableUrl($actual),
                array_map(static fn (string $u): string => self::comparableUrl($u), $expected),
                true
            );
            if (!$matches) {
                $otherResource ??= is_string($actual) ? $actual : null;
                $this->logger->warning('MCP: ignoring protected resource metadata for another resource', [
                    'server' => $server->getDisplayName(),
                    'url' => $url,
                    'resource' => is_string($actual) ? $actual : null,
                ]);
                continue;
            }
            return $document;
        }
        return null;
    }

    /**
     * Fetch authorization server metadata for an issuer from the well-known
     * URIs MCP 2026-07-28 lists, in its order, and return the first document
     * whose `issuer` is identical to $issuer (RFC 8414 §3.3, OpenID Connect
     * Discovery §4.3).
     *
     * @param list<string> $tried URLs attempted, appended to for error reporting
     * @return array<string, mixed>|null
     */
    private function fetchAuthorizationServerMetadata(McpServer $server, string $issuer, array &$tried): ?array {
        $parts = parse_url($issuer);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            // RFC 8414 §2: an issuer has no query or fragment component.
            $tried[] = $issuer . ' (not a valid issuer)';
            return null;
        }
        $origin = $this->originOf($issuer);
        // RFC 8414 §3.1: a terminating "/" is removed before inserting.
        $path = rtrim($parts['path'] ?? '', '/');

        $urls = $path !== ''
            ? [
                $origin . '/.well-known/oauth-authorization-server' . $path,
                $origin . '/.well-known/openid-configuration' . $path,
                $origin . $path . '/.well-known/openid-configuration',
            ]
            : [
                $origin . '/.well-known/oauth-authorization-server',
                $origin . '/.well-known/openid-configuration',
            ];

        foreach ($urls as $url) {
            $tried[] = $url;
            $document = $this->fetchJson($server, $url);
            if ($document === null) {
                continue;
            }
            if (($document['issuer'] ?? null) !== $issuer) {
                // MUST NOT use metadata whose issuer differs.
                $this->logger->warning('MCP: ignoring authorization server metadata with a different issuer', [
                    'url' => $url,
                    'expected' => $issuer,
                    'issuer' => is_string($document['issuer'] ?? null) ? $document['issuer'] : null,
                ]);
                continue;
            }
            return $document;
        }
        return null;
    }

    /** Redirects fetchJson() follows, each one vetted like the first URL. */
    private const MAX_METADATA_REDIRECTS = 5;

    /**
     * GET a metadata URL and return its body as a JSON object, or null on any
     * failure.
     *
     * The URL, and every redirect target, goes through the endpoint guard
     * first: it may have come from the MCP server's own responses.
     *
     * @return array<string, mixed>|null
     */
    private function fetchJson(McpServer $server, string $url): ?array {
        try {
            for ($hop = 0; ; $hop++) {
                $url = $this->endpointGuard->check($url, $server->getUrl());
                $response = $this->httpClient->request('GET', $url, $this->endpointGuard->requestOptions($url, [
                    'headers' => ['Accept' => 'application/json'],
                ]));
                $status = $response->getStatusCode();
                $location = $response->getHeaders(false)['location'][0] ?? null;
                if ($status >= 300 && $status < 400 && is_string($location) && $hop < self::MAX_METADATA_REDIRECTS) {
                    $response->cancel();
                    $url = self::resolveReference($url, $location);
                    continue;
                }
                if ($status !== 200) {
                    $response->cancel();
                    return null;
                }
                $data = json_decode($response->getContent(false), true);
                return is_array($data) && !array_is_list($data) ? $data : null;
            }
        } catch (UnsafeEndpointException $e) {
            $this->logger->warning('MCP: refused a metadata request', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return null;
        } catch (\Throwable $e) {
            $this->logger->debug('MCP: metadata request failed', ['url' => $url, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Resolve a Location value against the URL it answered (RFC 9110 §10.2.2,
     * RFC 3986 §5.2), for the absolute, scheme-relative and path-absolute
     * forms servers send. Anything else resolves against the base's directory.
     */
    public static function resolveReference(string $base, string $location): string {
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        $authority = $scheme . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $authority . $location;
        }
        $path = $parts['path'] ?? '/';
        $dir = substr($path, 0, (int)strrpos($path, '/') + 1);
        return $authority . ($dir === '' ? '/' : $dir) . $location;
    }

    /** scheme://host[:port] of a URL, as written. */
    private function originOf(string $url): string {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return rtrim($url, '/');
        }
        $host = str_contains($parts['host'], ':') && !str_starts_with($parts['host'], '[')
            ? '[' . $parts['host'] . ']'
            : $parts['host'];
        return $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** A URL with lower-cased scheme and host and no trailing slash, for comparison. */
    private static function comparableUrl(string $url): string {
        $url = rtrim($url, '/');
        if (!preg_match('#^([A-Za-z][A-Za-z0-9+.-]*://)([^/?\#]*)(.*)$#s', $url, $m)) {
            return $url;
        }
        return strtolower($m[1]) . strtolower($m[2]) . $m[3];
    }

    /**
     * Register a dynamic OAuth client with the MCP server.
     */
    public function registerOAuthClient(McpServer $server, string $callbackUrl): string {
        $metadata = $this->getOAuthMetadata($server);
        $registrationEndpoint = $metadata['registration_endpoint'] ?? null;

        if (!$registrationEndpoint) {
            throw new \RuntimeException('No registration_endpoint in OAuth metadata');
        }

        $options = [
            'json' => [
                'client_name' => self::CLIENT_NAME,
                'redirect_uris' => [$callbackUrl],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
                // MCP 2026-07-28 "Dynamic Client Registration": clients MUST send an
                // application_type; a remote web app SHOULD use "web", one reached
                // via localhost "native" (an OIDC server would refuse a loopback
                // redirect for "web").
                'application_type' => $this->isLoopbackUrl($callbackUrl) ? 'native' : 'web',
            ],
        ];

        // RFC 7591 §3.1 initial access token. Servers that gate dynamic registration
        // (aiquila-mcp does so via MCP_REGISTRATION_TOKEN) answer 401 without it;
        // servers with open registration ignore the header.
        $registrationToken = $this->credentials->decryptToken($server->getOauthRegistrationToken());
        if ($registrationToken !== null && $registrationToken !== '') {
            $options['headers'] = ['Authorization' => 'Bearer ' . $registrationToken];
        }

        try {
            $registrationEndpoint = $this->endpointGuard->check((string)$registrationEndpoint, $server->getUrl());
            $response = $this->httpClient->request('POST', $registrationEndpoint, $this->endpointGuard->requestOptions($registrationEndpoint, $options));
            $result = $response->toArray();
        } catch (\Throwable $e) {
            // A 401/403 here almost always means the endpoint is gated and the
            // configured registration token is missing or wrong — say so, rather
            // than surfacing a bare HTTP status to the admin.
            $status = $e instanceof \Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface
                ? $e->getResponse()->getStatusCode()
                : 0;
            if ($status === 401 || $status === 403) {
                throw new McpSignInException(
                    'Dynamic client registration was rejected (HTTP ' . $status . '). '
                    . ($registrationToken === null || $registrationToken === ''
                        ? 'This MCP server requires a registration token — set one on the server entry.'
                        : 'The configured registration token was not accepted.'),
                    previous: $e,
                );
            }
            throw $e;
        }

        $clientId = $result['client_id'] ?? null;

        if (!$clientId) {
            throw new \RuntimeException('No client_id returned from dynamic registration');
        }

        $server->setOauthClientId($clientId);
        $server->setOauthClientIssuer($this->issuerOf($server, $metadata));
        $server->setUpdatedAt(time());
        $this->mapper->update($server);

        return $clientId;
    }

    /**
     * Pick the client this server's authorization flow runs as, registering
     * one if needed, and return its client_id.
     *
     * MCP 2026-07-28 "Client Registration" priority order (SHOULD):
     *  1. a client the admin pre-registered with the authorization server;
     *  2. a Client ID Metadata Document, when the authorization server
     *     advertises `client_id_metadata_document_supported`;
     *  3. dynamic client registration (RFC 7591) as the fallback.
     *
     * "Authorization Server Binding": a pre-registered or dynamically
     * registered client is bound to the `issuer` it was registered with and
     * MUST NOT be reused against another one. A metadata document URL is
     * portable and needs no binding.
     */
    public function resolveClient(McpServer $server): string {
        $metadata = $this->getOAuthMetadata($server);
        $issuer = $this->issuerOf($server, $metadata);
        $current = $server->getOauthClientId();
        $bound = $server->getOauthClientIssuer();

        $static = $server->getOauthStaticClientId();
        if ($static !== null && $static !== '') {
            if ($current === $static && $bound !== null && $bound !== $issuer) {
                // SHOULD surface an error rather than use mismatched credentials.
                throw new McpSignInException(
                    'The pre-registered OAuth client was registered with ' . $bound
                    . ', but this MCP server now uses the authorization server ' . $issuer
                    . '. Register a client there and update the client ID.'
                );
            }
            $this->bindClient($server, $static, $issuer);
            return $static;
        }

        $documentUrl = $this->getClientMetadataUrl();
        if ($this->supportsClientMetadataDocument($metadata, $documentUrl)) {
            $this->bindClient($server, $documentUrl, null);
            return $documentUrl;
        }

        $reusable = $current !== null && $current !== ''
            && $current !== $documentUrl
            && ($bound === null || $bound === $issuer);
        if ($reusable) {
            // Rows registered before the binding was recorded adopt the current issuer.
            if ($bound === null) {
                $this->bindClient($server, $current, $issuer);
            }
            return $current;
        }

        if (empty($metadata['registration_endpoint'])) {
            throw new McpSignInException(
                'The authorization server supports neither Client ID Metadata Documents'
                . ($this->isHttpsUrl($documentUrl) ? '' : ' (which need Nextcloud to be served over HTTPS)')
                . ' nor dynamic client registration. Register an OAuth client with it and enter'
                . ' the client ID on the MCP server entry.'
            );
        }

        return $this->registerOAuthClient($server, $this->getCallbackUrl($server));
    }

    /**
     * The redirect URI the flow for the server's current client uses. Dynamic
     * registration registers a per-server callback; a pre-registered client
     * and the metadata document share one fixed callback, so the admin has a
     * single URI to register and the document needs no per-server entries.
     */
    public function getRedirectUri(McpServer $server): string {
        $clientId = $server->getOauthClientId();
        $static = $server->getOauthStaticClientId();
        $usesShared = $clientId !== null && $clientId !== ''
            && ($clientId === $static || $clientId === $this->getClientMetadataUrl());
        return $usesShared ? $this->getSharedCallbackUrl() : $this->getCallbackUrl($server);
    }

    public function getCallbackUrl(McpServer $server): string {
        return $this->urlGenerator->linkToRouteAbsolute(self::CALLBACK_ROUTE, ['id' => $server->getId()]);
    }

    public function getSharedCallbackUrl(): string {
        return $this->urlGenerator->linkToRouteAbsolute(self::SHARED_CALLBACK_ROUTE);
    }

    /** The client_id this instance uses with Client ID Metadata Documents. */
    public function getClientMetadataUrl(): string {
        return $this->urlGenerator->linkToRouteAbsolute(self::CLIENT_METADATA_ROUTE);
    }

    /**
     * The Client ID Metadata Document (draft-ietf-oauth-client-id-metadata-document-03;
     * MCP 2026-07-28 "Client ID Metadata Documents").
     *
     * MCP requires client_id, client_name and redirect_uris, with client_id
     * equal to the document URL (draft §4). The client is public: the draft
     * (§4.1) forbids secrets and the secret-based auth methods, and §5 asks for
     * token_endpoint_auth_methods_supported. token_endpoint_auth_method "none"
     * is kept as well because the MCP example uses it and servers written
     * against earlier drafts read it.
     *
     * @return array<string, mixed>
     */
    public function getClientMetadataDocument(): array {
        return [
            'client_id' => $this->getClientMetadataUrl(),
            'client_name' => 'AIquila (Nextcloud)',
            'client_uri' => $this->urlGenerator->getAbsoluteURL('/'),
            'redirect_uris' => [$this->getSharedCallbackUrl()],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'token_endpoint_auth_methods_supported' => ['none'],
        ];
    }

    /**
     * True when the authorization server takes a metadata document URL as
     * client_id and this instance can publish one: the URL must be https with
     * a path (draft §3), and the server must accept public clients.
     *
     * @param array<string, mixed> $metadata
     */
    private function supportsClientMetadataDocument(array $metadata, string $documentUrl): bool {
        if (($metadata['client_id_metadata_document_supported'] ?? false) !== true) {
            return false;
        }
        if (!$this->isHttpsUrl($documentUrl)) {
            return false;
        }
        $methods = $metadata['token_endpoint_auth_methods_supported'] ?? null;
        return !is_array($methods) || in_array('none', $methods, true);
    }

    private function bindClient(McpServer $server, string $clientId, ?string $issuer): void {
        if ($server->getOauthClientId() === $clientId && $server->getOauthClientIssuer() === $issuer) {
            return;
        }
        $server->setOauthClientId($clientId);
        $server->setOauthClientIssuer($issuer);
        $server->setUpdatedAt(time());
        $this->mapper->update($server);
    }

    /**
     * The authorization server's issuer identifier (RFC 8414 §2, REQUIRED).
     * Servers that leave it out are identified by the URL they were
     * discovered at.
     *
     * @param array<string, mixed> $metadata
     */
    private function issuerOf(McpServer $server, array $metadata): string {
        $issuer = $metadata['issuer'] ?? null;
        return is_string($issuer) && $issuer !== '' ? $issuer : $this->getOAuthBaseUrl($server);
    }

    /**
     * Client authentication for a token request (RFC 6749 §2.3). A public
     * client sends its client_id (§4.1.3, §6). A pre-registered confidential
     * client authenticates with its secret: HTTP Basic, which every
     * authorization server MUST support (§2.3.1) and which is the default
     * when metadata lists no methods (RFC 8414 §2), else client_secret_post.
     * Only one method is used per request (§2.3).
     *
     * @param array<string, mixed> $metadata
     * @param array<string, string> $body
     * @return array{body: array<string, string>, headers: array<string, string>}
     */
    private function withClientAuth(McpServer $server, array $metadata, array $body): array {
        $clientId = (string)$server->getOauthClientId();
        $secret = null;
        if ($clientId !== '' && $clientId === $server->getOauthStaticClientId()) {
            $secret = $this->credentials->decryptToken($server->getOauthStaticClientSecret());
        }

        if ($secret === null || $secret === '') {
            $body['client_id'] = $clientId;
            return ['body' => $body, 'headers' => []];
        }

        $methods = $metadata['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $methods = is_array($methods) ? $methods : ['client_secret_basic'];
        if (in_array('client_secret_basic', $methods, true)) {
            // §2.3.1: both parts are form-urlencoded before the Basic encoding.
            $credentials = base64_encode(urlencode($clientId) . ':' . urlencode($secret));
            return ['body' => $body, 'headers' => ['Authorization' => 'Basic ' . $credentials]];
        }
        if (in_array('client_secret_post', $methods, true)) {
            $body['client_id'] = $clientId;
            $body['client_secret'] = $secret;
            return ['body' => $body, 'headers' => []];
        }
        throw new \RuntimeException(
            'The authorization server accepts none of the client authentication methods AIquila'
            . ' supports for a client secret (client_secret_basic, client_secret_post).'
        );
    }

    private function isHttpsUrl(string $url): bool {
        return str_starts_with(strtolower($url), 'https://');
    }

    private function isLoopbackUrl(string $url): bool {
        $host = strtolower(trim((string)parse_url($url, PHP_URL_HOST), '[]'));
        return $host === 'localhost' || str_ends_with($host, '.localhost')
            || $host === '::1' || str_starts_with($host, '127.');
    }

    /**
     * Initiate the OAuth 2.1 PKCE flow. Returns the authorize URL for the browser.
     */
    public function initiateOAuth(McpServer $server): string {
        // Rediscover on every sign-in: the protected resource may have moved
        // to another authorization server since the metadata was cached.
        $this->discoverOAuth($server);
        $clientId = $this->resolveClient($server);
        $redirectUri = $this->getRedirectUri($server);

        $metadata = $this->getOAuthMetadata($server);
        $authorizeEndpoint = $metadata['authorization_endpoint'] ?? null;

        if (!$authorizeEndpoint) {
            throw new \RuntimeException('No authorization_endpoint in OAuth metadata');
        }
        // The settings page navigates to this URL and the MCP server chose it:
        // a javascript: URL would run as the admin.
        if (!is_string($authorizeEndpoint) || preg_match('#^https?://#i', $authorizeEndpoint) !== 1) {
            throw new \RuntimeException('The authorization_endpoint in OAuth metadata is not an http(s) URL');
        }

        // PKCE: generate verifier and challenge
        $verifier = rtrim(strtr(base64_encode(random_bytes(96)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        // CSRF state
        $state = bin2hex(random_bytes(16));

        // Store verifier + state for the callback, with the issuer the
        // request goes to and whether it promised `iss` in its response
        // (MCP 2026-07-28 "Authorization Response Validation"; RFC 9207 §2.4).
        // discoverOAuth() only keeps metadata whose `issuer` it validated.
        $server->setOauthCodeVerifier($verifier);
        $server->setOauthState($state);
        $server->setOauthFlowIssuer($this->issuerOf($server, $metadata));
        $server->setOauthFlowIssRequired(($metadata['authorization_response_iss_parameter_supported'] ?? false) === true);
        $server->setUpdatedAt(time());
        $this->mapper->update($server);

        // Build authorize URL
        $query = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
            'resource' => $this->getResourceUri($server),
        ];
        // MCP 2026-07-28 "Scope Selection Strategy"; omitted when discovery found none.
        $scope = $server->getOauthScope();
        if ($scope !== null && $scope !== '') {
            $query['scope'] = $scope;
        }
        $params = http_build_query($query);

        return $authorizeEndpoint . '?' . $params;
    }

    /**
     * Complete the OAuth flow by exchanging the authorization code for tokens.
     *
     * @param string|null $iss The response's `iss` parameter, null when absent (RFC 9207 §2)
     * @param string $error The response's `error` parameter (RFC 6749 §4.1.2.1), '' when absent
     */
    public function completeOAuth(McpServer $server, string $code, string $state, ?string $iss = null, string $error = ''): void {
        // Verify CSRF state
        $expected = $server->getOauthState();
        if ($expected === null || $expected === '' || !hash_equals($expected, $state)) {
            throw new \RuntimeException('OAuth state mismatch — possible CSRF attack');
        }

        // Before anything in the response is acted on, error included.
        $issuer = $this->validateResponseIssuer($server, $iss);

        if ($error !== '') {
            // The response is from the expected server, so it ends this flow.
            $this->clearPendingFlow($server);
            $this->mapper->update($server);
            throw new \RuntimeException('The authorization server returned an error: ' . $error);
        }
        if ($code === '') {
            throw new \RuntimeException('OAuth callback without an authorization code');
        }

        $metadata = $this->getOAuthMetadata($server);
        if ($this->issuerOf($server, $metadata) !== $issuer) {
            // The cached metadata was rediscovered for another authorization
            // server since the request was sent: its token endpoint must not
            // receive this code.
            throw new \RuntimeException('The authorization server changed during sign-in. Sign in again.');
        }
        $tokenEndpoint = $metadata['token_endpoint'] ?? null;

        if (!$tokenEndpoint) {
            throw new \RuntimeException('No token_endpoint in OAuth metadata');
        }

        $request = $this->withClientAuth($server, $metadata, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => (string)$server->getOauthCodeVerifier(),
            'redirect_uri' => $this->getRedirectUri($server),
            'resource' => $this->getResourceUri($server),
        ]);
        $tokenEndpoint = $this->endpointGuard->check((string)$tokenEndpoint, $server->getUrl());
        $response = $this->httpClient->request('POST', $tokenEndpoint, $this->endpointGuard->requestOptions($tokenEndpoint, $request));

        $result = $response->toArray();

        if (!isset($result['access_token'])) {
            throw new \RuntimeException('No access_token in token response');
        }

        $server->setOauthAccessToken($this->credentials->encryptToken($result['access_token']));
        $server->setOauthRefreshToken($this->credentials->encryptToken($result['refresh_token'] ?? null));
        $server->setOauthTokenExpiresAt(time() + ($result['expires_in'] ?? 3600));
        $this->clearPendingFlow($server);
        $changed = McpServerState::apply($server, McpServerState::OK, null);
        $server->setUpdatedAt(time());
        $this->mapper->update($server);
        $this->checks->record($server->getId(), $changed, time());
    }

    /**
     * RFC 9207 §2.4 as profiled by MCP 2026-07-28 "Authorization Response
     * Validation". A present `iss` must equal the issuer recorded when the
     * request was sent, by simple string comparison (RFC 3986 §6.2.1: no
     * case folding, port, slash or percent-encoding normalization). It may
     * be absent only when the server did not advertise
     * `authorization_response_iss_parameter_supported`. A mismatched
     * response is rejected without acting on its `error`, and leaves the
     * pending flow intact so a forged callback cannot cancel it.
     *
     * @return string The recorded issuer
     */
    private function validateResponseIssuer(McpServer $server, ?string $iss): string {
        $recorded = $server->getOauthFlowIssuer();
        if ($recorded === null || $recorded === '') {
            // A flow started before the issuer was recorded.
            throw new \RuntimeException('No issuer recorded for this sign-in. Sign in again.');
        }

        if ($iss === null) {
            if ($server->getOauthFlowIssRequired() === true) {
                throw new \RuntimeException(
                    'Authorization response without iss from an authorization server that advertises it (RFC 9207 §2.4)'
                );
            }
            return $recorded;
        }

        if ($iss !== $recorded) {
            $this->logger->warning('MCP: rejected an authorization response from an unexpected issuer', [
                'server' => $server->getDisplayName(),
                'expected' => $recorded,
                'iss' => $iss,
            ]);
            throw new \RuntimeException('Authorization response issuer mismatch (RFC 9207 §2.4)');
        }
        return $recorded;
    }

    private function clearPendingFlow(McpServer $server): void {
        $server->setOauthCodeVerifier(null);
        $server->setOauthState(null);
        $server->setOauthFlowIssuer(null);
        $server->setOauthFlowIssRequired(null);
        $server->setUpdatedAt(time());
    }

    /** Token endpoint errors that end the grant (RFC 6749 §5.2). */
    private const TERMINAL_TOKEN_ERRORS = ['invalid_grant', 'invalid_client', 'unauthorized_client'];

    /** How long a process waits for another one's refresh, in microseconds. */
    private const REFRESH_LOCK_WAIT_US = 10_000_000;
    private const REFRESH_LOCK_POLL_US = 100_000;

    /**
     * Refresh the OAuth access token using the refresh token.
     *
     * One token row serves every user and background job, and refresh
     * tokens are single-use (OAuth 2.1 §4.3.1; RFC 9700 §4.14.2: a reused
     * one may revoke the whole grant). So the refresh holds a per-server
     * lock, and a process that waited for it first re-reads the row: when
     * another process already stored a new access token, that one is used
     * instead of spending the refresh token a second time.
     *
     * Only an RFC 6749 §5.2 error that invalidates the grant clears the
     * stored tokens. A timeout, a 5xx or any other failure leaves them in
     * place so the next request can try again.
     *
     * @param bool $rejected The current access token was refused (HTTP 401),
     *                       so refresh even if it has not expired yet
     */
    public function refreshOAuthToken(McpServer $server, bool $rejected = false): void {
        $staleToken = $server->getOauthAccessToken();
        $lockKey = 'aiquila/mcp-oauth-refresh/' . $server->getId();
        $this->acquireRefreshLock($lockKey);
        try {
            if ($this->adoptStoredToken($server, $staleToken, $rejected)) {
                return;
            }
            $this->doRefresh($server);
        } finally {
            try {
                $this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
            } catch (\Throwable $e) {
                $this->logger->warning('MCP: failed to release the token refresh lock', ['error' => $e->getMessage()]);
            }
        }
    }

    private function acquireRefreshLock(string $key): void {
        $waited = 0;
        while (true) {
            try {
                $this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE, 'MCP OAuth token refresh');
                return;
            } catch (LockedException $e) {
                if ($waited >= self::REFRESH_LOCK_WAIT_US) {
                    throw new \RuntimeException('OAuth token refresh is already in progress; try again', 0, $e);
                }
                usleep(self::REFRESH_LOCK_POLL_US);
                $waited += self::REFRESH_LOCK_POLL_US;
            }
        }
    }

    /**
     * Re-read the row under the lock. If another process replaced the token
     * this one started from, copy its tokens over and report true.
     */
    private function adoptStoredToken(McpServer $server, ?string $staleToken, bool $rejected): bool {
        if ($server->getId() === null) {
            return false;
        }
        try {
            $stored = $this->mapper->findById($server->getId());
        } catch (DoesNotExistException $e) {
            throw new \RuntimeException('The MCP server was deleted', 0, $e);
        } catch (\Throwable) {
            return false;
        }
        // The admin changed the URL, signed out, deleted the client or the
        // grant was found invalid while this process waited: the refresh
        // token in memory belongs to a grant that has been dropped (and may
        // have been revoked), and a token for the old resource must not be
        // requested again (RFC 8707 §2).
        if ($stored->getUrl() !== $server->getUrl()
            || ($server->getOauthRefreshToken() !== null && $stored->getOauthRefreshToken() === null)) {
            throw new McpAuthException('The OAuth grant was removed; sign in again');
        }
        $storedToken = $stored->getOauthAccessToken();
        if (!$storedToken || $storedToken === $staleToken) {
            return false;
        }
        if (!$rejected && $this->isTokenExpired($stored)) {
            return false;
        }
        $server->setOauthAccessToken($storedToken);
        $server->setOauthRefreshToken($stored->getOauthRefreshToken());
        $server->setOauthTokenExpiresAt($stored->getOauthTokenExpiresAt());
        return true;
    }

    private function doRefresh(McpServer $server): void {
        $metadata = $this->getOAuthMetadata($server);
        $tokenEndpoint = $metadata['token_endpoint'] ?? null;

        if (!$tokenEndpoint || !$server->getOauthRefreshToken()) {
            $this->markAuthExpired($server);
            throw new McpAuthException('Cannot refresh: missing token endpoint or refresh token');
        }

        try {
            $request = $this->withClientAuth($server, $metadata, [
                'grant_type' => 'refresh_token',
                'refresh_token' => (string)$this->credentials->decryptToken($server->getOauthRefreshToken()),
                'resource' => $this->getResourceUri($server),
            ]);
            $tokenEndpoint = $this->endpointGuard->check((string)$tokenEndpoint, $server->getUrl());
            $response = $this->httpClient->request('POST', $tokenEndpoint, $this->endpointGuard->requestOptions($tokenEndpoint, $request));
            $status = $response->getStatusCode();
            $result = json_decode($response->getContent(false), true);
            $result = is_array($result) ? $result : [];
        } catch (\Throwable $e) {
            // Transport failure: the grant may well be intact.
            throw new \RuntimeException('OAuth token refresh failed: ' . $e->getMessage(), 0, $e);
        }

        if ($status >= 400) {
            $error = is_string($result['error'] ?? null) ? $result['error'] : '';
            if (in_array($error, self::TERMINAL_TOKEN_ERRORS, true)) {
                $this->markAuthExpired($server);
                throw new McpAuthException('OAuth token refresh failed: HTTP ' . $status . ' ' . $error);
            }
            throw new \RuntimeException('OAuth token refresh failed: HTTP ' . $status . ($error !== '' ? ' ' . $error : ''));
        }

        if (!is_string($result['access_token'] ?? null) || $result['access_token'] === '') {
            throw new \RuntimeException('OAuth token refresh failed: no access_token in refresh response');
        }

        $server->setOauthAccessToken($this->credentials->encryptToken($result['access_token']));
        if (is_string($result['refresh_token'] ?? null)) {
            $server->setOauthRefreshToken($this->credentials->encryptToken($result['refresh_token']));
        }
        $server->setOauthTokenExpiresAt(time() + (int)($result['expires_in'] ?? 3600));
        $server->setUpdatedAt(time());
        $this->mapper->update($server);
    }

    public function isTokenExpired(McpServer $server): bool {
        $expiresAt = $server->getOauthTokenExpiresAt();
        if ($expiresAt === null) {
            return true;
        }
        // Refresh when less than 60 seconds remaining
        return time() >= ($expiresAt - 60);
    }

    /**
     * The resource indicator (RFC 8707) the server's tokens are requested for.
     *
     * MCP 2026-07-28 "Resource Parameter Implementation": clients MUST send it
     * on authorization and token requests, whether or not the authorization
     * server supports it, and it MUST be the MCP server's canonical URI. When
     * Protected Resource Metadata is available its `resource` (RFC 9728 §3.3,
     * already checked against the server URL by fetchResourceMetadata()) is
     * the identifier to use. Otherwise the configured URL in canonical form:
     * RFC 8707 §2 requires an absolute URI without a fragment, and the MCP
     * "Canonical Server URI" section a lowercase scheme and host and no
     * trailing slash. Path and query are kept: the most specific URI
     * identifies the server.
     */
    public function getResourceUri(McpServer $server): string {
        $prm = $server->getOauthResourceMetadata();
        $resource = $prm ? (json_decode($prm, true)['resource'] ?? null) : null;
        if (!is_string($resource) || $resource === '') {
            $resource = $server->getUrl();
        }
        return self::canonicalUri($resource);
    }

    /**
     * Lower-case scheme and authority, drop the fragment and the path's
     * trailing slash; keep the query.
     */
    private static function canonicalUri(string $url): string {
        $url = trim($url);
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $url = substr($url, 0, $hash);
        }
        $query = '';
        $q = strpos($url, '?');
        if ($q !== false) {
            $query = substr($url, $q);
            $url = substr($url, 0, $q);
        }
        if (preg_match('#^([A-Za-z][A-Za-z0-9+.-]*://)([^/]*)(.*)$#s', $url, $m)) {
            $url = strtolower($m[1]) . strtolower($m[2]) . rtrim($m[3], '/');
        } else {
            $url = rtrim($url, '/');
        }
        return $query === '?' ? $url : $url . $query;
    }

    public function getOAuthBaseUrl(McpServer $server): string {
        $url = $server->getUrl();
        // Strip /mcp suffix to get the base URL
        if (str_ends_with($url, '/mcp')) {
            return substr($url, 0, -4);
        }
        return $url;
    }

    public function getOAuthMetadata(McpServer $server): array {
        $cached = $server->getOauthMetadata();
        if ($cached) {
            return json_decode($cached, true);
        }
        return $this->discoverOAuth($server);
    }

    private function markAuthExpired(McpServer $server): void {
        $changed = McpServerState::apply($server, McpServerState::AUTH_REQUIRED, 'The sign-in has ended. Sign in again.');
        $server->setOauthAccessToken(null);
        $server->setOauthRefreshToken(null);
        $server->setOauthTokenExpiresAt(null);
        $server->setUpdatedAt(time());
        try {
            $this->mapper->update($server);
            $this->checks->record($server->getId(), $changed, time());
        } catch (\Throwable $e) {
            $this->logger->warning('MCP: failed to mark auth expired', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Revoke the server's grant at its authorization server (RFC 7009).
     *
     * The refresh token goes first: the authorization server SHOULD then
     * also invalidate the access tokens of the same grant (§2.1). The access
     * token is revoked as well, for servers that do not. The request carries
     * the client authentication of the token endpoint (§2.1, RFC 6749 §2.3),
     * using `revocation_endpoint_auth_methods_supported` (RFC 8414 §2).
     *
     * Best effort, and it never throws: without a cached
     * `revocation_endpoint` or on any failure it logs and returns, and the
     * caller drops the tokens locally either way. It only reads the cached
     * metadata, so the server row is never written. It holds the refresh
     * lock and reads the newest tokens from the row, so a refresh racing it
     * cannot leave a newer token behind unrevoked.
     */
    public function revokeOAuthTokens(McpServer $server): void {
        $lockKey = 'aiquila/mcp-oauth-refresh/' . $server->getId();
        $locked = false;
        try {
            $this->acquireRefreshLock($lockKey);
            $locked = true;
        } catch (\Throwable $e) {
            $this->logger->warning('MCP: revoking without the token refresh lock', ['error' => $e->getMessage()]);
        }
        try {
            $this->doRevoke($server);
        } catch (\Throwable $e) {
            $this->logger->warning('MCP: OAuth token revocation failed', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
        } finally {
            if ($locked) {
                try {
                    $this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
                } catch (\Throwable $e) {
                    $this->logger->warning('MCP: failed to release the token refresh lock', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    private function doRevoke(McpServer $server): void {
        $refreshToken = $server->getOauthRefreshToken();
        $accessToken = $server->getOauthAccessToken();
        if ($server->getId() !== null) {
            try {
                $stored = $this->mapper->findById($server->getId());
                // The row holds the newest tokens unless it moved elsewhere.
                if ($stored->getUrl() === $server->getUrl()) {
                    $refreshToken = $stored->getOauthRefreshToken() ?? $refreshToken;
                    $accessToken = $stored->getOauthAccessToken() ?? $accessToken;
                }
            } catch (\Throwable) {
                // Deleted already: revoke what the caller holds.
            }
        }

        $tokens = [];
        foreach (['refresh_token' => $refreshToken, 'access_token' => $accessToken] as $hint => $encrypted) {
            $token = $encrypted !== null ? $this->credentials->decryptToken($encrypted) : null;
            if (is_string($token) && $token !== '') {
                $tokens[$hint] = $token;
            }
        }
        if ($tokens === []) {
            return;
        }

        $cached = $server->getOauthMetadata();
        $metadata = $cached ? json_decode($cached, true) : null;
        $metadata = is_array($metadata) ? $metadata : [];
        $endpoint = $metadata['revocation_endpoint'] ?? null;
        if (!is_string($endpoint) || $endpoint === '' || (string)$server->getOauthClientId() === '') {
            $this->logger->info('MCP: the authorization server offers no token revocation; tokens dropped locally', [
                'server' => $server->getDisplayName(),
            ]);
            return;
        }
        try {
            $endpoint = $this->endpointGuard->check($endpoint, $server->getUrl());
        } catch (UnsafeEndpointException $e) {
            $this->logger->warning('MCP: refused to send tokens to the revocation endpoint; tokens dropped locally', [
                'server' => $server->getDisplayName(),
                'error' => $e->getMessage(),
            ]);
            return;
        }
        // RFC 8414 §2: client_secret_basic when the list is omitted.
        $methods = $metadata['revocation_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $authMetadata = ['token_endpoint_auth_methods_supported' => is_array($methods) ? $methods : ['client_secret_basic']];

        foreach ($tokens as $hint => $token) {
            $request = $this->withClientAuth($server, $authMetadata, [
                'token' => $token,
                'token_type_hint' => $hint,
            ]);
            $response = $this->httpClient->request('POST', $endpoint, $this->endpointGuard->requestOptions($endpoint, $request));
            $status = $response->getStatusCode();
            // §2.2: 200 also for a token that was already invalid.
            if ($status !== 200) {
                $result = json_decode($response->getContent(false), true);
                $error = is_array($result) && is_string($result['error'] ?? null) ? ' ' . $result['error'] : '';
                $this->logger->warning('MCP: the authorization server refused to revoke a token', [
                    'server' => $server->getDisplayName(),
                    'token_type_hint' => $hint,
                    'status' => $status . $error,
                ]);
            }
        }
    }

    /**
     * Drop the grant: the active client, its tokens and any pending sign-in.
     * The server's configuration (static client, registration token,
     * discovered metadata) is left alone.
     */
    public static function clearOAuthGrant(McpServer $server): void {
        $server->setOauthClientId(null);
        $server->setOauthClientIssuer(null);
        $server->setOauthAccessToken(null);
        $server->setOauthRefreshToken(null);
        $server->setOauthTokenExpiresAt(null);
        $server->setOauthCodeVerifier(null);
        $server->setOauthState(null);
        $server->setOauthFlowIssuer(null);
        $server->setOauthFlowIssRequired(null);
    }

    /**
     * Clear all OAuth fields from a server entity.
     */
    public function clearOAuthFields(McpServer $server): void {
        self::clearOAuthGrant($server);
        $server->setOauthStaticClientId(null);
        $server->setOauthStaticClientSecret(null);
        $server->setOauthMetadata(null);
        $server->setOauthResourceMetadata(null);
        $server->setOauthScope(null);
        $server->setOauthRegistrationToken(null);
    }
}
