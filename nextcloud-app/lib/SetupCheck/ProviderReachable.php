<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\SetupCheck;

use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\ProviderProbe;
use OCA\AIquila\Service\Provider\ProviderSettingsService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Probes the instance's default provider the way the health light on its
 * admin settings card does, through the same throttled status call, so the
 * overview and the light agree.
 *
 * As in ProviderConfigured, only the default provider is probed.
 */
class ProviderReachable implements ISetupCheck {
    public function __construct(
        private LLMProviderFactory $providers,
        private ProviderSettingsService $settings,
        private IL10N $l10n,
    ) {
    }

    public function getName(): string {
        return $this->l10n->t('AIquila provider connectivity');
    }

    public function getCategory(): string {
        return 'network';
    }

    public function run(): SetupResult {
        try {
            $provider = $this->providers->getProvider(null);
            $label = $provider->getLabel();
            $status = $this->settings->status($provider, null, true);
        } catch (\Throwable $e) {
            return SetupResult::error(
                $this->l10n->t('Could not check the default provider: %s', [$e->getMessage()])
            );
        }

        $detail = $this->l10n->t('%1$s: %2$s', [$label, $status['message']]);

        return match ($status['state']) {
            ProviderProbe::STATE_OK => SetupResult::success(
                $this->l10n->t('%s is reachable and offers the configured model.', [$label])
            ),
            ProviderProbe::STATE_UNCONFIGURED => SetupResult::info(
                $this->l10n->t('Skipped: the default provider, %s, is not configured yet.', [$label])
            ),
            ProviderProbe::STATE_DEGRADED => SetupResult::warning($detail),
            default => SetupResult::error($detail),
        };
    }
}
