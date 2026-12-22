<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\McpEndpointGuard;
use OCA\AIquila\Service\UnsafeEndpointException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class McpEndpointGuardTest extends TestCase {
    private const MCP = 'https://mcp.example/mcp';

    /**
     * @param array<string, list<string>> $dns
     */
    private function guard(array $dns = [], bool $allowLocal = false): McpEndpointGuard {
        $config = $this->createStub(IConfig::class);
        $config->method('getSystemValueBool')->willReturnCallback(
            fn(string $key, bool $default = false) => $key === 'allow_local_remote_servers' ? $allowLocal : $default
        );
        return new class($config, $dns) extends McpEndpointGuard {
            /** @param array<string, list<string>> $dns */
            public function __construct(IConfig $config, private array $dns) {
                parent::__construct($config);
            }

            protected function resolve(string $host): array {
                return $this->dns[$host] ?? [];
            }
        };
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function addressProvider(): iterable {
        yield 'public IPv4' => ['93.184.215.14', true];
        yield 'public IPv6' => ['2606:4700:4700::1111', true];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'loopback range' => ['127.8.9.10', false];
        yield 'unspecified' => ['0.0.0.0', false];
        yield 'RFC 1918 10/8' => ['10.0.0.5', false];
        yield 'RFC 1918 172.16/12' => ['172.20.1.1', false];
        yield 'RFC 1918 192.168/16' => ['192.168.1.20', false];
        yield 'link-local / cloud metadata' => ['169.254.169.254', false];
        yield 'shared address space 100.64/10' => ['100.64.0.1', false];
        yield 'documentation' => ['203.0.113.7', false];
        yield 'IPv6 loopback' => ['::1', false];
        yield 'IPv6 link-local' => ['fe80::1', false];
        yield 'IPv6 unique local' => ['fd00::1', false];
        yield 'IPv4-mapped loopback' => ['::ffff:127.0.0.1', false];
        yield 'IPv4-mapped metadata' => ['::FFFF:169.254.169.254', false];
        yield 'IPv4-mapped loopback in hex' => ['::ffff:7f00:1', false];
        yield 'IPv4-compatible loopback' => ['::7f00:1', false];
        yield 'NAT64 metadata' => ['64:ff9b::a9fe:a9fe', false];
        yield 'NAT64 public' => ['64:ff9b::5db8:d70e', true];
        yield 'NAT64 local-use prefix' => ['64:ff9b:1::5db8:d70e', false];
        yield 'IPv4 multicast' => ['224.0.0.1', false];
        yield 'IPv6 multicast' => ['ff02::1', false];
        yield 'IPv6 site-local' => ['fec0::1', false];
        yield 'not an address' => ['example.com', false];
        yield 'IPv4-mapped public' => ['::ffff:93.184.215.14', true];
    }

    #[DataProvider('addressProvider')]
    public function testIsGlobal(string $address, bool $global): void {
        $this->assertSame($global, McpEndpointGuard::isGlobal($address));
    }

    public function testAPublicNamePassesAndIsPinned(): void {
        $guard = $this->guard(['auth.example' => ['93.184.215.14']]);

        $url = $guard->check('https://auth.example/token', self::MCP);

        $this->assertSame('https://auth.example/token', $url);
        $this->assertSame(
            ['headers' => ['X' => 'y'], 'max_redirects' => 0, 'resolve' => ['auth.example' => '93.184.215.14']],
            $guard->requestOptions($url, ['headers' => ['X' => 'y']])
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function refusedUrlProvider(): iterable {
        yield 'loopback literal' => ['http://127.0.0.1:8080/token'];
        yield 'IPv6 loopback literal' => ['http://[::1]/token'];
        yield 'metadata service' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'private name' => ['https://idp.internal/token'];
        yield 'unresolvable name' => ['https://nowhere.example/token'];
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'gopher scheme' => ['gopher://auth.example/'];
        yield 'relative' => ['/token'];
        yield 'userinfo' => ['https://user:pass@auth.example/token'];
    }

    #[DataProvider('refusedUrlProvider')]
    public function testRefused(string $url): void {
        $guard = $this->guard(['idp.internal' => ['10.0.0.5'], 'auth.example' => ['93.184.215.14']]);

        $this->expectException(UnsafeEndpointException::class);
        $guard->check($url, self::MCP);
    }

    /** @return iterable<string, array{0: string}> */
    public static function rewrittenHostProvider(): iterable {
        yield 'percent-encoded letter' => ['%6cocalhost'];
        yield 'percent-encoded dot' => ['a%2eauth.example'];
        yield 'percent-encoded trailing dot' => ['127.0.0.1%2e'];
        yield 'trailing dot' => ['auth.example.'];
        yield 'compatibility letter' => ["\u{24DB}ocalhost"];
        yield 'ideographic full stop' => ["127\u{3002}0\u{3002}0\u{3002}1"];
        yield 'soft hyphen' => ["loc\u{AD}alhost"];
        yield 'short IPv4 form' => ['127.1'];
        yield 'decimal IPv4 form' => ['2130706433'];
        yield 'hexadecimal IPv4 form' => ['0x7f.0.0.0x1'];
        yield 'leading hyphen' => ['-auth.example'];
    }

    /**
     * The client or curl may connect to another name than the one resolved
     * and pinned, so a public answer for the name as written proves nothing.
     */
    #[DataProvider('rewrittenHostProvider')]
    public function testAHostTheClientMayRewriteIsRefused(string $host): void {
        $public = ['93.184.215.14'];
        $guard = $this->guard([$host => $public, rtrim($host, '.') => $public]);

        $this->expectException(UnsafeEndpointException::class);
        $this->expectExceptionMessageIsOrContains('plain ASCII name');
        $guard->check('https://' . $host . '/token', self::MCP);
    }

    public function testAPunycodeNamePassesAndIsPinned(): void {
        $guard = $this->guard(['xn--bcher-kva.example' => ['93.184.215.14']]);

        $url = $guard->check('https://XN--bcher-kva.example/token', self::MCP);

        $this->assertSame(['xn--bcher-kva.example' => '93.184.215.14'], $guard->requestOptions($url)['resolve']);
    }

    public function testACredentialIsNotEchoedInTheError(): void {
        try {
            $this->guard()->check('https://user:s3cret@auth.example/token', self::MCP);
            $this->fail('expected a refusal');
        } catch (UnsafeEndpointException $e) {
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    /** Same host as the configured MCP URL, compared as a host: case, brackets and a trailing dot do not matter. */
    public function testTheConfiguredHostPassesWithoutResolution(): void {
        $guard = $this->guard();

        $this->assertSame('http://LOCALHOST.:3339/token', $guard->check('http://LOCALHOST.:3339/token', 'http://localhost:3339/mcp'));
        $this->assertSame('http://[::1]:9/t', $guard->check('http://[::1]:9/t', 'http://[::1]:3339/mcp'));
        $this->assertArrayNotHasKey('resolve', $guard->requestOptions('http://localhost:3339/token'));
    }

    public function testAllowLocalRemoteServersLiftsTheRestriction(): void {
        $guard = $this->guard(['idp.internal' => ['10.0.0.5']], allowLocal: true);

        $this->assertSame('https://idp.internal/token', $guard->check('https://idp.internal/token', self::MCP));
    }

    public function testAllowLocalRemoteServersStillRefusesOtherSchemes(): void {
        $this->expectException(UnsafeEndpointException::class);
        $this->guard(allowLocal: true)->check('file:///etc/passwd', self::MCP);
    }

    public function testAPublicIpLiteralPassesWithoutAPin(): void {
        $guard = $this->guard();

        $guard->check('https://93.184.215.14/token', self::MCP);

        $this->assertSame(['max_redirects' => 0], $guard->requestOptions('https://93.184.215.14/token'));
    }

    /**
     * A client that redirects as $redirects says and answers 200 elsewhere.
     *
     * @param array<string, array{0: int, 1: string}> $redirects URL => status, Location
     * @param list<array{method: string, url: string, options: array<string, mixed>}> $seen
     */
    private function redirectingClient(array $redirects, array &$seen): MockHttpClient {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($redirects, &$seen): MockResponse {
            $seen[] = ['method' => $method, 'url' => $url, 'options' => $options];
            if (!isset($redirects[$url])) {
                return new MockResponse('ok');
            }
            [$status, $location] = $redirects[$url];
            return new MockResponse('', ['http_code' => $status, 'response_headers' => ['location' => $location]]);
        });
    }

    /** @return iterable<string, array{0: string, 1: int, 2: string}> */
    public static function internalRedirectProvider(): iterable {
        yield 'POST 307 to loopback' => ['POST', 307, 'http://127.0.0.1:8080/admin'];
        yield 'POST 308 to a private name' => ['POST', 308, 'https://idp.internal/'];
        yield 'POST 307 to another scheme' => ['POST', 307, 'file:///etc/passwd'];
        yield 'HEAD 302 to the metadata service' => ['HEAD', 302, 'http://169.254.169.254/'];
        yield 'scheme-relative' => ['POST', 307, '//127.0.0.1/'];
    }

    #[DataProvider('internalRedirectProvider')]
    public function testARedirectToAnInternalAddressIsNotFollowed(string $method, int $status, string $location): void {
        $seen = [];
        $client = $this->redirectingClient([self::MCP => [$status, $location]], $seen);

        try {
            $this->guard(['idp.internal' => ['10.0.0.5']])->request($client, $method, self::MCP);
            $this->fail('expected a refusal');
        } catch (UnsafeEndpointException) {
            $this->assertCount(1, $seen);
        }
    }

    public function testARedirectOnTheSameServerKeepsMethodBodyAndCredentials(): void {
        $seen = [];
        $client = $this->redirectingClient([self::MCP => [307, '/mcp/']], $seen);

        $response = $this->guard()->request($client, 'POST', self::MCP, ['headers' => ['Authorization' => 'Bearer t'], 'body' => 'message']);

        $this->assertSame('ok', $response->getContent());
        $this->assertSame(['POST', 'https://mcp.example/mcp/', 'message'], [$seen[1]['method'], $seen[1]['url'], $seen[1]['options']['body']]);
        $this->assertContains('Authorization: Bearer t', $seen[1]['options']['headers']);
    }

    public function testARedirectToAnotherPublicServerIsPinnedAndGetsNoCredentials(): void {
        $seen = [];
        $client = $this->redirectingClient([self::MCP => [308, 'https://new.example/mcp']], $seen);

        $this->guard(['new.example' => ['93.184.215.14']])
            ->request($client, 'POST', self::MCP, ['headers' => ['Authorization' => 'Bearer t', 'Accept' => 'application/json']]);

        $this->assertSame('https://new.example/mcp', $seen[1]['url']);
        $this->assertSame(['new.example' => '93.184.215.14'], $seen[1]['options']['resolve']);
        $this->assertNotContains('Authorization: Bearer t', $seen[1]['options']['headers']);
        $this->assertContains('Accept: application/json', $seen[1]['options']['headers']);
    }

    public function testARedirectThatWouldTurnAPostIntoAGetIsAnError(): void {
        $seen = [];
        $client = $this->redirectingClient([self::MCP => [302, 'https://user:s3cret@new.example/mcp?q=1']], $seen);

        try {
            $this->guard()->request($client, 'POST', self::MCP);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 302', $e->getMessage());
            $this->assertStringContainsString('https://new.example/mcp', $e->getMessage());
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
            $this->assertCount(1, $seen);
        }
    }

    public function testARedirectLoopEnds(): void {
        $seen = [];
        $client = $this->redirectingClient([self::MCP => [307, self::MCP]], $seen);

        try {
            $this->guard()->request($client, 'POST', self::MCP);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('too many times', $e->getMessage());
            $this->assertCount(6, $seen);
        }
    }
}
