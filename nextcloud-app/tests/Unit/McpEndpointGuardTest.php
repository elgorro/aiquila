<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\McpEndpointGuard;
use OCA\AIquila\Service\UnsafeEndpointException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
}
