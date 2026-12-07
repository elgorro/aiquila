<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\SetupCheck;

use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Reports whether the instance's default provider has what it needs to run:
 * an API key, credentials or an endpoint, whatever its isConfigured() requires.
 *
 * Only the default is checked. Another provider's stored key may be a leftover
 * from before a switch, and failing the overview for one nobody uses would
 * teach admins to ignore AIquila's line. A setup check runs without a user, so
 * the default is resolved as a system context, which access rules never deny.
 */
class ProviderConfigured implements ISetupCheck {
    public function __construct(
        private LLMProviderFactory $providers,
        private IL10N $l10n,
    ) {
    }

    public function getName(): string {
        return $this->l10n->t('AIquila provider');
    }

    public function getCategory(): string {
        return 'system';
    }

    public function run(): SetupResult {
        $provider = $this->providers->getProvider(null);
        if ($provider->isConfigured(null)) {
            return SetupResult::success(
                $this->l10n->t('The default provider, %s, is configured.', [$provider->getLabel()])
            );
        }

        return SetupResult::error(
            $this->l10n->t('The default provider, %s, is not configured. Configure it, or choose another default provider, under Settings → Administration → AIquila.', [$provider->getLabel()])
        );
    }
}
