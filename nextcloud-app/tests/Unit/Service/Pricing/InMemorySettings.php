<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service\Pricing;

use OCA\AIquila\Service\AppSettings;
use OCA\AIquila\Service\Pricing\ModelPricing;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A ModelPricing whose app settings live in $this->appConfig, so a test can
 * seed or read the `model_pricing` override JSON.
 *
 * @mixin TestCase
 */
trait InMemorySettings {
    /** @var array<string, string> */
    private array $appConfig = [];

    private function pricing(?LoggerInterface $logger = null): ModelPricing {
        $settings = $this->createStub(AppSettings::class);
        $settings->method('getAppValue')->willReturnCallback(
            fn (string $app, string $key, string $default = ''): string => $this->appConfig[$key] ?? $default
        );
        $settings->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
            $this->appConfig[$key] = $value;
        });
        $settings->method('deleteAppValue')->willReturnCallback(function (string $app, string $key): void {
            unset($this->appConfig[$key]);
        });
        return new ModelPricing($settings, $logger ?? $this->createStub(LoggerInterface::class));
    }
}
