<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCP\IConfig;

/**
 * Vets the URLs an MCP server hands Nextcloud before Nextcloud requests them.
 *
 * OAuth discovery takes endpoint URLs from the remote side: the
 * `resource_metadata` of a WWW-Authenticate challenge, the
 * `authorization_servers` of the protected resource metadata (RFC 9728), and
 * the `token_endpoint`, `registration_endpoint` and `revocation_endpoint` of
 * the authorization server metadata (RFC 8414). Requesting those unchecked
 * lets any MCP server an admin adds make Nextcloud send requests into its own
 * network (SSRF, CWE-918). RFC 9728 §7.7 and RFC 8414 §6 leave that defence to
 * the client.
 *
 * A URL passes when:
 *  - it is an absolute http(s) URL with no userinfo, and
 *  - its host is the host of the MCP server URL the admin configured (a host
 *    the admin chose, internal or not), or it resolves only to global
 *    addresses, or the Nextcloud system config `allow_local_remote_servers`
 *    is true (the switch Nextcloud's own HTTP client honours for the same
 *    question).
 *
 * A URL that passed on resolution is pinned to the addresses that were
 * checked, so a second DNS answer cannot move the connection elsewhere
 * (DNS rebinding). Redirects are not followed automatically; a caller that
 * follows one checks the next URL again.
 */
class McpEndpointGuard {
    /** @var array<string, string> host => address it was checked against */
    private array $pins = [];

    public function __construct(
        private IConfig $config,
    ) {
    }

    /**
     * Return $url if Nextcloud may request it on behalf of the MCP server at
     * $configuredUrl, or throw.
     *
     * @psalm-taint-escape ssrf
     * @throws UnsafeEndpointException
     */
    public function check(string $url, string $configuredUrl): string {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeEndpointException('Not an absolute URL: ' . $url);
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new UnsafeEndpointException('Only http and https endpoints are allowed: ' . $url);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeEndpointException('Endpoint URLs must not carry credentials: ' . self::redact($parts));
        }

        $host = self::normalizeHost($parts['host']);
        if ($this->config->getSystemValueBool('allow_local_remote_servers', false)) {
            return $url;
        }
        $configuredHost = parse_url($configuredUrl, PHP_URL_HOST);
        if (is_string($configuredHost) && self::normalizeHost($configuredHost) === $host) {
            return $url;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
        if ($addresses === []) {
            throw new UnsafeEndpointException('The endpoint host does not resolve: ' . $host);
        }
        foreach ($addresses as $address) {
            if (!self::isGlobal($address)) {
                throw new UnsafeEndpointException(
                    'The endpoint ' . $host . ' resolves to a non-public address (' . $address . '). '
                    . 'Set allow_local_remote_servers in config.php to allow it.'
                );
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $this->pins[$host] = $addresses[0];
        }
        return $url;
    }

    /**
     * HTTP client options for a request to a URL check() passed: the address
     * it was checked against, and no automatic redirects.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function requestOptions(string $url, array $options = []): array {
        $options['max_redirects'] = 0;
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host)) {
            $host = self::normalizeHost($host);
            if (isset($this->pins[$host])) {
                $options['resolve'] = [$host => $this->pins[$host]];
            }
        }
        return $options;
    }

    /**
     * Every IPv4 and IPv6 address $host resolves to. Overridable for tests.
     *
     * @return list<string>
     */
    protected function resolve(string $host): array {
        $addresses = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }

    /**
     * Whether an address is globally routable: not private, loopback,
     * link-local (cloud metadata services sit at 169.254.169.254), shared
     * (100.64/10), documentation, multicast or otherwise reserved, per the
     * IANA special-purpose registries PHP's FILTER_FLAG_GLOBAL_RANGE follows.
     * An IPv4-mapped IPv6 address is judged by its IPv4 address.
     */
    public static function isGlobal(string $address): bool {
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $address, $m)) {
            $address = $m[1];
        }
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /** Lower-cased host without IPv6 brackets or a trailing dot. */
    private static function normalizeHost(string $host): string {
        return rtrim(strtolower(trim($host, '[]')), '.');
    }

    /** @param array<string, int|string> $parts */
    private static function redact(array $parts): string {
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    }
}
