<?php

namespace OCA\AIquila\Tests\Unit\SetupCheck;

use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\LLMProviderInterface;
use OCA\AIquila\Service\Provider\ProviderProbe;
use OCA\AIquila\Service\Provider\ProviderSettingsService;
use OCA\AIquila\SetupCheck\ProviderReachable;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class ProviderReachableTest extends TestCase {
    private IL10N $l10n;

    protected function setUp(): void {
        $this->l10n = $this->createStub(IL10N::class);
        $this->l10n->method('t')->willReturnCallback(
            fn(string $text, array $params = []) => $params ? vsprintf($text, $params) : $text
        );
    }

    /**
     * @param array{state: string, reason: string, message: string, model: string} $probe
     */
    private function checkWithProbe(array $probe, string $label = 'Local model'): ProviderReachable {
        $provider = $this->createStub(LLMProviderInterface::class);
        $provider->method('getId')->willReturn('local');
        $provider->method('getLabel')->willReturn($label);

        $factory = $this->createMock(LLMProviderFactory::class);
        $factory->expects($this->once())->method('getProvider')->with(null)->willReturn($provider);

        // The same call the admin card's health light makes: instance scope, no user.
        $settings = $this->createMock(ProviderSettingsService::class);
        $settings->expects($this->once())->method('status')
            ->with($provider, null, true)
            ->willReturn(['providerId' => 'local'] + $probe);

        return new ProviderReachable($factory, $settings, $this->l10n);
    }

    public function testGetName(): void {
        $check = new ProviderReachable(
            $this->createStub(LLMProviderFactory::class),
            $this->createStub(ProviderSettingsService::class),
            $this->l10n,
        );
        $this->assertSame('AIquila provider connectivity', $check->getName());
        $this->assertSame('network', $check->getCategory());
    }

    public function testSuccessWhenProbeIsOk(): void {
        $result = $this->checkWithProbe(ProviderProbe::fromModels(['qwen3'], 'qwen3'))->run();
        $this->assertSame('success', $result->getSeverity());
        $this->assertStringContainsString('Local model', $result->getDescription());
        $this->assertStringNotContainsString('Anthropic', $result->getDescription());
    }

    public function testInfoWhenDefaultProviderUnconfigured(): void {
        $result = $this->checkWithProbe(ProviderProbe::unconfigured('No endpoint configured'))->run();
        $this->assertSame('info', $result->getSeverity());
    }

    public function testWarningWhenModelMissing(): void {
        $result = $this->checkWithProbe(ProviderProbe::fromModels(['other'], 'qwen3'))->run();
        $this->assertSame('warning', $result->getSeverity());
        $this->assertStringContainsString('qwen3', $result->getDescription());
    }

    public function testWarningWhenRateLimited(): void {
        $result = $this->checkWithProbe(ProviderProbe::rateLimited('Slow down', 'm'))->run();
        $this->assertSame('warning', $result->getSeverity());
    }

    public function testErrorNamesProviderWhenUnreachable(): void {
        $result = $this->checkWithProbe(ProviderProbe::unreachable('Connection refused', 'm'), 'Mistral')->run();
        $this->assertSame('error', $result->getSeverity());
        $this->assertStringContainsString('Mistral', $result->getDescription());
        $this->assertStringContainsString('Connection refused', $result->getDescription());
    }

    public function testErrorWhenUnauthorized(): void {
        $result = $this->checkWithProbe(ProviderProbe::unauthorized('Key rejected', 'm'))->run();
        $this->assertSame('error', $result->getSeverity());
    }

    public function testErrorWhenStatusThrows(): void {
        $provider = $this->createStub(LLMProviderInterface::class);
        $factory = $this->createStub(LLMProviderFactory::class);
        $factory->method('getProvider')->willReturn($provider);
        $settings = $this->createStub(ProviderSettingsService::class);
        $settings->method('status')->willThrowException(new \RuntimeException('cache down'));

        $result = (new ProviderReachable($factory, $settings, $this->l10n))->run();
        $this->assertSame('error', $result->getSeverity());
        $this->assertStringContainsString('cache down', $result->getDescription());
    }
}
