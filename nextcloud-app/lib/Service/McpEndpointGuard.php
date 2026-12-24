<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCP\IConfig;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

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
 * the client. A redirect of an ordinary request to the MCP server is such a
 * URL too: request() vets it.
 *
 * A URL passes when:
 *  - it is an absolute http(s) URL with no userinfo, and
 *  - its host is the host of the MCP server URL the admin configured (a host
 *    the admin chose, internal or not), or it resolves only to global
 *    addresses, or the Nextcloud system config `allow_local_remote_servers`
 *    is true (the switch Nextcloud's own HTTP client honours for the same
 *    question).
 *
 * A host that has to be resolved must be a plain ASCII name: no percent
 * encoding, no Unicode (an IDN has to come in its xn-- form), no trailing dot
 * and no number as the last label (curl reads 127.1 as 127.0.0.1). The HTTP
 * client or curl may rewrite those, and would then connect to another name
 * than the one checked and pinned here.
 *
 * A URL that passed on resolution is pinned to the addresses that were
 * checked, so a second DNS answer cannot move the connection elsewhere
 * (DNS rebinding). Redirects are not followed automatically; a caller that
 * follows one checks the next URL again.
 */
class McpEndpointGuard {
    /** Redirects request() follows. */
    private const MAX_REDIRECTS = 5;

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

        $isAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$isAddress && !self::isPlainName($parts['host'])) {
            throw new UnsafeEndpointException(
                'The endpoint host must be a plain ASCII name without percent-encoding, a trailing dot or a numeric last label: ' . $parts['host']
            );
        }

        $addresses = $isAddress ? [$host] : $this->resolve($host);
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
        if (!$isAddress) {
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
     * Send a request to the MCP server URL the admin configured. That URL is
     * requested as it is; every redirect target goes through check() first.
     *
     * Only redirects that keep the method are followed. After a 301, 302 or
     * 303 the client would repeat a POST as a GET (RFC 9110 §15.4), which
     * loses the message, so that is an error that names the new address.
     * Credentials go to the configured origin only.
     *
     * @param array<string, mixed> $options `headers` keyed by name
     * @throws UnsafeEndpointException for a redirect target that is refused
     * @throws McpRedirectException for a redirect that would lose the message
     * @throws \RuntimeException for too many redirects
     */
    public function request(HttpClientInterface $client, string $method, string $configuredUrl, array $options = []): ResponseInterface {
        $url = $configuredUrl;
        for ($hop = 0; ; $hop++) {
            $response = $client->request($method, $url, $this->requestOptions($url, $options));
            $status = $response->getStatusCode();
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $location = $response->getHeaders(false)['location'][0] ?? null;
            if (!is_string($location) || $location === '') {
                return $response;
            }
            $response->cancel();
            $target = McpClientService::resolveReference($url, $location);
            if ($method !== 'HEAD' && $status < 307) {
                $address = self::displayUrl($target);
                throw new McpRedirectException(
                    'HTTP ' . $status . ': the MCP server redirects to another address. If you trust it, enter that address as the server URL: ' . ($address ?? '(not a valid URL)'),
                    $address,
                );
            }
            if ($hop >= self::MAX_REDIRECTS) {
                throw new \RuntimeException('The MCP server redirects too many times');
            }
            $url = $this->check($target, $configuredUrl);
            if (self::origin($url) !== self::origin($configuredUrl)) {
                $options['headers'] = array_filter(
                    (array)($options['headers'] ?? []),
                    static fn (int|string $name): bool => !in_array(strtolower((string)$name), ['authorization', 'cookie'], true),
                    ARRAY_FILTER_USE_KEY,
                );
            }
        }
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
     * An IPv4-mapped IPv6 address, and one with the NAT64 prefix 64:ff9b::/96
     * (RFC 6052 §2.1), is judged by the IPv4 address in it. Other IPv6
     * addresses must be global unicast, 2000::/3 (RFC 4291 §2.4, IANA): that
     * leaves out multicast, site-local, IPv4-compatible and the local-use
     * NAT64 prefix 64:ff9b:1::/48 (RFC 8215). The PHP filter lets those
     * through, and IPv4 multicast (224.0.0.0/4) as well.
     */
    public static function isGlobal(string $address): bool {
        $bytes = filter_var($address, FILTER_VALIDATE_IP) !== false ? inet_pton($address) : false;
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 16) {
            $prefix = bin2hex(substr($bytes, 0, 12));
            if ($prefix === '00000000000000000000ffff' || $prefix === '0064ff9b0000000000000000') {
                $address = (string)inet_ntop(substr($bytes, 12));
                $bytes = substr($bytes, 12);
            } elseif ((ord($bytes[0]) & 0xE0) !== 0x20) {
                return false;
            }
        }
        if (strlen($bytes) === 4 && ord($bytes[0]) >= 224) {
            return false;
        }
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /** Whether the HTTP client and curl use $host as it is written, apart from its case. */
    private static function isPlainName(string $host): bool {
        return preg_match('/^[a-z0-9_](?:[a-z0-9_.-]*[a-z0-9_-])?$/iD', $host) === 1
            && preg_match('/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/iD', $host) !== 1;
    }

    /** Lower-cased host without IPv6 brackets or a trailing dot. */
    private static function normalizeHost(string $host): string {
        return rtrim(strtolower(trim($host, '[]')), '.');
    }

    /** Scheme, host and port of a URL, for comparison. */
    private static function origin(string $url): string {
        $parts = parse_url($url);
        $parts = is_array($parts) ? $parts : [];
        $scheme = strtolower($parts['scheme'] ?? '');
        return $scheme . '://' . strtolower($parts['host'] ?? '') . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * A URL from the remote side for a message to the admin, without
     * credentials, query or fragment. Null unless it is an absolute http(s) URL.
     */
    public static function displayUrl(string $url): ?string {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        return self::redact($parts);
    }

    /** @param array<string, int|string> $parts */
    private static function redact(array $parts): string {
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    }
}
