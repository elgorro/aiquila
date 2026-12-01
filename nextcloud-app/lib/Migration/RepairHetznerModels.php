<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Migration;

use OCA\AIquila\Service\HetznerModels;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Removes stored Hetzner model choices the official Inference product no
 * longer serves, for the instance and for every user.
 *
 * The experiment's Qwen models are gone, and Hetzner answers an unknown model
 * with 401, so a stored Qwen id would look like a rejected token. Deleting the
 * setting puts the instance back on HetznerModels::DEFAULT_MODEL and a user
 * back on the instance choice. Any other id is left alone.
 */
class RepairHetznerModels implements IRepairStep {
    public function __construct(
        private IAppConfig $appConfig,
        private IUserConfig $userConfig,
        private LoggerInterface $logger,
    ) {
    }

    public function getName(): string {
        return 'Remove Hetzner Inference models that are no longer served';
    }

    public function run(IOutput $output): void {
        try {
            if ($this->appConfig->hasKey('aiquila', 'model_hetzner')) {
                $stored = $this->appConfig->getValueString('aiquila', 'model_hetzner');
                if (HetznerModels::isRetired($stored)) {
                    $this->appConfig->deleteKey('aiquila', 'model_hetzner');
                    $output->info(sprintf('Hetzner Inference no longer serves %s; the instance now uses %s.', $stored, HetznerModels::DEFAULT_MODEL));
                }
            }

            $users = 0;
            foreach ($this->userConfig->getValuesByUsers('aiquila', 'user_model_hetzner') as $userId => $stored) {
                if (is_string($stored) && HetznerModels::isRetired($stored)) {
                    $this->userConfig->deleteUserConfig((string)$userId, 'aiquila', 'user_model_hetzner');
                    $users++;
                }
            }
            if ($users > 0) {
                $output->info(sprintf('Removed a Hetzner Inference model that is no longer served from %d user(s); they use the instance model now.', $users));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila: removing retired Hetzner models failed', ['exception' => $e]);
            $output->warning('Could not remove every retired Hetzner Inference model: ' . $e->getMessage());
        }
    }
}
