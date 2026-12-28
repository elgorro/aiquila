<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\AppSettings;
use OCP\Security\ICrypto;
use OCP\Security\ICredentialsManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CredentialServiceTest extends TestCase {
    private ICredentialsManager $credManager;
    private ICrypto $crypto;
    private AppSettings $config;
    private LoggerInterface $logger;
    private CredentialService $service;

    protected function setUp(): void {
        $this->credManager = $this->createStub(ICredentialsManager::class);
        $this->crypto = $this->createStub(ICrypto::class);
        $this->config = $this->createStub(AppSettings::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->buildService();
    }

    private function buildService(): void {
        $this->service = new CredentialService(
            $this->credManager,
            $this->crypto,
            $this->config,
            $this->logger
        );
    }

    public function testGetApiKeyFromCredentialsManager(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('testuser', 'aiquila/api_key')
            ->willReturn('sk-ant-secure-key');

        $result = $this->service->getApiKey('testuser');
        $this->assertEquals('sk-ant-secure-key', $result);
    }

    public function testAKeyUnderTestIsUsedButNeverStored(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->credManager->method('retrieve')->willReturnCallback(
            static fn (string $userId, string $key): ?string => $userId === '' ? 'stored:' . $key : null,
        );
        $this->credManager->expects($this->never())->method('store');
        $this->credManager->expects($this->never())->method('delete');
        $this->buildService();

        $seen = $this->service->withApiKey('mistral', 'typed', fn (): array => [
            $this->service->getApiKey(null, 'mistral'),
            $this->service->getApiKey(null, 'hetzner'),
        ]);

        $this->assertSame(['typed', 'stored:aiquila/api_key/hetzner'], $seen);
        $this->assertSame('stored:aiquila/api_key/mistral', $this->service->getApiKey(null, 'mistral'));
    }

    public function testAKeyUnderTestIsDroppedWhenTheTestThrows(): void {
        try {
            $this->service->withApiKey('mistral', 'typed', static fn () => throw new \RuntimeException('timeout'));
            $this->fail('The exception should pass through');
        } catch (\RuntimeException $e) {
            $this->assertSame('timeout', $e->getMessage());
        }

        $this->assertSame('', $this->service->getApiKey(null, 'mistral'));
    }

    public function testGetApiKeyMigratesFromUserConfig(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('testuser', 'aiquila/api_key')
            ->willReturn(null);

        $this->config->expects($this->once())->method('getUserValue')
            ->with('testuser', 'aiquila', 'api_key', '')
            ->willReturn('sk-ant-plaintext-key');

        // Expect migration: store in credentials manager
        $this->credManager->expects($this->once())
            ->method('store')
            ->with('testuser', 'aiquila/api_key', 'sk-ant-plaintext-key');

        // Expect plaintext deletion
        $this->config->expects($this->once())
            ->method('deleteUserValue')
            ->with('testuser', 'aiquila', 'api_key');

        $result = $this->service->getApiKey('testuser');
        $this->assertEquals('sk-ant-plaintext-key', $result);
    }

    public function testGetApiKeyFallsBackToAppKey(): void {
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        // User key not found in either store
        $this->credManager->method('retrieve')
            ->willReturnMap([
                ['testuser', 'aiquila/api_key', null],
                ['', 'aiquila/api_key', 'sk-ant-app-key'],
            ]);

        $this->config->expects($this->once())->method('getUserValue')
            ->with('testuser', 'aiquila', 'api_key', '')
            ->willReturn('');

        $result = $this->service->getApiKey('testuser');
        $this->assertEquals('sk-ant-app-key', $result);
    }

    public function testGetApiKeyAppScope(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('', 'aiquila/api_key')
            ->willReturn('sk-ant-app-key');

        $result = $this->service->getApiKey(null);
        $this->assertEquals('sk-ant-app-key', $result);
    }

    public function testGetApiKeyAppScopeMigratesFromAppConfig(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('', 'aiquila/api_key')
            ->willReturn(null);

        $this->config->expects($this->once())->method('getAppValue')
            ->with('aiquila', 'api_key', '')
            ->willReturn('sk-ant-old-app-key');

        $this->credManager->expects($this->once())
            ->method('store')
            ->with('', 'aiquila/api_key', 'sk-ant-old-app-key');

        $this->config->expects($this->once())
            ->method('deleteAppValue')
            ->with('aiquila', 'api_key');

        $result = $this->service->getApiKey(null);
        $this->assertEquals('sk-ant-old-app-key', $result);
    }

    public function testHasApiKeyTrue(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('testuser', 'aiquila/api_key')
            ->willReturn('sk-ant-key');

        $this->assertTrue($this->service->hasApiKey('testuser'));
    }

    public function testHasApiKeyFalse(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('testuser', 'aiquila/api_key')
            ->willReturn(null);

        $this->config->expects($this->once())->method('getUserValue')
            ->with('testuser', 'aiquila', 'api_key', '')
            ->willReturn('');

        $this->assertFalse($this->service->hasApiKey('testuser'));
    }

    public function testHasApiKeyChecksPlaintextFallback(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())->method('retrieve')
            ->with('testuser', 'aiquila/api_key')
            ->willReturn(null);

        $this->config->expects($this->once())->method('getUserValue')
            ->with('testuser', 'aiquila', 'api_key', '')
            ->willReturn('sk-ant-plaintext');

        $this->assertTrue($this->service->hasApiKey('testuser'));
    }

    public function testSetApiKeyStoresAndCleansPlaintext(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())
            ->method('store')
            ->with('testuser', 'aiquila/api_key', 'sk-ant-new-key');

        $this->config->expects($this->once())
            ->method('deleteUserValue')
            ->with('testuser', 'aiquila', 'api_key');

        $this->service->setApiKey('testuser', 'sk-ant-new-key');
    }

    public function testSetApiKeyAppScope(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())
            ->method('store')
            ->with('', 'aiquila/api_key', 'sk-ant-app-key');

        $this->config->expects($this->once())
            ->method('deleteAppValue')
            ->with('aiquila', 'api_key');

        $this->service->setApiKey(null, 'sk-ant-app-key');
    }

    public function testDeleteApiKey(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->config = $this->createMock(AppSettings::class);
        $this->buildService();

        $this->credManager->expects($this->once())
            ->method('delete')
            ->with('testuser', 'aiquila/api_key');

        $this->config->expects($this->once())
            ->method('deleteUserValue')
            ->with('testuser', 'aiquila', 'api_key');

        $this->service->deleteApiKey('testuser');
    }

    public function testEncryptTokenNullPassthrough(): void {
        $this->assertNull($this->service->encryptToken(null));
    }

    public function testEncryptTokenEmptyPassthrough(): void {
        $this->assertSame('', $this->service->encryptToken(''));
    }

    public function testEncryptToken(): void {
        $this->crypto = $this->createMock(ICrypto::class);
        $this->buildService();

        $this->crypto->expects($this->once())->method('encrypt')
            ->with('my-secret-token')
            ->willReturn('encrypted-data');

        $result = $this->service->encryptToken('my-secret-token');
        $this->assertEquals('encrypted-data', $result);
    }

    public function testDecryptTokenNullPassthrough(): void {
        $this->assertNull($this->service->decryptToken(null));
    }

    public function testDecryptTokenDecryptsEncrypted(): void {
        $this->crypto = $this->createMock(ICrypto::class);
        $this->buildService();

        $this->crypto->expects($this->once())->method('decrypt')
            ->with('encrypted-data')
            ->willReturn('my-secret-token');

        $result = $this->service->decryptToken('encrypted-data');
        $this->assertEquals('my-secret-token', $result);
    }

    public function testDecryptTokenPlaintextFallback(): void {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->buildService();

        $this->crypto->method('decrypt')
            ->willThrowException(new \Exception('Invalid ciphertext'));

        $this->logger->expects($this->once())
            ->method('warning');

        $result = $this->service->decryptToken('plaintext-value');
        $this->assertEquals('plaintext-value', $result);
    }

    // ── Named secrets ───────────────────────────────────────────────────

    public function testSetSecretStoresUnderItsOwnNamespace(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->buildService();

        // Namespaced away from the per-provider API keys so a secret name can
        // never collide with a provider id.
        $this->credManager->expects($this->once())
            ->method('store')
            ->with('', 'aiquila/secret/local_extra_headers', 'X-Tenant: acme');

        $this->service->setSecret('local_extra_headers', 'X-Tenant: acme');
    }

    public function testGetSecretReturnsTheStoredValue(): void {
        $this->credManager->method('retrieve')->willReturnCallback(
            fn(string $user, string $key) => $key === 'aiquila/secret/local_extra_headers' ? 'X-Tenant: acme' : null
        );

        $this->assertSame('X-Tenant: acme', $this->service->getSecret('local_extra_headers'));
    }

    public function testGetSecretReturnsEmptyStringWhenAbsent(): void {
        $this->credManager->method('retrieve')->willReturn(null);

        $this->assertSame('', $this->service->getSecret('local_extra_headers'));
        $this->assertFalse($this->service->hasSecret('local_extra_headers'));
    }

    public function testHasSecretTrue(): void {
        $this->credManager->method('retrieve')->willReturn('anything');

        $this->assertTrue($this->service->hasSecret('local_extra_headers'));
    }

    public function testDeleteSecret(): void {
        $this->credManager = $this->createMock(ICredentialsManager::class);
        $this->buildService();

        $this->credManager->expects($this->once())
            ->method('delete')
            ->with('', 'aiquila/secret/local_extra_headers');

        $this->service->deleteSecret('local_extra_headers');
    }
}
