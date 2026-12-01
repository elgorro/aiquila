<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\SetupCheck;

use OCA\AIquila\Service\Provider\HetznerProvider;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Warns when the instance's Hetzner Inference token is rejected, or when the
 * instance model is not in Hetzner's live model list.
 *
 * Hetzner answers both a bad token and an unknown or retired model with 401,
 * and announces model shutdowns only on its website, so without this an admin
 * learns of either from users' failed chats. Only the instance configuration
 * is checked: a setup check runs without a user.
 */
class HetznerModelServed implements ISetupCheck {
    public function __construct(
        private HetznerProvider $provider,
        private IL10N $l10n,
    ) {
    }

    public function getName(): string {
        return $this->l10n->t('Hetzner Inference model');
    }

    public function getCategory(): string {
        return 'system';
    }

    public function run(): SetupResult {
        if (!$this->provider->isConfigured(null)) {
            return SetupResult::success($this->l10n->t('No Hetzner Inference token is configured.'));
        }

        $catalog = $this->provider->fetchModelCatalog(null);
        if ($catalog->isFailure()) {
            return SetupResult::warning($catalog->failureMessage());
        }

        $model = $this->provider->getModel(null);
        $verdict = $catalog->assess($model);
        if ($verdict !== null && $verdict->isWarning()) {
            return SetupResult::warning($verdict->message . ' ' . $this->l10n->t('Change it under Settings → Administration → AIquila.'));
        }

        return SetupResult::success($this->l10n->t('Hetzner Inference serves the configured model %s.', [$model]));
    }
}
