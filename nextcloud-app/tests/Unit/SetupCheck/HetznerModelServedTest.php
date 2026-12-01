<?php

namespace OCA\AIquila\Tests\Unit\SetupCheck;

use OCA\AIquila\Service\HetznerModels;
use OCA\AIquila\Service\Provider\HetznerProvider;
use OCA\AIquila\Service\Provider\ModelCatalog;
use OCA\AIquila\SetupCheck\HetznerModelServed;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class HetznerModelServedTest extends TestCase {
    private function check(bool $configured, ?ModelCatalog $catalog = null, string $model = HetznerModels::DEFAULT_MODEL): HetznerModelServed {
        $provider = $this->createStub(HetznerProvider::class);
        $provider->method('isConfigured')->willReturn($configured);
        $provider->method('getModel')->willReturn($model);
        if ($catalog !== null) {
            $provider->method('fetchModelCatalog')->willReturn($catalog);
        }
        $l10n = $this->createStub(IL10N::class);
        $l10n->method('t')->willReturnCallback(fn(string $text, array $params = []) => vsprintf($text, $params));
        return new HetznerModelServed($provider, $l10n);
    }

    private static function catalog(): ModelCatalog {
        return HetznerProvider::hetznerCatalog([HetznerModels::KOLIBRI_1, HetznerModels::GLM_5_3], 'Hetzner Inference (EU)');
    }

    public function testStaysQuietWithoutAToken(): void {
        $this->assertSame('success', $this->check(false)->run()->getSeverity());
    }

    public function testPassesWhenTheModelIsServed(): void {
        $this->assertSame('success', $this->check(true, self::catalog())->run()->getSeverity());
    }

    public function testWarnsWhenTheModelIsNotListed(): void {
        $result = $this->check(true, self::catalog(), 'zai-org/GLM-5.2')->run();

        $this->assertSame('warning', $result->getSeverity());
        $this->assertStringContainsString('zai-org/GLM-5.2', (string)$result->getDescription());
    }

    public function testWarnsWhenTheTokenIsRejected(): void {
        $result = $this->check(true, ModelCatalog::failed('Hetzner Inference (EU)', 'Hetzner Inference rejected the token.'))->run();

        $this->assertSame('warning', $result->getSeverity());
        $this->assertStringContainsString('rejected the token', (string)$result->getDescription());
    }
}
