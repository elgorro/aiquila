<?php

namespace OCA\AIquila\Tests\Unit\SetupCheck;

use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\LLMProviderInterface;
use OCA\AIquila\SetupCheck\ProviderConfigured;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class ProviderConfiguredTest extends TestCase {
    private IL10N $l10n;

    protected function setUp(): void {
        $this->l10n = $this->createStub(IL10N::class);
        $this->l10n->method('t')->willReturnCallback(
            fn(string $text, array $params = []) => $params ? vsprintf($text, $params) : $text
        );
    }

    private function checkFor(LLMProviderInterface $provider): ProviderConfigured {
        $factory = $this->createMock(LLMProviderFactory::class);
        // A setup check has no user: the default is resolved as a system context.
        $factory->expects($this->once())->method('getProvider')->with(null)->willReturn($provider);
        return new ProviderConfigured($factory, $this->l10n);
    }

    private function provider(string $label, bool $configured): LLMProviderInterface {
        $provider = $this->createMock(LLMProviderInterface::class);
        $provider->method('getLabel')->willReturn($label);
        $provider->expects($this->once())->method('isConfigured')->with(null)->willReturn($configured);
        return $provider;
    }

    public function testGetName(): void {
        $check = new ProviderConfigured($this->createStub(LLMProviderFactory::class), $this->l10n);
        $this->assertSame('AIquila provider', $check->getName());
    }

    public function testGetCategory(): void {
        $check = new ProviderConfigured($this->createStub(LLMProviderFactory::class), $this->l10n);
        $this->assertSame('system', $check->getCategory());
    }

    public function testSuccessWhenDefaultProviderConfigured(): void {
        $result = $this->checkFor($this->provider('Local model', true))->run();
        $this->assertSame('success', $result->getSeverity());
        $this->assertStringContainsString('Local model', $result->getDescription());
    }

    /**
     * Issue #1209: an instance on a non-Anthropic provider with no Anthropic key
     * must not get an error. Only the default provider's configuration counts.
     */
    public function testNonAnthropicDefaultWithoutAnthropicKeyIsSuccess(): void {
        $result = $this->checkFor($this->provider('Mistral', true))->run();
        $this->assertSame('success', $result->getSeverity());
        $this->assertStringNotContainsString('Anthropic', $result->getDescription());
    }

    public function testErrorNamesTheUnconfiguredDefaultProvider(): void {
        $result = $this->checkFor($this->provider('DeepSeek', false))->run();
        $this->assertSame('error', $result->getSeverity());
        $this->assertStringContainsString('DeepSeek', $result->getDescription());
        $this->assertStringContainsString('not configured', $result->getDescription());
    }
}
