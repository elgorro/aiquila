<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Controller\McpServerController;
use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\McpClientService;
use OCA\AIquila\Service\McpSignInException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class McpServerControllerTest extends TestCase {
    private McpServerMapper $mapper;
    private McpClientService $mcpClient;
    private CredentialService $credentials;
    private McpServerController $controller;
    private IRequest $request;

    protected function setUp(): void {
        $this->request = $this->createStub(IRequest::class);
        $this->mapper = $this->createStub(McpServerMapper::class);
        $this->mcpClient = $this->createStub(McpClientService::class);
        $this->credentials = $this->createStub(CredentialService::class);

        // Default: encryptToken returns a fixed encrypted value
        $this->credentials->method('encryptToken')
            ->willReturnCallback(fn(?string $v) => $v !== null && $v !== '' ? 'encrypted:' . $v : $v);

        // Mirror image of the encrypt mock above.
        $this->credentials->method('decryptToken')
            ->willReturnCallback(fn(?string $v) => is_string($v) && str_starts_with($v, 'encrypted:')
                ? substr($v, strlen('encrypted:'))
                : $v);

        $this->controller = new McpServerController(
            'aiquila',
            $this->request,
            $this->mapper,
            $this->mcpClient,
            $this->credentials,
            $this->createStub(\Psr\Log\LoggerInterface::class),
            $this->urlGenerator(), $this->checks()
        );
    }

    /** @var list<int> */
    private array $forgotten = [];

    private function checks(): McpServerCheckMapper {
        $checks = $this->createStub(McpServerCheckMapper::class);
        $checks->method('forget')->willReturnCallback(function (int $id): void {
            $this->forgotten[] = $id;
        });
        return $checks;
    }

    private function urlGenerator(): IURLGenerator {
        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
            fn(string $route, array $args) => 'https://nc.example/' . $route . '?' . http_build_query($args)
        );
        return $urlGenerator;
    }

    /** A failure returns to the settings page with a log reference and nothing else, and is throttled. */
    private function assertFailedSignIn(RedirectResponse $response): void {
        $this->assertMatchesRegularExpression(
            '~^https://nc\.example/settings\.AdminSettings\.index\?section=aiquila&mcpOauth=failed&mcpOauthRef=[0-9a-f]{8}#mcp$~',
            $response->getRedirectURL()
        );
        $this->assertTrue($response->isThrottled());
    }

    private function makeServer(int $id = 1): McpServer {
        $server = new McpServer();
        $ref = new \ReflectionClass($server);
        $parent = $ref->getParentClass();
        $idProp = $parent->getProperty('id');
        $idProp->setValue($server, $id);

        $server->setDisplayName('Test MCP');
        $server->setUrl('http://localhost:3339/mcp');
        $server->setAuthType('none');
        $server->setIsEnabled(true);
        $server->setCreatedAt(time());
        $server->setUpdatedAt(time());
        return $server;
    }

    public function testIndexReturnsAllServers(): void {
        $server = $this->makeServer();
        $this->mapper->method('findAll')->willReturn([$server]);

        $response = $this->controller->index();
        $data = $response->getData();

        $this->assertEquals(200, $response->getStatus());
        $this->assertCount(1, $data);
        $this->assertEquals('Test MCP', $data[0]['display_name']);
    }

    public function testIndexMasksAuthToken(): void {
        $server = $this->makeServer();
        $server->setAuthType('bearer');
        $server->setAuthToken('encrypted:super-secret-token-12345');
        $this->mapper->method('findAll')->willReturn([$server]);

        $response = $this->controller->index();
        $data = $response->getData();

        $this->assertEquals('****', $data[0]['auth_token_masked']);
    }

    public function testCreateValidatesRequired(): void {
        $response = $this->controller->create('', '', 'none', '');
        $this->assertEquals(400, $response->getStatus());
    }

    public function testCreateValidatesAuthType(): void {
        $response = $this->controller->create('Test', 'http://example.com', 'invalid', '');
        $this->assertEquals(400, $response->getStatus());
    }

    public function testCreateSuccess(): void {
        $this->mapper->method('insert')->willReturnCallback(function (McpServer $s) {
            $ref = new \ReflectionClass($s);
            $parent = $ref->getParentClass();
            $idProp = $parent->getProperty('id');
            $idProp->setValue($s, 1);
            return $s;
        });

        $response = $this->controller->create('My MCP', 'http://localhost:3339/mcp', 'none', '');
        $data = $response->getData();

        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('My MCP', $data['display_name']);
    }

    public function testCreateBearerEncryptsToken(): void {
        $this->mapper->method('insert')->willReturnCallback(function (McpServer $s) {
            // Verify the token was encrypted before insert
            $this->assertEquals('encrypted:my-token', $s->getAuthToken());
            $ref = new \ReflectionClass($s);
            $parent = $ref->getParentClass();
            $idProp = $parent->getProperty('id');
            $idProp->setValue($s, 1);
            return $s;
        });

        $response = $this->controller->create('My MCP', 'http://localhost:3339/mcp', 'bearer', 'my-token');
        $this->assertEquals(200, $response->getStatus());
    }

    /**
     * Regression (#457): a gated registration endpoint needs an RFC 7591 initial
     * access token, which only makes sense for oauth2 servers.
     */
    public function testCreateOauth2EncryptsRegistrationToken(): void {
        $this->mapper->method('insert')->willReturnCallback(function (McpServer $s) {
            $this->assertEquals('encrypted:reg-secret', $s->getOauthRegistrationToken());
            $this->assertNull($s->getAuthToken());
            $ref = new \ReflectionClass($s);
            $idProp = $ref->getParentClass()->getProperty('id');
            $idProp->setValue($s, 1);
            return $s;
        });

        $response = $this->controller->create('My MCP', 'http://localhost:3339/mcp', 'oauth2', '', 'reg-secret');
        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('****', $response->getData()['registration_token_masked']);
    }

    public function testCreateBearerIgnoresRegistrationToken(): void {
        $this->mapper->method('insert')->willReturnCallback(function (McpServer $s) {
            $this->assertNull($s->getOauthRegistrationToken());
            $ref = new \ReflectionClass($s);
            $idProp = $ref->getParentClass()->getProperty('id');
            $idProp->setValue($s, 1);
            return $s;
        });

        $response = $this->controller->create('My MCP', 'http://localhost:3339/mcp', 'bearer', 'tok', 'reg-secret');
        $this->assertEquals(200, $response->getStatus());
        $this->assertNull($response->getData()['registration_token_masked']);
    }

    /**
     * A client registered under the old token is worthless once the token
     * changes, so the registration has to be dropped and redone.
     */
    public function testUpdateChangedRegistrationTokenClearsRegistration(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthRegistrationToken('encrypted:old-secret');
        $server->setOauthClientId('client-abc');
        $server->setOauthAccessToken('encrypted:access');
        $server->setOauthRefreshToken('encrypted:refresh');
        $server->setOauthTokenExpiresAt(time() + 3600);
        $this->mapper->method('findById')->willReturn($server);

        $response = $this->controller->update(1, '', '', '', '', 'new-secret');

        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('encrypted:new-secret', $server->getOauthRegistrationToken());
        $this->assertNull($server->getOauthClientId());
        $this->assertNull($server->getOauthAccessToken());
        $this->assertNull($server->getOauthRefreshToken());
        $this->assertNull($server->getOauthTokenExpiresAt());
    }

    public function testUpdateWithoutRegistrationTokenKeepsIt(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthRegistrationToken('encrypted:old-secret');
        $server->setOauthClientId('client-abc');
        $this->mapper->method('findById')->willReturn($server);

        $response = $this->controller->update(1, 'Renamed');

        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('encrypted:old-secret', $server->getOauthRegistrationToken());
        $this->assertEquals('client-abc', $server->getOauthClientId());
    }

    public function testUpdateEmptyRegistrationTokenClearsIt(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthRegistrationToken('encrypted:old-secret');
        $this->mapper->method('findById')->willReturn($server);

        $response = $this->controller->update(1, '', '', '', '', '');

        $this->assertEquals(200, $response->getStatus());
        $this->assertNull($server->getOauthRegistrationToken());
    }

    public function testDestroyNotFound(): void {
        $this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));

        $response = $this->controller->destroy(999);
        $this->assertEquals(404, $response->getStatus());
    }

    public function testDestroySuccess(): void {
        $server = $this->makeServer();
        $this->mapper->method('findById')->willReturn($server);
        $this->mapper->method('delete')->willReturn($server);

        $response = $this->controller->destroy(1);
        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('ok', $response->getData()['status']);
    }

    public function testTestConnection(): void {
        $server = $this->makeServer();
        $this->mapper->method('findById')->willReturn($server);
        $this->mcpClient->method('testConnection')->willReturn([
            'success' => true,
            'message' => 'Connected successfully. Found 5 tools.',
            'tool_count' => 5,
        ]);

        $response = $this->controller->test(1);
        $data = $response->getData();

        $this->assertEquals(200, $response->getStatus());
        $this->assertTrue($data['success']);
        $this->assertEquals(5, $data['tool_count']);
    }

    public function testTestConnectionNotFound(): void {
        $this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));

        $response = $this->controller->test(999);
        $this->assertEquals(404, $response->getStatus());
    }

    public function testToolsNotFound(): void {
        $this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));

        $response = $this->controller->tools(999);
        $this->assertEquals(404, $response->getStatus());
    }

    public function testUpdateNotFound(): void {
        $this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));

        $response = $this->controller->update(999, 'New Name');
        $this->assertEquals(404, $response->getStatus());
    }

    public function testUpdateSuccess(): void {
        $server = $this->makeServer();
        $this->mapper->method('findById')->willReturn($server);
        $this->mapper->method('update')->willReturn($server);

        $response = $this->controller->update(1, 'Updated Name');
        $data = $response->getData();

        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('Updated Name', $data['display_name']);
    }

    public function testCreateAcceptsOauth2AuthType(): void {
        $this->mapper->method('insert')->willReturnCallback(function (McpServer $s) {
            $ref = new \ReflectionClass($s);
            $parent = $ref->getParentClass();
            $idProp = $parent->getProperty('id');
            $idProp->setValue($s, 2);
            return $s;
        });

        $response = $this->controller->create('OAuth Server', 'http://localhost:3339/mcp', 'oauth2', '');
        $data = $response->getData();

        $this->assertEquals(200, $response->getStatus());
        $this->assertEquals('oauth2', $data['auth_type']);
        $this->assertNull($data['auth_token_masked']);
    }

    public function testAuthorizeReturnsUrl(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $this->mapper->method('findById')->willReturn($server);

        $this->mcpClient->method('initiateOAuth')->willReturn('http://mcp.local/authorize?state=abc');

        $response = $this->controller->authorize(1);
        $data = $response->getData();

        $this->assertEquals(200, $response->getStatus());
        $this->assertArrayHasKey('authorize_url', $data);
        $this->assertStringContainsString('authorize', $data['authorize_url']);
    }

    /** @return iterable<string, array{0: \Throwable, 1: string}> */
    public static function authorizeFailureProvider(): iterable {
        yield 'written for the admin' => [new McpSignInException('Enter another URL.', 'Tried: https://internal'), 'Enter another URL.'];
        yield 'anything else' => [new \RuntimeException('/var/www/html/config'), 'Could not start the OAuth flow'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('authorizeFailureProvider')]
    public function testAuthorizeShowsOnlyMessagesWrittenForTheAdmin(\Throwable $failure, string $shown): void {
        $this->mapper->method('findById')->willReturn($this->makeServer());
        $this->mcpClient->method('initiateOAuth')->willThrowException($failure);

        $response = $this->controller->authorize(1);

        $this->assertSame(500, $response->getStatus());
        $this->assertSame($shown, $response->getData()['error']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $response->getData()['errorId']);
    }

    public function testAuthorizeNotFound(): void {
        $this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));

        $response = $this->controller->authorize(999);
        $this->assertEquals(404, $response->getStatus());
    }

    public function testOauthCallbackSuccess(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $this->mapper->method('findById')->willReturn($server);

        $response = $this->controller->oauthCallback(1, 'auth-code-123', 'state-abc');

        $this->assertSame(303, $response->getStatus());
        $this->assertSame(
            'https://nc.example/settings.AdminSettings.index?section=aiquila&mcpOauth=ok#mcp',
            $response->getRedirectURL()
        );
        $this->assertFalse($response->isThrottled());
    }

    public function testCreateStoresPreRegisteredClient(): void {
        $this->mapper->method('insert')->willReturnArgument(0);

        $data = $this->controller->create('Cloud', 'https://cloud.example/mcp', 'oauth2', '', '', ' cid ', 'secret')->getData();

        $this->assertSame('cid', $data['static_client_id']);
        $this->assertSame('****', $data['static_client_secret_masked']);
    }

    public function testCreateBearerIgnoresPreRegisteredClient(): void {
        $this->mapper->method('insert')->willReturnArgument(0);

        $data = $this->controller->create('Cloud', 'https://cloud.example/mcp', 'bearer', 'tok', '', 'cid', 'secret')->getData();

        $this->assertNull($data['static_client_id']);
        $this->assertNull($data['static_client_secret_masked']);
    }

    public function testUpdateChangedPreRegisteredClientDropsActiveClientAndTokens(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthStaticClientId('old');
        $server->setOauthClientId('old');
        $server->setOauthClientIssuer('https://as.example');
        $server->setOauthAccessToken('at');
        $server->setOauthRefreshToken('rt');
        $this->mapper->method('findById')->willReturn($server);

        $this->controller->update(1, staticClientId: 'new');

        $this->assertSame('new', $server->getOauthStaticClientId());
        $this->assertNull($server->getOauthClientId());
        $this->assertNull($server->getOauthClientIssuer());
        $this->assertNull($server->getOauthAccessToken());
        $this->assertNull($server->getOauthRefreshToken());
    }

    public function testUpdateUnchangedPreRegisteredClientKeepsTokens(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthStaticClientId('cid');
        $server->setOauthStaticClientSecret('encrypted:secret');
        $server->setOauthClientId('cid');
        $server->setOauthAccessToken('at');
        $this->mapper->method('findById')->willReturn($server);

        $this->controller->update(1, staticClientId: 'cid', staticClientSecret: 'secret');

        $this->assertSame('cid', $server->getOauthClientId());
        $this->assertSame('at', $server->getOauthAccessToken());
    }

    public function testUpdateClearingPreRegisteredClientClearsSecret(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthStaticClientId('cid');
        $server->setOauthStaticClientSecret('encrypted:secret');
        $this->mapper->method('findById')->willReturn($server);

        $this->controller->update(1, staticClientId: '');

        $this->assertNull($server->getOauthStaticClientId());
        $this->assertNull($server->getOauthStaticClientSecret());
    }

    public function testUpdateUrlDropsCachedAuthorizationServerMetadata(): void {
        $server = $this->makeServer();
        $server->setAuthType('oauth2');
        $server->setOauthMetadata('{"issuer":"https://old.example"}');
        $this->mapper->method('findById')->willReturn($server);

        $this->controller->update(1, url: 'https://new.example/mcp');

        $this->assertNull($server->getOauthMetadata());
    }

    private function signedInOauthServer(): McpServer {
        $server = $this->makeServer();
        $server->setUrl('https://old.example/mcp');
        $server->setAuthType('oauth2');
        $server->setOauthMetadata('{"issuer":"https://old.example"}');
        $server->setOauthClientId('client-abc');
        $server->setOauthClientIssuer('https://old.example');
        $server->setOauthAccessToken('encrypted:access');
        $server->setOauthRefreshToken('encrypted:refresh');
        $server->setOauthTokenExpiresAt(time() + 3600);
        return $server;
    }

    private function controllerWith(McpClientService $mcpClient): McpServerController {
        return new McpServerController(
            'aiquila',
            $this->request,
            $this->mapper,
            $mcpClient,
            $this->credentials,
            $this->createStub(\Psr\Log\LoggerInterface::class),
            $this->urlGenerator(), $this->checks()
        );
    }

    /**
     * RFC 8707 §2: the tokens are bound to the old resource. A new URL drops
     * them and the client, and revokes them at the old authorization server.
     */
    public function testUpdateUrlDropsAndRevokesTheGrant(): void {
        $server = $this->signedInOauthServer();
        $server->setOauthState('pending-state');
        $this->mapper->method('findById')->willReturn($server);
        $mcpClient = $this->createMock(McpClientService::class);
        $mcpClient->expects($this->once())->method('revokeOAuthTokens')
            ->with($this->callback(fn(McpServer $old) => $old->getUrl() === 'https://old.example/mcp'
                && $old->getOauthRefreshToken() === 'encrypted:refresh'
                && $old->getOauthMetadata() === '{"issuer":"https://old.example"}'
                && $old->getOauthClientId() === 'client-abc'));

        $response = $this->controllerWith($mcpClient)->update(1, url: 'https://new.example/mcp');

        $this->assertEquals(200, $response->getStatus());
        $this->assertSame('https://new.example/mcp', $server->getUrl());
        $this->assertNull($server->getOauthClientId());
        $this->assertNull($server->getOauthClientIssuer());
        $this->assertNull($server->getOauthAccessToken());
        $this->assertNull($server->getOauthRefreshToken());
        $this->assertNull($server->getOauthTokenExpiresAt());
        $this->assertNull($server->getOauthState());
        $this->assertSame('not_authenticated', $response->getData()['oauth_status']);
    }

    public function testUpdateSameUrlKeepsTheGrant(): void {
        $server = $this->signedInOauthServer();
        $this->mapper->method('findById')->willReturn($server);
        $mcpClient = $this->createMock(McpClientService::class);
        $mcpClient->expects($this->never())->method('revokeOAuthTokens');

        $this->controllerWith($mcpClient)->update(1, 'Renamed', 'https://old.example/mcp');

        $this->assertSame('encrypted:access', $server->getOauthAccessToken());
        $this->assertSame('client-abc', $server->getOauthClientId());
    }

    public function testUpdateChangedRegistrationTokenRevokesTheGrant(): void {
        $server = $this->signedInOauthServer();
        $this->mapper->method('findById')->willReturn($server);
        $mcpClient = $this->createMock(McpClientService::class);
        $mcpClient->expects($this->once())->method('revokeOAuthTokens')
            ->with($this->callback(fn(McpServer $old) => $old->getOauthClientId() === 'client-abc'));

        $this->controllerWith($mcpClient)->update(1, registrationToken: 'new-secret');
    }

    public function testUpdateSwitchingAwayFromOauthRevokesTheGrant(): void {
        $server = $this->signedInOauthServer();
        $this->mapper->method('findById')->willReturn($server);
        $mcpClient = $this->createMock(McpClientService::class);
        $mcpClient->expects($this->once())->method('revokeOAuthTokens');

        $this->controllerWith($mcpClient)->update(1, authType: 'none');
    }

    /** RFC 7009: deleting a signed-in server revokes its tokens before the row goes. */
    public function testDestroyRevokesTheGrantBeforeDeleting(): void {
        $server = $this->signedInOauthServer();
        $this->mapper->method('findById')->willReturn($server);
        $calls = [];
        $mcpClient = $this->createMock(McpClientService::class);
        $mcpClient->expects($this->once())->method('revokeOAuthTokens')->with($server)
            ->willReturnCallback(function () use (&$calls) { $calls[] = 'revoke'; });
        $mapper = $this->createMock(McpServerMapper::class);
        $mapper->method('findById')->willReturn($server);
        $mapper->expects($this->once())->method('delete')
            ->willReturnCallback(function (McpServer $s) use (&$calls) { $calls[] = 'delete'; return $s; });
        $this->mapper = $mapper;

        $response = $this->controllerWith($mcpClient)->destroy(1);

        $this->assertEquals(200, $response->getStatus());
        $this->assertSame(['revoke', 'delete'], $calls);
    }

    public function testDestroyWithoutGrantRevokesNothing(): void {
        $server = $this->makeServer();
        $this->mapper->method('findById')->willReturn($server);
        $mcpClient = $this->createMock(McpClientService::class);
        $mcpClient->expects($this->never())->method('revokeOAuthTokens');

        $this->assertEquals(200, $this->controllerWith($mcpClient)->destroy(1)->getStatus());
    }

    public function testSharedOauthCallbackFindsServerByState(): void {
        $server = $this->makeServer(5);
        $server->setAuthType('oauth2');
        $this->mapper = $this->createMock(McpServerMapper::class);
        $this->mapper->expects($this->once())->method('findByOauthState')->with('state-abc')->willReturn($server);
        $client = $this->createMock(McpClientService::class);
        $client->expects($this->once())->method('completeOAuth')->with($server, 'code-1', 'state-abc', null, '');
        $controller = new McpServerController('aiquila', $this->request, $this->mapper, $client, $this->credentials, $this->createStub(\Psr\Log\LoggerInterface::class), $this->urlGenerator(), $this->checks());

        $response = $controller->oauthCallbackShared('code-1', 'state-abc');

        $this->assertSame(
            'https://nc.example/settings.AdminSettings.index?section=aiquila&mcpOauth=ok#mcp',
            $response->getRedirectURL()
        );
        $this->assertSame([], $response->getThrottleMetadata());
    }

    /** RFC 9207 §2.4: iss and error reach the validation; a rejected response is throttled. */
    public function testOauthCallbackPassesIssAndError(): void {
        $server = $this->makeServer(5);
        $server->setAuthType('oauth2');
        $this->mapper->method('findById')->willReturn($server);
        $client = $this->createMock(McpClientService::class);
        $client->expects($this->once())->method('completeOAuth')
            ->with($server, '', 'state-abc', 'https://attacker.example', 'access_denied')
            ->willThrowException(new \RuntimeException('Authorization response issuer mismatch'));
        $controller = new McpServerController('aiquila', $this->request, $this->mapper, $client, $this->credentials, $this->createStub(\Psr\Log\LoggerInterface::class), $this->urlGenerator(), $this->checks());

        $response = $controller->oauthCallback(5, '', 'state-abc', 'https://attacker.example', 'access_denied');

        $this->assertFailedSignIn($response);
    }

    public function testSharedOauthCallbackWithUnknownStateIsThrottled(): void {
        $this->mapper->method('findByOauthState')->willThrowException(new DoesNotExistException(''));

        $response = $this->controller->oauthCallbackShared('code', 'guess');

        $this->assertFailedSignIn($response);
    }

    public function testClientMetadataServesTheDocument(): void {
        $this->mcpClient->method('getClientMetadataDocument')->willReturn(['client_id' => 'https://nc.example/apps/aiquila/oauth/mcp-client']);

        $response = $this->controller->clientMetadata();

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('https://nc.example/apps/aiquila/oauth/mcp-client', $response->getData()['client_id']);
    }

    /** A state measured with the old address, token or switch says nothing about the new one. */
    public function testAChangedConnectionForgetsTheState(): void {
        foreach ([
            ['url' => 'http://other:3339/mcp'],
            ['authType' => 'oauth2'],
            ['authType' => 'bearer', 'authToken' => 'new'],
            ['isEnabled' => false],
        ] as $change) {
            $server = $this->checkedServer();
            $this->controllerFor($server)->update(1, ...$change);
            $this->assertNull($server->getLastStatus(), (string)json_encode($change));
            $this->assertNull($server->getToolCount());
        }

        $server = $this->checkedServer();
        $this->controllerFor($server)->update(1, displayName: 'Renamed', url: $server->getUrl(), isEnabled: true);
        $this->assertSame('ok', $server->getLastStatus());
        $this->assertSame([1, 1, 1, 1], $this->forgotten);
    }

    private function checkedServer(): McpServer {
        $server = $this->makeServer();
        $server->setLastStatus('ok');
        $server->setToolCount(3);
        return $server;
    }

    private function controllerFor(McpServer $server): McpServerController {
        $mapper = $this->createStub(McpServerMapper::class);
        $mapper->method('findById')->willReturn($server);
        return new McpServerController('aiquila', $this->request, $mapper, $this->mcpClient, $this->credentials,
            $this->createStub(\Psr\Log\LoggerInterface::class), $this->urlGenerator(), $this->checks());
    }
}
