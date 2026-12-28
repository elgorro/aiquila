<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCA\AIquila\Db\McpServer;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The states an MCP server can be in, and how a failure maps to one.
 *
 * The state is kept in `last_status`; null there means "not checked yet".
 */
final class McpServerState {
    public const OK = 'ok';
    /** Overall only: no server is added, or all are disabled. */
    public const NOT_CONFIGURED = 'not_configured';
    /** Answers, but with an error or without tools. */
    public const DEGRADED = 'degraded';
    /** Needs a (new) sign-in or token. */
    public const AUTH_REQUIRED = 'auth_required';
    /** The host or its proxy answers, the MCP server behind it does not. */
    public const NOT_RUNNING = 'not_running';
    /** No answer: name not found, timeout, no route or TLS failure. */
    public const UNREACHABLE = 'unreachable';

    /** The documentation of these states. */
    public const DOCS_URL = 'https://github.com/elgorro/aiquila/blob/main/docs/connectivity.md#mcp-server-status';

    /** Server states, least severe first. */
    private const SEVERITY = [self::OK, self::DEGRADED, self::AUTH_REQUIRED, self::NOT_RUNNING, self::UNREACHABLE];

    private const MAX_ERROR_LENGTH = 1000;

    public static function fromError(\Throwable $error): string {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof McpAuthException) {
                return self::AUTH_REQUIRED;
            }
            if ($e instanceof McpTransportException) {
                return $e->kind === McpTransportException::REFUSED ? self::NOT_RUNNING : self::UNREACHABLE;
            }
            if ($e instanceof TransportExceptionInterface) {
                return self::UNREACHABLE;
            }
            $status = match (true) {
                $e instanceof McpHttpException => $e->status,
                $e instanceof McpRpcException => $e->getHttpStatus(),
                default => null,
            };
            if ($status === 401) {
                return self::AUTH_REQUIRED;
            }
            // A JSON-RPC body comes from an MCP server, so that one runs.
            if ($e instanceof McpHttpException
                && (in_array($status, [502, 503, 504], true) || self::isTraefikNotFound($e))) {
                return self::NOT_RUNNING;
            }
        }
        return self::DEGRADED;
    }

    /**
     * Traefik drops the route of a container that is stopped or unhealthy
     * and then answers 404 with this body, not 502.
     */
    private static function isTraefikNotFound(McpHttpException $e): bool {
        return $e->status === 404 && trim($e->body) === '404 page not found';
    }

    /**
     * Whether a failed tool call says something about the server. A slow or
     * failing tool does not: only the grant and the connection do.
     */
    public static function isServerFailure(\Throwable $error): bool {
        if ($error instanceof McpTransportException) {
            return $error->isDefinite();
        }
        if ($error instanceof McpHttpException && $error->status === 504) {
            return false;
        }
        return in_array(self::fromError($error), [self::AUTH_REQUIRED, self::NOT_RUNNING], true);
    }

    /**
     * The most severe of the given server states.
     *
     * @param list<string> $states
     */
    public static function worst(array $states): string {
        if ($states === []) {
            return self::NOT_CONFIGURED;
        }
        $worst = 0;
        foreach ($states as $state) {
            $rank = array_search($state, self::SEVERITY, true);
            // A value this version does not know is no proof of health.
            $worst = max($worst, $rank === false ? 1 : $rank);
        }
        return self::SEVERITY[$worst];
    }

    /** Set the state on the entity. `status_since` moves only when the state changes. */
    public static function apply(McpServer $server, string $state, ?string $error, int $now): void {
        if ($server->getLastStatus() !== $state || $server->getStatusSince() === null) {
            $server->setStatusSince($now);
        }
        $server->setLastStatus($state);
        // The text can hold a proxy's whole error page, in any encoding.
        $server->setLastError($error === null ? null : mb_substr(mb_scrub($error, 'UTF-8'), 0, self::MAX_ERROR_LENGTH, 'UTF-8'));
        $server->setLastCheckedAt($now);
    }

    /** Forget the state, because it was measured with other settings. */
    public static function reset(McpServer $server): void {
        $server->setLastStatus(null);
        $server->setLastError(null);
        $server->setStatusSince(null);
        $server->setLastCheckedAt(null);
        $server->setToolCount(null);
    }
}
